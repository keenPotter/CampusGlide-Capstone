<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class SystemBackupRestoreStatus
{
    private const DIRECTORY = 'system-backup-restores';

    public function start(string $filename): string
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::DIRECTORY);
        $lockPath = $disk->path(self::DIRECTORY.'/active.lock');
        $lock = @fopen($lockPath, 'x');

        if ($lock === false) {
            if (file_exists($lockPath)) {
                throw new RuntimeException('Another database restore is already running.');
            }

            throw new RuntimeException('Unable to create a database restore lock in private storage.');
        }

        $id = (string) Str::uuid();

        try {
            if (fwrite($lock, $id) === false) {
                throw new RuntimeException('Unable to write the database restore lock.');
            }

            $this->write($id, [
                'id' => $id,
                'backup' => $filename,
                'state' => 'running',
                'message' => 'Restore is running. The server will create a safety backup before replacing the database.',
                'safety_backup' => null,
                'created_at' => now()->toISOString(),
                'updated_at' => now()->toISOString(),
            ]);
        } catch (\Throwable $exception) {
            fclose($lock);
            $disk->delete(self::DIRECTORY.'/active.lock');

            throw $exception;
        }

        fclose($lock);

        return $id;
    }

    public function update(string $id, array $changes): array
    {
        $status = $this->find($id);

        if ($status === null) {
            throw new RuntimeException('The restore status record is missing.');
        }

        $status = array_merge($status, $changes, ['updated_at' => now()->toISOString()]);
        $this->write($id, $status);

        return $status;
    }

    public function find(string $id): ?array
    {
        $path = $this->statusPath($id);
        $disk = Storage::disk('local');

        if (! $disk->exists($path)) {
            return null;
        }

        try {
            $status = json_decode($disk->get($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('The restore status record is invalid.', previous: $exception);
        }

        return is_array($status) ? $status : null;
    }

    public function release(string $id): void
    {
        $disk = Storage::disk('local');
        $lockPath = self::DIRECTORY.'/active.lock';

        if ($disk->exists($lockPath) && trim($disk->get($lockPath)) === $id) {
            $disk->delete($lockPath);
        }
    }

    private function write(string $id, array $status): void
    {
        if (! Storage::disk('local')->put($this->statusPath($id), json_encode($status, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Unable to save the database restore status.');
        }
    }

    private function statusPath(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Invalid database restore identifier.');
        }

        return self::DIRECTORY.'/'.$id.'.json';
    }
}
