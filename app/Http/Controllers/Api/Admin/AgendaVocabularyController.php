<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\Services\AdminFactory;
use App\Application\UseCases\Agenda\SaveAgendaVocabularyUseCase;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Http\Controllers\Controller;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The words a tenant's agenda uses.
 *
 * Types and statuses have been called "the tenant's vocabulary" in every
 * design document and were writable only by a seeder. This is that gap closed.
 *
 * Reading needs `appointment-read` — the agenda screen already draws these and
 * every admin who sees it needs them. Writing needs `appointment-manage`,
 * which is a different act from booking: renaming the statuses everyone books
 * into is configuration, and a dispatcher should not hold it.
 */
class AgendaVocabularyController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private SaveAgendaVocabularyUseCase $save,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'appointment-read');

        return response()->json(['success' => true, 'data' => [
            'types' => AppointmentType::orderBy('position')->get()
                ->map(fn (AppointmentType $t) => $this->presentType($t)),
            'statuses' => AppointmentStatus::orderBy('position')->get()
                ->map(fn (AppointmentStatus $s) => $this->presentStatus($s)),
        ]]);
    }

    public function storeType(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        $type = $this->save->saveType($this->validatedType($request));

        return response()->json(['success' => true, 'data' => $this->presentType($type)], 201);
    }

    public function updateType(Request $request, string $id): JsonResponse
    {
        $this->authorizeWrite($request);

        $type = $this->save->saveType($this->validatedType($request), AppointmentType::findOrFail($id));

        return response()->json(['success' => true, 'data' => $this->presentType($type)]);
    }

    public function retireType(Request $request, string $id): JsonResponse
    {
        $this->authorizeWrite($request);

        $inUse = $this->save->retire(AppointmentType::findOrFail($id), 'appointment_type_id');

        return response()->json(['success' => true, 'data' => ['appointments_keeping_it' => $inUse]]);
    }

    public function storeStatus(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        $status = $this->save->saveStatus($this->validatedStatus($request));

        return response()->json(['success' => true, 'data' => $this->presentStatus($status)], 201);
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $this->authorizeWrite($request);

        $status = $this->save->saveStatus($this->validatedStatus($request), AppointmentStatus::findOrFail($id));

        return response()->json(['success' => true, 'data' => $this->presentStatus($status)]);
    }

    public function retireStatus(Request $request, string $id): JsonResponse
    {
        $this->authorizeWrite($request);

        $inUse = $this->save->retire(AppointmentStatus::findOrFail($id), 'appointment_status_id');

        return response()->json(['success' => true, 'data' => ['appointments_keeping_it' => $inUse]]);
    }

    private function authorizeWrite(Request $request): void
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'appointment-manage');
    }

    /**
     * `slug` is deliberately not accepted from anywhere.
     *
     * @return array<string, mixed>
     */
    private function validatedType(Request $request): array
    {
        return $request->validate([
            'label' => ['required', 'string', 'max:255'],
            // The same rule the plan form uses, so the two screens agree on
            // what a colour is.
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:64'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
            'blocks_time' => ['sometimes', 'boolean'],
            // A whole working day is 1440 minutes; beyond that it is an
            // all-day appointment, which the table already models separately.
            'default_duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
        ]);
    }

    /** @return array<string, mixed> */
    private function validatedStatus(Request $request): array
    {
        return $request->validate([
            'label' => ['required', 'string', 'max:255'],
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
            'counts_as_confirmed' => ['sometimes', 'boolean'],
            'is_final' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    private function presentType(AppointmentType $type): array
    {
        return [
            'id' => $type->id,
            // Sent read-only so a screen can show it — it is what a seeder or
            // an import addresses — but never accepted back.
            'slug' => $type->slug,
            'label' => $type->label,
            'color' => $type->color,
            'icon' => $type->icon,
            'blocks_time' => (bool) $type->blocks_time,
            'default_duration_minutes' => $type->default_duration_minutes,
            'position' => $type->position,
            'is_active' => (bool) $type->is_active,
        ];
    }

    /** @return array<string, mixed> */
    private function presentStatus(AppointmentStatus $status): array
    {
        return [
            'id' => $status->id,
            'slug' => $status->slug,
            'label' => $status->label,
            'color' => $status->color,
            'counts_as_confirmed' => (bool) $status->counts_as_confirmed,
            'is_final' => (bool) $status->is_final,
            'position' => $status->position,
            'is_active' => (bool) $status->is_active,
        ];
    }
}
