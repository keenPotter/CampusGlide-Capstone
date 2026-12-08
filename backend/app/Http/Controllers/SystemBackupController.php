<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SystemBackupService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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
}
