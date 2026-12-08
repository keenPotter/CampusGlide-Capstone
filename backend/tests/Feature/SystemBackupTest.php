<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SystemBackupService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Process;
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
        Process::fake(fn () => Process::result(output: '-- MySQL dump'."\nCREATE TABLE vehicles (id INT);"));

        $auditLogger = \Mockery::mock(AuditLogger::class);
        $auditLogger->shouldReceive('logAction')
            ->once()
            ->withArgs(fn ($request, $action, $table, $targetId, $actor, $metadata) => $action === 'CREATE_DATABASE_BACKUP'
                && $table === 'system_backups'
                && str_ends_with($targetId, '.sql.gz.enc')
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
        $this->assertNotSame('-- MySQL dump', $stored);
        $this->assertStringContainsString('CREATE TABLE vehicles', gzdecode(Crypt::decryptString($stored)));

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/system-backups')
            ->assertOk()
            ->assertJsonPath('data.0.name', $filename);

        $this->actingAs($superAdmin, 'sanctum')
            ->get('/api/system-backups/'.$filename.'/download')
            ->assertOk()
            ->assertDownload($filename);
    }

    public function test_restore_creates_a_safety_backup_before_importing_the_selected_backup(): void
    {
        Storage::fake('local');
        $this->useMysqlConfiguration();

        $filename = 'campusglide_20261206_114000_123456_abcd1234.sql.gz.enc';
        Storage::disk('local')->put(
            'system-backups/'.$filename,
            Crypt::encryptString(gzencode('-- source backup'."\nCREATE TABLE trips (id INT);")),
        );

        Process::fake([
            '*' => Process::sequence([
                Process::result(output: '-- safety snapshot'),
                Process::result(),
            ]),
        ]);

        $safetyBackup = app(SystemBackupService::class)->restore($filename);

        $this->assertStringStartsWith('campusglide_', $safetyBackup['name']);
        $this->assertNotSame($filename, $safetyBackup['name']);
        Process::assertRanInOrder([
            fn ($process) => is_array($process->command) && str_contains($process->command[0], 'mysqldump'),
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

    private function user(string $role): User
    {
        $user = new User(['role' => $role]);
        $user->id = random_int(1, 100000);

        return $user;
    }
}
