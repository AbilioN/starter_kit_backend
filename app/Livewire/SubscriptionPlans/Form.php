<?php

namespace App\Livewire\SubscriptionPlans;

use App\Application\UseCases\GodAdmin\CreateSubscriptionPlanUseCase;
use App\Application\UseCases\GodAdmin\UpdateSubscriptionPlanUseCase;
use App\Domain\Repositories\InfrastructureProviderRepositoryInterface;
use App\Domain\Repositories\SubscriptionPlanRepositoryInterface;
use App\Domain\Services\IconResizingServiceInterface;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithFileUploads;

class Form extends Component
{
    use WithFileUploads;

    /** MB values for the storage shortcut list - 256MB/512MB/1-2-5-10-50-100GB. */
    public const STORAGE_PRESETS = [256, 512, 1024, 2048, 5120, 10240, 51200, 102400];

    public ?string $planId = null;

    public string $name = '';

    public string $slug = '';

    public ?int $priceCents = null;

    public bool $isActive = true;

    public bool $featureChat = false;

    public bool $featureFileUpload = false;

    public bool $featureNotifications = false;

    public bool $featureAiAgent = false;

    public int $maxAdmins = 5;

    /**
     * Blank means unlimited, like the storage and backup ceilings beside it.
     *
     * A string rather than an int because "" and 0 must stay distinguishable:
     * EnforcePlanLimitUseCase reads a null limit as no cap, so a tier typing 0
     * would forbid every field while a blank one forbids none.
     */
    public string $maxCustomFields = '';

    public int $maxUsers = 100;

    /**
     * Shortcut list for the common case, so nobody has to do MB math for a
     * "5 GB" plan - value is either one of self::STORAGE_PRESETS' keys (as
     * a string, matching wire:model on a <select>), 'unlimited', or
     * 'custom' (reveals $maxStorageMbCustom for a manual value).
     */
    public string $maxStoragePreset = '1024';

    public ?int $maxStorageMbCustom = null;

    public bool $isPublic = false;

    public ?string $tertiaryColor = null;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $iconUpload = null;

    public array $iconPaths = [];

    /** '' means "no default" — same convention as a clearable <select>. */
    public string $broadcastingProviderId = '';

    public string $storageProviderId = '';

    public string $aiProviderId = '';

    public string $backupProviderId = '';

    /** Plans predating backups keep being backed up — absence is not "off". */
    public bool $featureBackup = true;

    /**
     * The agenda ships on every plan, including the base one. It is the screen
     * the product is used FROM, so gating it would mean selling a diary that
     * cannot be opened. The toggle exists so a vertical that has no use for it
     * can hide it, not as a paywall — hence the default.
     */
    public bool $featureAgenda = true;

    /**
     * Route optimisation is off by default, and that is the one commercial
     * decision on this screen: it is the feature that costs money per use when
     * a real maps provider is behind it. A plan that includes it is a plan that
     * priced it.
     */
    public bool $featureRouteOptimization = false;

    /** Hours between backups. '' = never, which is the only way to switch a plan's backups off through limits. */
    public string $backupFrequencyHours = '24';

    public int $backupRetentionDays = 30;

    /** MB ceiling for everything this tenant has stored; '' = uncapped. */
    public string $backupMaxTotalMb = '10240';

    private SubscriptionPlanRepositoryInterface $subscriptionPlanRepository;

    // Livewire re-instantiates the component via `new static` on every
    // request (initial load and every subsequent AJAX update) without going
    // through the container, so a custom __construct() with a required
    // param blows up ("Too few arguments... 0 passed"). boot() is Livewire's
    // own hook for this — it IS called through the container with method
    // injection, automatically, before mount() and before every update.
    public function boot(SubscriptionPlanRepositoryInterface $subscriptionPlanRepository): void
    {
        $this->subscriptionPlanRepository = $subscriptionPlanRepository;
    }

