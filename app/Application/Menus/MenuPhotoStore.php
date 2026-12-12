<?php

namespace App\Application\Menus;

use App\Application\Platform\ConnectedTenant;
use App\Application\Platform\PlatformUrls;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Where a menu's cover and its dishes' photos live (root docs/30 §4.1,
 * docs/31 §3): the public disk, under `menus/<tenant subdomain>/`, because
 * the tenant's clients see them. Public URLs, never the private file route.
 */
class MenuPhotoStore
{
    private ?string $subdomain = null;

    public function __construct(
        private ConnectedTenant $tenant,
        private PlatformUrls $urls,
    ) {}

    /** Stores an upload under a fresh name and answers its path on the public disk. */
    public function put(UploadedFile $photo): string
    {
        $extension = strtolower($photo->extension() ?: 'jpg');

        return Storage::disk('public')->putFileAs('menus/'.($this->subdomain() ?: 'tenant'), $photo, Str::uuid().'.'.$extension);
    }

    public function delete(?string $path): void
    {
        if ($path !== null && $path !== '' && ! preg_match('#^https?://#', $path)) {
            Storage::disk('public')->delete($path);
        }
    }

    public function url(?string $path): ?string
    {
        return $path === null || $path === '' ? null : $this->urls->publicFile($path, $this->subdomain());
    }

    private function subdomain(): string
    {
        return $this->subdomain ??= (string) $this->tenant->get()?->subdomain;
    }
}
