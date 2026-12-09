<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class NativeDatabaseSnapshot
{
    private const FORMAT = 'campusglide-database-backup';

    private const VERSION = 1;

    private const TRANSIENT_QUEUE_TABLES = ['jobs', 'job_batches', 'failed_jobs'];

    public function export(Connection $connection): array
    {
        return $connection->transaction(fn () => [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'database' => [
                'tables' => $this->exportTables($connection),
                'views' => $this->exportViews($connection),
                'triggers' => $this->exportTriggers($connection),
                'routines' => $this->exportRoutines($connection),
            ],
        ]);
    }

    public function validate(string $payload): array
    {
        try {
            $snapshot = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('The selected backup is not a valid native database backup.', previous: $exception);
        }

        if (
            ! is_array($snapshot)
            || ($snapshot['format'] ?? null) !== self::FORMAT
            || ($snapshot['version'] ?? null) !== self::VERSION
            || ! is_array($snapshot['database'] ?? null)
        ) {
            throw new RuntimeException('The selected backup uses an unsupported or invalid native backup format.');
        }

        foreach (['tables', 'views', 'triggers', 'routines'] as $objectType) {
            if (! is_array($snapshot['database'][$objectType] ?? null)) {
                throw new RuntimeException("The selected backup has an invalid {$objectType} section.");
            }
        }

        foreach ($snapshot['database']['tables'] as $table) {
            if (
                ! is_array($table)
                || ! $this->validIdentifier($table['name'] ?? null)
                || ! is_string($table['create_sql'] ?? null)
                || $table['create_sql'] === ''
                || ! is_array($table['columns'] ?? null)
                || ! is_array($table['rows'] ?? null)
            ) {
                throw new RuntimeException('The selected backup contains an invalid table definition.');
            }

            foreach ($table['columns'] as $column) {
                if (! $this->validIdentifier($column)) {
                    throw new RuntimeException('The selected backup contains an invalid column definition.');
                }
            }

            foreach ($table['rows'] as $row) {
                if (! is_array($row) || count($row) !== count($table['columns'])) {
                    throw new RuntimeException('The selected backup contains an invalid table row.');
                }

                foreach ($row as $value) {
                    if ($value !== null && (! is_string($value) || base64_decode($value, true) === false)) {
                        throw new RuntimeException('The selected backup contains an invalid encoded value.');
                    }
                }
            }
        }

        foreach (['views', 'triggers', 'routines'] as $objectType) {
            foreach ($snapshot['database'][$objectType] as $object) {
                if (! is_array($object) || ! is_string($object['create_sql'] ?? null) || $object['create_sql'] === '') {
                    throw new RuntimeException("The selected backup contains an invalid {$objectType} definition.");
                }

                if (
                    isset($object['name'])
                    && ! $this->validIdentifier($object['name'])
                ) {
                    throw new RuntimeException("The selected backup contains an invalid {$objectType} name.");
                }

                if (
                    $objectType === 'routines'
                    && ! in_array($object['type'] ?? null, ['FUNCTION', 'PROCEDURE'], true)
                ) {
                    throw new RuntimeException('The selected backup contains an invalid routine type.');
                }
            }
        }

        return $snapshot;
    }

    public function restore(Connection $connection, array $snapshot): array
    {
        $existing = $connection->select(
            'SELECT TABLE_NAME AS table_name, TABLE_TYPE AS table_type
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()',
        );
        $routines = $connection->select(
            'SELECT ROUTINE_NAME AS routine_name, ROUTINE_TYPE AS routine_type
             FROM information_schema.ROUTINES
             WHERE ROUTINE_SCHEMA = DATABASE()',
        );

        $foreignKeyChecks = $connection->selectOne('SELECT @@FOREIGN_KEY_CHECKS AS enabled');
        $restoreForeignKeyChecks = (int) ($foreignKeyChecks->enabled ?? 1);
        $connection->unprepared('SET FOREIGN_KEY_CHECKS=0');

        try {
            foreach ($existing as $object) {
                if (strtoupper($object->table_type) === 'VIEW') {
                    $connection->unprepared('DROP VIEW IF EXISTS '.$this->quoteIdentifier($object->table_name));
                }
            }

            foreach ($routines as $routine) {
                $type = strtoupper($routine->routine_type) === 'FUNCTION' ? 'FUNCTION' : 'PROCEDURE';
                $connection->unprepared(
                    'DROP '.$type.' IF EXISTS '.$this->quoteIdentifier($routine->routine_name),
                );
            }

            foreach ($existing as $object) {
                if (strtoupper($object->table_type) === 'BASE TABLE') {
                    $connection->unprepared('DROP TABLE IF EXISTS '.$this->quoteIdentifier($object->table_name));
                }
            }

            foreach ($snapshot['database']['tables'] as $table) {
                $connection->unprepared($table['create_sql']);
                $this->restoreRows($connection, $table);
            }

            $skippedViews = [];

            foreach ($snapshot['database']['views'] as $view) {
                try {
                    $connection->unprepared($this->normalizeViewDefinition($view));
                } catch (\Throwable $exception) {
                    $viewName = $view['name'] ?? '(unknown)';
                    $skippedViews[] = $viewName;
                    Log::warning('A database view from the backup could not be restored.', [
                        'view' => $viewName,
                        'exception' => $exception,
                    ]);
                }
            }

            foreach ($snapshot['database']['triggers'] as $trigger) {
                $connection->unprepared($trigger['create_sql']);
            }

            foreach ($snapshot['database']['routines'] as $routine) {
                $connection->unprepared($routine['create_sql']);
            }

            return $skippedViews;
        } finally {
            $connection->unprepared('SET FOREIGN_KEY_CHECKS='.$restoreForeignKeyChecks);
        }
    }

    private function exportTables(Connection $connection): array
    {
        $tables = $connection->select(
            "SELECT TABLE_NAME AS table_name
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
             ORDER BY TABLE_NAME",
        );
        $snapshots = [];

        foreach ($tables as $table) {
            $name = $table->table_name;
            $createSql = $this->showCreate($connection, 'TABLE', $name, 'Create Table');
            $columns = $connection->select(
                'SELECT COLUMN_NAME AS column_name, EXTRA AS extra
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                 ORDER BY ORDINAL_POSITION',
                [$name],
            );
            $writableColumns = array_values(array_map(
                fn (object $column) => $column->column_name,
                array_filter($columns, fn (object $column) => stripos($column->extra, 'GENERATED') === false),
            ));
            $rows = [];

            if ($writableColumns !== [] && ! in_array($name, self::TRANSIENT_QUEUE_TABLES, true)) {
                $selectColumns = implode(', ', array_map($this->quoteIdentifier(...), $writableColumns));
                $query = 'SELECT '.$selectColumns.' FROM '.$this->quoteIdentifier($name);

                foreach ($connection->cursor($query) as $row) {
                    $values = [];
                    foreach ($writableColumns as $column) {
                        $values[] = $this->encodeValue($row->{$column});
                    }
                    $rows[] = $values;
                }
            }

            $snapshots[] = [
                'name' => $name,
                'create_sql' => $createSql,
                'columns' => $writableColumns,
                'rows' => $rows,
            ];
        }

        return $snapshots;
    }

    private function exportViews(Connection $connection): array
    {
        $views = $connection->select(
            "SELECT TABLE_NAME AS table_name
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'VIEW'
             ORDER BY TABLE_NAME",
        );

        return array_map(fn (object $view) => [
            'name' => $view->table_name,
            'create_sql' => $this->withoutViewDefiner(
                $this->showCreate($connection, 'VIEW', $view->table_name, 'Create View'),
            ),
        ], $views);
    }

    private function normalizeViewDefinition(array $view): string
    {
        $createSql = $this->withoutViewDefiner($view['create_sql']);
        $userAlias = [
            'driver_availability' => 'u',
            'scheduled_trips' => 'd_user',
        ][strtolower($view['name'] ?? '')] ?? null;

        if ($userAlias === null) {
            return $createSql;
        }

        $pattern = '/`d`\.`user_id`\s*=\s*`'.preg_quote($userAlias, '/').'`\.`id`/i';
        $normalizedSql = preg_replace(
            $pattern,
            '`'.$userAlias.'`.`driver_id` = `d`.`id`',
            $createSql,
            1,
        );

        if ($normalizedSql === null) {
            throw new RuntimeException('Unable to normalize a saved driver view definition.');
        }

        return $normalizedSql;
    }

    private function withoutViewDefiner(string $createSql): string
    {
        $normalizedSql = preg_replace(
            '/\A(CREATE\b.*?)(\s+DEFINER\s*=\s*(?:`[^`]+`@`[^`]+`|\'[^\']+\'@\'[^\']+\'|[^\s]+))(?=\s+SQL\s+SECURITY|\s+VIEW)/is',
            '$1',
            $createSql,
            1,
        );

        if ($normalizedSql === null) {
            throw new RuntimeException('Unable to remove the database-specific view definer.');
        }

        return $normalizedSql;
    }

    private function exportTriggers(Connection $connection): array
    {
        $triggers = [];

        foreach ($connection->select('SHOW TRIGGERS') as $trigger) {
            $createSql = $this->showCreate($connection, 'TRIGGER', $trigger->Trigger, 'SQL Original Statement', 'Statement');
            $triggers[] = [
                'name' => $trigger->Trigger,
                'create_sql' => $createSql,
            ];
        }

        return $triggers;
    }

    private function exportRoutines(Connection $connection): array
    {
        $routines = $connection->select(
            'SELECT ROUTINE_NAME AS routine_name, ROUTINE_TYPE AS routine_type
             FROM information_schema.ROUTINES
             WHERE ROUTINE_SCHEMA = DATABASE()
             ORDER BY ROUTINE_TYPE, ROUTINE_NAME',
        );
        $snapshots = [];

        foreach ($routines as $routine) {
            $type = strtoupper($routine->routine_type);
            $field = $type === 'FUNCTION' ? 'Create Function' : 'Create Procedure';
            $snapshots[] = [
                'name' => $routine->routine_name,
                'type' => $type,
                'create_sql' => $this->showCreate($connection, $type, $routine->routine_name, $field),
            ];
        }

        return $snapshots;
    }

    private function showCreate(
        Connection $connection,
        string $type,
        string $name,
        string $createField,
        ?string $fallbackField = null,
    ): string {
        $row = $connection->selectOne(
            'SHOW CREATE '.$type.' '.$this->quoteIdentifier($name),
        );
        $values = (array) $row;
        $createSql = $values[$createField] ?? ($fallbackField === null ? null : ($values[$fallbackField] ?? null));

        if (! is_string($createSql) || $createSql === '') {
            throw new RuntimeException("Unable to read the CREATE statement for {$type} {$name}.");
        }

        return $createSql;
    }

    private function restoreRows(Connection $connection, array $table): void
    {
        if (
            $table['columns'] === []
            || in_array($table['name'], self::TRANSIENT_QUEUE_TABLES, true)
        ) {
            return;
        }

        $columns = implode(', ', array_map($this->quoteIdentifier(...), $table['columns']));
        $placeholders = implode(', ', array_fill(0, count($table['columns']), '?'));
        $insert = 'INSERT INTO '.$this->quoteIdentifier($table['name']).' ('.$columns.') VALUES ('.$placeholders.')';

        foreach ($table['rows'] as $row) {
            $values = array_map(
                fn (?string $value) => $value === null ? null : base64_decode($value, true),
                $row,
            );

            if (! $connection->insert($insert, $values)) {
                throw new RuntimeException("Unable to restore a row in table {$table['name']}.");
            }
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    private function encodeValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_resource($value)) {
            $value = stream_get_contents($value);

            if ($value === false) {
                throw new RuntimeException('Unable to read a binary database value for backup.');
            }
        }

        if (! is_scalar($value)) {
            throw new RuntimeException('A database value could not be encoded for backup.');
        }

        return base64_encode((string) $value);
    }

    private function validIdentifier(mixed $identifier): bool
    {
        return is_string($identifier) && $identifier !== '' && ! str_contains($identifier, "\0");
    }
}
