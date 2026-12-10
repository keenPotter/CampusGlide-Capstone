<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NativeDatabaseSnapshot;
use App\Services\SystemBackupRestoreStatus;
use App\Services\SystemBackupService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SystemBackupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
    }

    public function test_non_super_admins_cannot_create_list_or_download_backups(): void
    {
        Storage::fake('local');
        $administrator = $this->user(User::ROLE_ADMINISTRATOR);
        $staff = $this->user(User::ROLE_STAFF);
        $faculty = $this->user(User::ROLE_FACULTY);

        foreach ([$administrator, $staff, $faculty] as $user) {
            $this->actingAs($user, 'sanctum')
                ->getJson('/api/system-backups')
                ->assertForbidden();

            $this->actingAs($user, 'sanctum')
                ->postJson('/api/system-backups')
                ->assertForbidden();

            $this->actingAs($user, 'sanctum')
                ->getJson('/api/system-backups/test.sql.gz.enc/download')
                ->assertForbidden();

            $this->actingAs($user, 'sanctum')
                ->postJson('/api/system-backups/test.sql.gz.enc/restore', ['confirmation' => 'RESTORE'])
                ->assertForbidden();
        }

        Process::preventStrayProcesses();
        Process::fake();

        $this->assertSame([], app(SystemBackupService::class)->all());
        Process::assertNothingRan();
    }

    public function test_super_admin_can_create_and_list_an_encrypted_backup(): void
    {
        Storage::fake('local');
        $this->useMysqlConfiguration();
        Process::preventStrayProcesses();
        Process::fake();
        $this->mockDatabaseConnection();

        $auditLogger = \Mockery::mock(AuditLogger::class);
        $auditLogger->shouldReceive('logAction')
            ->once()
            ->withArgs(fn ($request, $action, $table, $targetId, $actor, $metadata) => $action === 'CREATE_DATABASE_BACKUP'
                && $table === 'system_backups'
                && str_ends_with($targetId, '.backup.gz.enc')
                && $actor->role === User::ROLE_SUPER_ADMIN
                && isset($metadata['size_bytes']));
        $this->app->instance(AuditLogger::class, $auditLogger);

        $superAdmin = $this->user(User::ROLE_SUPER_ADMIN);
        $response = $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/system-backups')
            ->assertCreated()
            ->assertJsonStructure(['data' => ['name', 'size_bytes', 'created_at']]);

        $filename = $response->json('data.name');
        $stored = Storage::disk('local')->get('system-backups/'.$filename);
        $snapshot = json_decode(gzdecode(Crypt::decryptString($stored)), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('campusglide-database-backup', $snapshot['format']);
        $this->assertSame([base64_encode('42')], $snapshot['database']['tables'][0]['rows'][0]);

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/system-backups')
            ->assertOk()
            ->assertJsonPath('data.0.name', $filename);

        $this->actingAs($superAdmin, 'sanctum')
            ->get('/api/system-backups/'.$filename.'/download')
            ->assertOk()
            ->assertDownload($filename);

        Process::assertNothingRan();
    }

    public function test_native_backup_restores_without_mysql_command_line_tools(): void
    {
        Storage::fake('local');
        $this->useMysqlConfiguration();
        Process::preventStrayProcesses();
        Process::fake();
        $connection = $this->mockDatabaseConnection();

        $backup = app(SystemBackupService::class)->create();
        $this->assertStringEndsWith('.backup.gz.enc', $backup['name']);

        app(SystemBackupService::class)->assertRestorable($backup['name']);
        $result = app(SystemBackupService::class)->restore($backup['name'], ['name' => 'safety.backup.gz.enc']);

        $connection->shouldHaveReceived('insert')->once();
        $connection->shouldHaveReceived('unprepared')->with('SET FOREIGN_KEY_CHECKS=0')->once();
        $this->assertSame([], $result['warnings']);
        Process::assertNothingRan();
    }

    public function test_restore_does_not_replay_queued_jobs_from_a_snapshot(): void
    {
        $connection = \Mockery::mock(Connection::class);
        $connection->shouldReceive('select')->twice()->andReturn([]);
        $connection->shouldReceive('selectOne')
            ->once()
            ->andReturn((object) ['enabled' => 1]);
        $connection->shouldReceive('unprepared')->andReturn(true);
        $connection->shouldNotReceive('insert');

        app(NativeDatabaseSnapshot::class)->restore($connection, [
            'database' => [
                'tables' => [[
                    'name' => 'jobs',
                    'create_sql' => 'CREATE TABLE `jobs` (`id` int NOT NULL)',
                    'columns' => ['id'],
                    'rows' => [[base64_encode('19')]],
                ]],
                'views' => [],
                'triggers' => [],
                'routines' => [],
            ],
        ]);
    }

    public function test_native_restore_skips_unrestorable_views_and_continues(): void
    {
        $connection = \Mockery::mock(Connection::class);
        $connection->shouldReceive('select')->twice()->andReturn([]);
        $connection->shouldReceive('selectOne')
            ->once()
            ->andReturn((object) ['enabled' => 1]);
        $executed = [];
        $connection->shouldReceive('unprepared')
            ->andReturnUsing(function (string $sql) use (&$executed) {
                $executed[] = $sql;
                if ($sql === 'CREATE VIEW `stale_view`') {
                    throw new \RuntimeException('Unknown column in view definition.');
                }

                return true;
            });

        $skippedViews = app(NativeDatabaseSnapshot::class)->restore($connection, [
            'database' => [
                'tables' => [],
                'views' => [
                    ['name' => 'stale_view', 'create_sql' => 'CREATE VIEW `stale_view`'],
                    ['name' => 'valid_view', 'create_sql' => 'CREATE VIEW `valid_view`'],
                ],
                'triggers' => [],
                'routines' => [],
            ],
        ]);

        $this->assertSame(['stale_view'], $skippedViews);
        $this->assertContains('CREATE VIEW `valid_view`', $executed);
        $this->assertContains('SET FOREIGN_KEY_CHECKS=1', $executed);
    }

    public function test_restore_normalizes_legacy_driver_views_and_removes_database_definers(): void
    {
        $connection = \Mockery::mock(Connection::class);
        $connection->shouldReceive('select')->twice()->andReturn([]);
        $connection->shouldReceive('selectOne')
            ->once()
            ->andReturn((object) ['enabled' => 1]);
        $executed = [];
        $connection->shouldReceive('unprepared')
            ->andReturnUsing(function (string $sql) use (&$executed) {
                $executed[] = $sql;

                return true;
            });

        $skippedViews = app(NativeDatabaseSnapshot::class)->restore($connection, [
            'database' => [
                'tables' => [],
                'views' => [
                    [
                        'name' => 'driver_availability',
                        'create_sql' => 'CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `driver_availability` AS SELECT `d`.`id` FROM `drivers` `d` JOIN `users` `u` ON (`d`.`user_id` = `u`.`id`)',
                    ],
                    [
                        'name' => 'scheduled_trips',
                        'create_sql' => 'CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW `scheduled_trips` AS SELECT `d`.`id` FROM `drivers` `d` JOIN `users` `d_user` ON (`d`.`user_id` = `d_user`.`id`)',
                    ],
                ],
                'triggers' => [],
                'routines' => [],
            ],
        ]);

        $restoredViewSql = implode("\n", array_filter(
            $executed,
            fn (string $sql) => str_starts_with($sql, 'CREATE'),
        ));

        $this->assertSame([], $skippedViews);
        $this->assertStringNotContainsString('DEFINER=', $restoredViewSql);
        $this->assertStringNotContainsString('`d`.`user_id`', $restoredViewSql);
        $this->assertStringContainsString('`u`.`driver_id` = `d`.`id`', $restoredViewSql);
        $this->assertStringContainsString('`d_user`.`driver_id` = `d`.`id`', $restoredViewSql);
    }

    public function test_super_admin_can_restore_without_a_queue_worker(): void
    {
        Storage::fake('local');
        $this->useMysqlConfiguration();
        Queue::fake();
        $this->mockDatabaseConnection();
        $backup = app(SystemBackupService::class)->create();
        $filename = $backup['name'];
        $safetyBackup = 'campusglide_20261210_010000_123456_abcd1234.backup.gz.enc';

        Artisan::shouldReceive('call')
            ->once()
            ->withArgs(function ($command, $arguments) use ($safetyBackup) {
                app(SystemBackupRestoreStatus::class)->update($arguments['--restore-id'], [
                    'state' => 'completed',
                    'message' => 'Restore completed successfully.',
                    'safety_backup' => $safetyBackup,
                ]);

                return $command === 'backups:restore'
                    && $arguments['filename'] !== ''
                    && $arguments['--force'] === true;
            })
            ->andReturn(0);

        $response = $this->actingAs($this->user(User::ROLE_SUPER_ADMIN), 'sanctum')
            ->postJson('/api/system-backups/'.$filename.'/restore', ['confirmation' => 'RESTORE'])
            ->assertOk()
            ->assertJsonPath('data.state', 'completed')
            ->assertJsonPath('data.backup', $filename)
            ->assertJsonPath('data.safety_backup', $safetyBackup)
            ->assertJsonStructure(['data' => ['status_url']]);

        Queue::assertNothingPushed();
        $statusUrl = $response->json('data.status_url');
        $this->getJson($statusUrl)
            ->assertOk()
            ->assertJsonPath('data.state', 'completed')
            ->assertJsonPath('data.backup', $filename);
        $this->assertFalse(Storage::disk('local')->exists('system-backup-restores/active.lock'));
    }

    public function test_restore_creates_a_safety_backup_before_importing_the_selected_backup(): void
    {
        Storage::fake('local');
        $this->useMysqlConfiguration();
        $this->mockDatabaseConnection();

        $filename = 'campusglide_20261206_114000_123456_abcd1234.sql.gz.enc';
        Storage::disk('local')->put(
            'system-backups/'.$filename,
            Crypt::encryptString(gzencode('-- source backup'."\nCREATE TABLE trips (id INT);")),
        );

        Process::fake(['*' => Process::result()]);

        $result = app(SystemBackupService::class)->restore($filename);

        $this->assertStringStartsWith('campusglide_', $result['safety_backup']['name']);
        $this->assertStringEndsWith('.backup.gz.enc', $result['safety_backup']['name']);
        $this->assertSame([], $result['warnings']);
        Process::assertRanInOrder([
            fn ($process) => is_array($process->command) && str_contains($process->command[0], 'mysql'),
        ]);
    }

    public function test_backup_service_rejects_non_mysql_connections(): void
    {
        config(['database.default' => 'sqlite']);
        Process::preventStrayProcesses();
        Process::fake();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('require a MySQL or MariaDB connection');

        app(SystemBackupService::class)->create();
    }

    public function test_backup_requires_an_application_key_before_running_database_tools(): void
    {
        $this->useMysqlConfiguration();
        config(['app.key' => '']);
        Process::preventStrayProcesses();
        Process::fake();

        try {
            app(SystemBackupService::class)->create();
            $this->fail('A missing application key must prevent backup creation.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('APP_KEY is not configured', $exception->getMessage());
        }

        Process::assertNothingRan();
    }

    private function useMysqlConfiguration(): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => 3306,
            'database.connections.mysql.database' => 'campusglide_test',
            'database.connections.mysql.username' => 'test_user',
            'database.connections.mysql.password' => 'test_password',
            'database.connections.mysql.unix_socket' => '',
        ]);
    }

    private function mockDatabaseConnection(): Connection
    {
        $connection = \Mockery::mock(Connection::class);
        $connection->shouldReceive('transaction')
            ->once()
            ->andReturnUsing(fn (callable $callback) => $callback());
        $connection->shouldReceive('select')
            ->andReturnUsing(function (string $query) {
                if (str_contains($query, "TABLE_TYPE = 'BASE TABLE'")) {
                    return [(object) ['table_name' => 'vehicles']];
                }

                if (str_contains($query, 'information_schema.COLUMNS')) {
                    return [(object) ['column_name' => 'id', 'extra' => 'auto_increment']];
                }

                if (str_contains($query, "TABLE_TYPE = 'VIEW'") || str_contains($query, 'SHOW TRIGGERS')) {
                    return [];
                }

                if (str_contains($query, 'information_schema.ROUTINES')) {
                    return [];
                }

                return [];
            });
        $connection->shouldReceive('selectOne')
            ->andReturnUsing(function (string $query) {
                if (str_contains($query, '@@FOREIGN_KEY_CHECKS')) {
                    return (object) ['enabled' => 1];
                }

                return (object) [
                    'Table' => 'vehicles',
                    'Create Table' => 'CREATE TABLE `vehicles` (`id` int NOT NULL, PRIMARY KEY (`id`))',
                ];
            });
        $connection->shouldReceive('cursor')
            ->andReturnUsing(fn () => (function () {
                yield (object) ['id' => 42];
            })());
        $connection->shouldReceive('unprepared')->andReturn(true);
        $connection->shouldReceive('insert')->andReturn(true);

        DB::shouldReceive('connection')->with('mysql')->andReturn($connection);

        return $connection;
    }

    private function user(string $role): User
    {
        $user = new User(['role' => $role]);
        $user->id = random_int(1, 100000);

        return $user;
    }
}