    public function mount(?string $planId = null): void
    {
        if (! $planId) {
            return;
        }

        $plan = $this->subscriptionPlanRepository->findById($planId);

        if (! $plan) {
            abort(404);
        }

        $this->planId = $plan->id;
        $this->name = $plan->name;
        $this->slug = $plan->slug;
        $this->priceCents = $plan->priceCents;
        $this->isActive = $plan->isActive;
        $this->featureChat = (bool) ($plan->features['chat'] ?? false);
        $this->featureFileUpload = (bool) ($plan->features['file_upload'] ?? false);
        $this->featureNotifications = (bool) ($plan->features['notifications'] ?? false);
        $this->featureAiAgent = (bool) ($plan->features['ai_agent'] ?? false);
        $this->maxAdmins = (int) ($plan->limits['max_admins'] ?? 5);
        // In mount() as well as save(), because a limit read only on save is a
        // limit the first GodAdmin to touch an unrelated field silently wipes —
        // the exact failure starter_kit_backend/docs/06-tenant-defined-fields.md
            // records for the agenda feature flag.
        $this->maxCustomFields = array_key_exists('max_custom_fields', $plan->limits ?? [])
            ? (string) ($plan->limits['max_custom_fields'] ?? '')
            : '';
        $this->maxUsers = (int) ($plan->limits['max_users'] ?? 100);

        // Key present but null means "unlimited" (see UploadFileUseCase /
        // ChangeTenantSubscriptionPlanUseCase - absence of a storage limit
        // setting is how "no cap" is represented everywhere it's enforced).
        // Key absent entirely (older plan, field didn't exist yet) defaults
        // to the same 1GB the field always defaulted to.
        if (array_key_exists('max_storage_mb', $plan->limits) && $plan->limits['max_storage_mb'] === null) {
            $this->maxStoragePreset = 'unlimited';
        } else {
            $storageMb = (int) ($plan->limits['max_storage_mb'] ?? 1024);
            if (in_array($storageMb, self::STORAGE_PRESETS, true)) {
                $this->maxStoragePreset = (string) $storageMb;
            } else {
                $this->maxStoragePreset = 'custom';
                $this->maxStorageMbCustom = $storageMb;
            }
        }

        $this->isPublic = $plan->isPublic;
        $this->tertiaryColor = $plan->tertiaryColor;
        $this->iconPaths = $plan->iconPaths;
        $this->broadcastingProviderId = $plan->broadcastingProviderId ?? '';
        $this->storageProviderId = $plan->storageProviderId ?? '';
        $this->aiProviderId = $plan->aiProviderId ?? '';
        $this->backupProviderId = $plan->backupProviderId ?? '';
        $this->featureBackup = (bool) ($plan->features['backup'] ?? true);
        // Absence means "on" for the agenda and "off" for routing, matching
        // their defaults: plans written before either existed should keep
        // working and should not silently acquire a metered feature.
        $this->featureAgenda = (bool) ($plan->features['agenda'] ?? true);
        $this->featureRouteOptimization = (bool) ($plan->features['route_optimization'] ?? false);
        $this->backupFrequencyHours = array_key_exists('backup_frequency_hours', $plan->limits)
            ? (string) ($plan->limits['backup_frequency_hours'] ?? '')
            : '24';
        $this->backupRetentionDays = (int) ($plan->limits['backup_retention_days'] ?? 30);
        $this->backupMaxTotalMb = array_key_exists('backup_max_total_mb', $plan->limits)
            ? (string) ($plan->limits['backup_max_total_mb'] ?? '')
            : '10240';
    }

