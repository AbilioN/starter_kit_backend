<?php

namespace App\Application\UseCases\Platform;

use App\Application\Platform\ConnectedTenant;
use App\Application\Platform\PlatformOutbox;
use App\Application\Platform\PlatformUrls;
use App\Models\PlatformProfile;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The business as the platform's directory shows it (root docs/29 §5.6).
 *
 * Name, kind, description and city are the tenant's to write; logo and
 * colour are read from the tenant's theme at the moment of publishing, so
 * the directory never keeps a copy the theme screen cannot change. Every
 * save writes `profile.published`, listed or not — unlisting is news the
 * platform needs too.
 */
class PublicProfileUseCase
{
    public function __construct(
        private PlatformOutbox $outbox,
        private PlatformUrls $urls,
    ) {}

    /** @return array<string, mixed> the profile as the panel edits it */
    public function current(): array
    {
        $profile = PlatformProfile::query()->first();
        $tenant = $this->tenant();

        return [
            'listed' => (bool) ($profile?->listed ?? false),
            'name' => $profile?->name ?? $tenant->name,
            'kind' => $profile?->kind,
            'description' => $profile?->description,
            'city' => $profile?->city,
            // Read-only here: the theme's (Settings > Branding).
            'logo_url' => $this->urls->publicFile($tenant->logo_path, $tenant->subdomain),
            'primary_color' => $tenant->theme_primary_color,
            'kind_suggestions' => PlatformProfile::KIND_SUGGESTIONS,
            'published_at' => $profile?->published_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array{listed: bool, name: string, kind?: ?string, description?: ?string, city?: ?string}  $data
     * @return array<string, mixed>
     */
    public function save(array $data, ?string $adminId): array
    {
        DB::transaction(function () use ($data, $adminId) {
            $profile = PlatformProfile::query()->lockForUpdate()->first() ?? new PlatformProfile;

            $profile->fill([
                'listed' => (bool) $data['listed'],
                'name' => trim($data['name']),
                'kind' => $this->clean($data['kind'] ?? null),
                'description' => $this->clean($data['description'] ?? null),
                'city' => $this->clean($data['city'] ?? null),
                'published_at' => now(),
                'updated_by_admin_id' => $adminId,
            ]);
            $profile->save();

            $this->outbox->record('profile.published', $this->published($profile));
        });

        return $this->current();
    }

    /**
     * The theme changed: the directory's logo and colour follow, if this
     * tenant ever published a profile. Not in the theme's transaction — the
     * theme lives in the landlord database — but written right after it.
     */
    public function republishIfPublished(): void
    {
        DB::transaction(function () {
            $profile = PlatformProfile::query()->first();

            if ($profile?->published_at !== null) {
                $this->outbox->record('profile.published', $this->published($profile));
            }
        });
    }

    /** @return array<string, mixed>|null the platform's GET /profile, or null when not listed */
    public function listed(): ?array
    {
        $profile = PlatformProfile::query()->first();

        return $profile !== null && $profile->listed ? $this->published($profile) : null;
    }

    /** @return array<string, mixed> the `profile.published` payload */
    private function published(PlatformProfile $profile): array
    {
        $tenant = $this->tenant();

        return [
            'name' => $profile->name ?? $tenant->name,
            'kind' => $profile->kind,
            'description' => $profile->description,
            'city' => $profile->city,
            'logo_url' => $this->urls->publicFile($tenant->logo_path, $tenant->subdomain),
            'primary_color' => $tenant->theme_primary_color,
            'listed' => (bool) $profile->listed,
            'crm_base_url' => $this->urls->crmBaseUrl($tenant->subdomain),
        ];
    }

    private function tenant(): Tenant
    {
        return app(ConnectedTenant::class)->get()
            ?? throw new \RuntimeException('No tenant owns the connected database.');
    }

    private function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
