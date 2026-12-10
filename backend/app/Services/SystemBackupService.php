<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class SystemBackupService
{
    private const FILENAME_PATTERN = '/\Acampusglide_\d{8}_\d{6}_\d{6}_[a-f0-9]{8}\.(?:backup|sql)\.gz\.enc\z/i';

    public function all(): array
    {
        $disk = Storage::disk('local');
        $directory = config('system-backups.directory');
        $backups = [];

        foreach ($disk->files($directory) as $path) {
            $filename = basename($path);

            if (! preg_match(self::FILENAME_PATTERN, $filename)) {
                continue;
            }

            $backups[] = [
                'name' => $filename,
                'size_bytes' => $disk->size($path),
                'created_at' => now()->setTimestamp($disk->lastModified($path))->toISOString(),
            ];
        }

        usort($backups, fn (array $left, array $right) => strcmp($right['name'], $left['name']));

        return $backups;
    }

    public function create(?string $preserveFilename = null): array
    {
        $this->ensureAppKey();
        $connection = $this->databaseConnection();
        $snapshot = app(NativeDatabaseSnapshot::class)->export($connection);
        $payload = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $compressed = $payload === '' ? false : gzencode($payload, 6);

        if ($compressed === false) {
            throw new RuntimeException('Database backup produced no usable snapshot.');
        }

        $filename = sprintf(
            'campusglide_%s_%s.backup.gz.enc',
            now()->format('Ymd_His_u'),
            substr(str_replace('-', '', (string) Str::uuid()), 0, 8),
        );
        $path = $this->backupPath($filename);

        if (! Storage::disk('local')->put($path, Crypt::encryptString($compressed))) {
            throw new RuntimeException('Unable to save the encrypted database backup to private storage.');
        }

        $this->pruneExpired($preserveFilename);

        return $this->metadata($filename);
    }

    public function restore(string $filename, ?array $safetyBackup = null): array
    {
        $payload = $this->readPayload($filename);
        $snapshot = null;

        if (str_ends_with(strtolower($filename), '.backup.gz.enc')) {
            $snapshot = app(NativeDatabaseSnapshot::class)->validate($payload);
        } elseif ($this->isNativeSnapshot($payload)) {
            $snapshot = app(NativeDatabaseSnapshot::class)->validate($payload);
        } elseif ($payload === '') {
            throw new RuntimeException('The selected backup is invalid or could not be decompressed.');
        }

        $safetyBackup ??= $this->create($filename);
        $warnings = [];

        if ($snapshot !== null) {
            $warnings = app(NativeDatabaseSnapshot::class)->restore($this->databaseConnection(), $snapshot);
        } else {
            $sql = $payload;
            $connection = $this->mysqlConnection();
            $process = Process::timeout(config('system-backups.timeout'))
                ->env($this->processEnvironment($connection))
                ->input($sql)
                ->run($this->restoreCommand($connection));

            if (! $process->successful()) {
                Log::critical('Database restore process failed.', [
                    'backup' => $filename,
                    'safety_backup' => $safetyBackup['name'],
                    'error_output' => $process->errorOutput(),
                ]);

                throw new RuntimeException(
                    "Database restore failed. Safety backup {$safetyBackup['name']} was retained; keep the application in maintenance mode and inspect the server logs.",
                );
            }
        }

        return [
            'safety_backup' => $safetyBackup,
            'warnings' => $warnings,
        ];
    }

    public function assertRestorable(string $filename): void
    {
        $payload = $this->readPayload($filename);

        if (str_ends_with(strtolower($filename), '.backup.gz.enc') || $this->isNativeSnapshot($payload)) {
            app(NativeDatabaseSnapshot::class)->validate($payload);
            $this->databaseConnection();

            return;
        }

        $this->mysqlConnection();
    }

    public function downloadPath(string $filename): string
    {
        $path = $this->backupPath($filename);

        if (! Storage::disk('local')->exists($path)) {
            abort(404);
        }

        return Storage::disk('local')->path($path);
    }

    public function pruneExpired(?string $preserveFilename = null): void
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subDays(config('system-backups.retention_days'))->getTimestamp();

        foreach ($disk->files(config('system-backups.directory')) as $path) {
            if (
                preg_match(self::FILENAME_PATTERN, basename($path))
                && basename($path) !== $preserveFilename
                && $disk->lastModified($path) < $cutoff
                && ! $disk->delete($path)
            ) {
                throw new RuntimeException("Unable to remove expired backup file {$path}.");
            }
        }
    }

    private function metadata(string $filename): array
    {
        $path = $this->backupPath($filename);
        $disk = Storage::disk('local');

        return [
            'name' => $filename,
            'size_bytes' => $disk->size($path),
            'created_at' => now()->setTimestamp($disk->lastModified($path))->toISOString(),
        ];
    }

    private function readPayload(string $filename): string
    {
        $this->ensureAppKey();
        $path = $this->backupPath($filename);
        $disk = Storage::disk('local');

        if (! $disk->exists($path)) {
            throw new RuntimeException('The requested backup does not exist in private storage.');
        }

        $encrypted = $disk->get($path);
        $compressed = Crypt::decryptString($encrypted);
        $sql = gzdecode($compressed);

        if ($sql === false || $sql === '') {
            throw new RuntimeException('The selected backup is invalid or could not be decompressed.');
        }

        return $sql;
    }

    private function isNativeSnapshot(string $payload): bool
    {
        return str_starts_with(ltrim($payload), '{"format":"campusglide-database-backup"');
    }

    private function ensureAppKey(): void
    {
        if (empty(config('app.key'))) {
            throw new RuntimeException('APP_KEY is not configured. Set a stable Laravel application key before creating or restoring encrypted backups.');
        }
    }

    private function backupPath(string $filename): string
    {
        if (! preg_match(self::FILENAME_PATTERN, $filename)) {
            throw new RuntimeException('Invalid backup filename.');
        }

        return trim(config('system-backups.directory'), '/').'/'.$filename;
    }

    private function mysqlConnection(): array
    {
        $name = config('database.default');
        $connection = config("database.connections.{$name}");

        if (! is_array($connection) || ! in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('System database backups currently require a MySQL or MariaDB connection.');
        }

        if (empty($connection['database']) || empty($connection['username'])) {
            throw new RuntimeException('The configured MySQL database name and username are required for backups.');
        }

        return $connection;
    }

    private function databaseConnection(): Connection
    {
        $name = config('database.default');
        $this->mysqlConnection();

        return DB::connection($name);
    }

    private function restoreCommand(array $connection): array
    {
        return [
            config('system-backups.mysql_binary'),
            ...$this->connectionArguments($connection),
            '--default-character-set=utf8mb4',
            '--database='.$connection['database'],
        ];
    }

    private function connectionArguments(array $connection): array
    {
        $arguments = [
            '--user='.$connection['username'],
        ];

        if (! empty($connection['unix_socket'])) {
            $arguments[] = '--socket='.$connection['unix_socket'];
        } else {
            $arguments[] = '--host='.($connection['host'] ?? '127.0.0.1');
            $arguments[] = '--port='.($connection['port'] ?? 3306);
        }

        return $arguments;
    }

    private function processEnvironment(array $connection): array
    {
        return ($connection['password'] ?? '') === ''
            ? []
            : ['MYSQL_PWD' => $connection['password']];
    }
}