    public function save(
        CreateSubscriptionPlanUseCase $createSubscriptionPlan,
        UpdateSubscriptionPlanUseCase $updateSubscriptionPlan,
        IconResizingServiceInterface $iconResizingService,
    ): void {
        $this->validate([
            // A 0 here is not "unlimited" — EnforcePlanLimitUseCase reads null
            // as no cap, so 0 would be a plan that forbids every custom field.
            // The blade's min="1" is a client-side hint; this is the guard.
            'maxCustomFields' => ['nullable', 'integer', 'min:1'],
            'name' => 'required|string|max:255',
            'slug' => 'required|string|max:255|regex:/^[a-z0-9-]+$/',
            'priceCents' => 'nullable|integer|min:0',
            'tertiaryColor' => 'nullable|string|regex:/^#[0-9a-fA-F]{6}$/',
            'iconUpload' => 'nullable|image|max:4096',
            'maxStorageMbCustom' => 'required_if:maxStoragePreset,custom|nullable|integer|min:1',
            'backupFrequencyHours' => 'nullable|integer|min:1',
            'backupRetentionDays' => 'required|integer|min:1',
            'backupMaxTotalMb' => 'nullable|integer|min:1',
        ]);

        $actorId = Auth::guard('godadmin')->id();
        $features = [
            'chat' => $this->featureChat,
            'file_upload' => $this->featureFileUpload,
            'notifications' => $this->featureNotifications,
            'ai_agent' => $this->featureAiAgent,
            'backup' => $this->featureBackup,
            'agenda' => $this->featureAgenda,
            'route_optimization' => $this->featureRouteOptimization,
        ];
        $limits = [
            'max_admins' => $this->maxAdmins,
            'max_custom_fields' => $this->maxCustomFields === '' ? null : (int) $this->maxCustomFields,
            'max_users' => $this->maxUsers,
            // null = unlimited - see UploadFileUseCase::enforceStorageLimit()
            // and ChangeTenantSubscriptionPlanUseCase::syncLimitsFromPlan(),
            // both treat "no limits.max_storage_mb setting" as no cap.
            'max_storage_mb' => match ($this->maxStoragePreset) {
                'unlimited' => null,
                'custom' => $this->maxStorageMbCustom,
                default => (int) $this->maxStoragePreset,
            },
            // Read by the scheduler from HERE, on the landlord connection —
            // never from the copy mirrored into the tenant's settings table.
            // See ResolveBackupPolicyUseCase.
            'backup_frequency_hours' => $this->backupFrequencyHours === '' ? null : (int) $this->backupFrequencyHours,
            'backup_retention_days' => $this->backupRetentionDays,
            'backup_max_total_mb' => $this->backupMaxTotalMb === '' ? null : (int) $this->backupMaxTotalMb,
        ];

        $iconPaths = $this->iconUpload
            ? $iconResizingService->generateSizes($this->iconUpload, 'subscription-plan-icons')
            : null;

        if ($this->planId) {
            $updateSubscriptionPlan->execute(
                actorId: $actorId,
                planId: $this->planId,
                name: $this->name,
                priceCents: $this->priceCents,
                features: $features,
                limits: $limits,
                isActive: $this->isActive,
                isPublic: $this->isPublic,
                tertiaryColor: $this->tertiaryColor,
                iconPaths: $iconPaths,
                broadcastingProviderId: $this->broadcastingProviderId ?: null,
                storageProviderId: $this->storageProviderId ?: null,
                aiProviderId: $this->aiProviderId ?: null,
                backupProviderId: $this->backupProviderId ?: null,
                clearBroadcastingProvider: $this->broadcastingProviderId === '',
                clearStorageProvider: $this->storageProviderId === '',
                clearAiProvider: $this->aiProviderId === '',
                clearBackupProvider: $this->backupProviderId === '',
            );
        } else {
            $createSubscriptionPlan->execute(
                actorId: $actorId,
                name: $this->name,
                slug: $this->slug,
                priceCents: $this->priceCents,
                features: $features,
                limits: $limits,
                isActive: $this->isActive,
                isPublic: $this->isPublic,
                tertiaryColor: $this->tertiaryColor,
                iconPaths: $iconPaths,
                broadcastingProviderId: $this->broadcastingProviderId ?: null,
                storageProviderId: $this->storageProviderId ?: null,
                aiProviderId: $this->aiProviderId ?: null,
                backupProviderId: $this->backupProviderId ?: null,
            );
        }

        $this->redirect('/god/subscription-plans', navigate: false);
    }

    public function render()
    {
        $providerRepository = app(InfrastructureProviderRepositoryInterface::class);

        return view('livewire.subscription-plans.form', [
            'broadcastingProviders' => $providerRepository->findByType('broadcasting'),
            'storageProviders' => $providerRepository->findByType('storage'),
            'aiProviders' => $providerRepository->findByType('ai'),
            'backupProviders' => $providerRepository->findByType('backup'),
        ])->layout('layouts.god');
    }
}
