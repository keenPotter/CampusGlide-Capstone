<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SystemBackupRestoreStatus;
use App\Services\SystemBackupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class SystemBackupController extends Controller
{
    public function index(SystemBackupService $backups)
    {
        return response()->json(['data' => $backups->all()]);
    }

    public function store(Request $request, SystemBackupService $backups, AuditLogger $auditLogger)
    {
        $backup = $backups->create();
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new \LogicException('An authenticated user is required to create a database backup.');
        }

        $auditLogger->logAction(
            $request,
            'CREATE_DATABASE_BACKUP',
            'system_backups',
            $backup['name'],
            $actor,
            ['size_bytes' => $backup['size_bytes']],
        );

        return response()->json(['data' => $backup], 201);
    }

    public function download(string $filename, SystemBackupService $backups): BinaryFileResponse
    {
        return response()->download(
            $backups->downloadPath($filename),
            $filename,
            ['Cache-Control' => 'private, no-store'],
        );
    }

    public function restore(
        Request $request,
        string $filename,
        SystemBackupService $backups,
        SystemBackupRestoreStatus $statuses,
    ) {
        $request->validate(['confirmation' => ['required', 'in:RESTORE']]);

        if (! str_ends_with(strtolower($filename), '.backup.gz.enc')) {
            return response()->json([
                'message' => 'The web restore supports new native .backup.gz.enc files. Restore older .sql.gz.enc backups from the server command line.',
            ], 422);
        }

        try {
            $backups->assertRestorable($filename);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        try {
            $restoreId = $statuses->start($filename);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        $statusUrl = URL::temporarySignedRoute(
            'system-backups.restore-status',
            now()->addDay(),
            ['restoreId' => $restoreId],
            false,
        );

        try {
            if (function_exists('set_time_limit')) {
                set_time_limit((int) config('system-backups.timeout') + 60);
            }
            if (function_exists('ignore_user_abort')) {
                ignore_user_abort(true);
            }

            $exitCode = Artisan::call('backups:restore', [
                'filename' => $filename,
                '--force' => true,
                '--restore-id' => $restoreId,
            ]);

            $status = $statuses->find($restoreId);

            if ($exitCode !== 0) {
                if ($status !== null && ($status['state'] ?? null) !== 'failed') {
                    $status = $statuses->update($restoreId, [
                        'state' => 'failed',
                        'message' => 'Restore failed. Check the server logs and verify the database before bringing the application back online.',
                    ]);
                }

                return response()->json([
                    'message' => $status['message'] ?? 'Restore failed. Check the server logs and verify the database.',
                    'data' => $status === null ? null : array_merge($status, ['status_url' => $statusUrl]),
                ], 500);
            }

            if (! in_array($status['state'] ?? null, ['completed', 'completed_with_warnings'], true)) {
                throw new RuntimeException('The restore command completed without recording its final status.');
            }

            return response()->json([
                'data' => array_merge($status, ['status_url' => $statusUrl]),
            ]);
        } catch (Throwable $exception) {
            Log::critical('Synchronous database backup restore failed.', [
                'restore_id' => $restoreId,
                'backup' => $filename,
                'exception' => $exception,
            ]);

            $status = $statuses->find($restoreId);
            if ($status !== null && ! in_array($status['state'] ?? null, ['completed', 'completed_with_warnings', 'failed'], true)) {
                $status = $statuses->update($restoreId, [
                    'state' => 'failed',
                    'message' => 'Restore failed. Check the server logs and verify the database before bringing the application back online.',
                ]);
            }

            return response()->json([
                'message' => $status['message'] ?? 'Restore failed. Check the server logs and verify the database.',
                'data' => $status === null ? null : array_merge($status, ['status_url' => $statusUrl]),
            ], 500);
        } finally {
            $statuses->release($restoreId);
        }
    }

    public function restoreStatus(string $restoreId, SystemBackupRestoreStatus $statuses)
    {
        $status = $statuses->find($restoreId);

        if ($status === null) {
            abort(404);
        }

        return response()->json(['data' => $status]);
    }
}
