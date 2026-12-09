<?php

namespace App\Infrastructure\DataTransfer;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Where uploaded spreadsheets, their working copies and finished exports live
 * while they are needed — and nowhere else.
 *
 * A disk of its own, built here rather than taken from config, for two
 * reasons. A tenant's `storage` provider re-points the default disks at its
 * own bucket, and these are WORKING files read by a chain of jobs on every
 * container: `./storage` is bind-mounted into app, horizon and scheduler, so
 * a local path is the one thing they all see the same. And they are never
 * served by `/api/files/serve`: an import file belongs to the import row
 * that names it, an export to the person who asked for it, and only the
 * data-transfer endpoints, which check exactly that, hand them out.
 *
 * Paths are namespaced by tenant database, because every tenant's local
 * files share one tree and a path alone says nothing about whose it is.
 */
class DataTransferStorage
{
    private ?Filesystem $disk = null;

    public function disk(): Filesystem
    {
        return $this->disk ??= Storage::build([
            'driver' => 'local',
            'root' => storage_path('app/private/data-transfer'),
            'throw' => true,
        ]);
    }

    /** A fresh relative path for a new file of this kind. */
    public function newPath(string $kind, string $extension): string
    {
        $tenant = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) config('database.connections.tenant.database'));

        return sprintf('%s/%s/%s.%s', basename($tenant), $kind, (string) Str::uuid(), ltrim($extension, '.'));
    }

    public function absolute(string $relative): string
    {
        return $this->disk()->path($relative);
    }

    public function ensureDirectoryFor(string $relative): string
    {
        $absolute = $this->absolute($relative);

        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0775, true);
        }

        return $absolute;
    }

    public function delete(?string $relative): void
    {
        if ($relative !== null && $relative !== '' && $this->disk()->exists($relative)) {
            $this->disk()->delete($relative);
        }
    }
}
