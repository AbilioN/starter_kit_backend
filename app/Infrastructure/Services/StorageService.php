<?php

namespace App\Infrastructure\Services;

use App\Domain\Services\StorageServiceInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StorageService implements StorageServiceInterface
{
    public function store(UploadedFile $file, string $folder, string $disk = 'local'): array
    {
        $extension = $file->getClientOriginalExtension();
        $storedName = Str::uuid() . '.' . $extension;
        $path = $file->storeAs($folder, $storedName, $disk);

        return [
            'original_name' => $file->getClientOriginalName(),
            'stored_name' => $storedName,
            'disk' => $disk,
            'path' => $path,
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
        ];
    }

    public function delete(string $path, string $disk = 'local'): void
    {
        Storage::disk($disk)->delete($path);
    }

    public function url(string $path, string $disk = 'local'): string
    {
        if ($disk === 's3') {
            return Storage::disk('s3')->url($path);
        }

        // Use APP_URL explicitly — url() inside Docker reads the proxied Host header
        // which may omit the port, generating a wrong URL.
        return $this->addressedToCurrentTenant(
            '/api/files/serve/' . rtrim(strtr(base64_encode($path), '+/', '-_'), '=')
        );
    }

    /**
     * The serve route sits behind IdentifyTenant, so its URL has to say which
     * tenant it belongs to — APP_URL alone answered "Tenant not found." for
     * every file. Two forms, matching the two IdentifyTenant accepts and the
     * two the panel uses (`buildTenantApiOrigin` / `appendTenantQueryParam`):
     *
     * - the tenant's subdomain prefixed onto APP_URL's host, as in production;
     * - `?tenant=` on APP_URL, only in local/testing and only when the current
     *   request was not itself made on the tenant's subdomain.
     */
    private function addressedToCurrentTenant(string $path): string
    {
        $base = rtrim(config('app.url'), '/');
        $tenant = app()->bound('currentTenant') ? app('currentTenant') : null;

        if ($tenant === null) {
            return $base . $path;
        }

        $onSubdomain = str_starts_with(request()->getHost(), $tenant->subdomain . '.');

        if (app()->environment(['local', 'testing']) && ! $onSubdomain) {
            return $base . $path . '?tenant=' . rawurlencode($tenant->subdomain);
        }

        $parts = parse_url($base);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return ($parts['scheme'] ?? 'http') . '://' . $tenant->subdomain . '.' . ($parts['host'] ?? 'localhost') . $port . $path;
    }

    public function temporaryUrl(string $path, string $disk = 's3', int $minutes = 60): string
    {
        return Storage::disk($disk)->temporaryUrl($path, now()->addMinutes($minutes));
    }
}
