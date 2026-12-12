<?php

namespace App\Http\Controllers\Api\Admin\Plans;

use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Domain\Plans\PlanDocumentNormalizer;
use App\Http\Controllers\Controller;
use App\Models\PlanElementType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The floor-plan editor's palette (root docs/28 §5): data, never DDL.
 *
 * A system type can be edited and retired but its key, kind and layer are
 * fixed — plans already drawn name it, and the base catalogue's meaning must
 * not drift. A tenant's own type is retired too, never deleted, for the same
 * reason. A price makes a type a priced extra (§14).
 */
class ElementTypeController extends Controller
{
    private const HEX = 'regex:/^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/';

    public function __construct(private AuthorizeActionUseCase $authorize) {}

    public function index(Request $request): JsonResponse
    {
        // The palette of an event's plan: whoever may edit an event may add
        // furniture to it. Creating and changing types stays resource-manage.
        $this->authorize->executeAny(AdminFactory::createFromModel($request->user()), ['resource-read', 'event-manage', 'deal-update']);

        $data = $request->validate(['include_retired' => ['sometimes', 'boolean']]);

        $types = PlanElementType::query()
            ->when(! ($data['include_retired'] ?? false), fn ($q) => $q->where('is_active', true))
            ->orderBy('position')
            ->get();

        return response()->json(['success' => true, 'data' => $types->map(fn (PlanElementType $t) => self::present($t))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $data = $request->validate([
            'key' => ['required', 'string', 'regex:/^[a-z0-9_]{2,40}$/', Rule::unique('plan_element_types', 'key')],
            ...$this->rules(creating: true),
        ]);

        $type = PlanElementType::create([
            ...$this->clean($data),
            'is_system' => false,
            'position' => (int) PlanElementType::max('position') + 1,
        ]);

        return response()->json(['success' => true, 'data' => self::present($type)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $type = PlanElementType::findOrFail($id);

        $data = $request->validate([
            ...$this->rules(creating: false),
            'position' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'accepted'],
        ]);

        if ($type->is_system) {
            unset($data['kind'], $data['layer']);
        }

        $type->update($this->clean($data));

        return response()->json(['success' => true, 'data' => self::present($type->refresh())]);
    }

    public function retire(Request $request, string $id): JsonResponse
    {
        $this->can($request, 'resource-manage');

        $type = PlanElementType::findOrFail($id);
        $type->update(['is_active' => false]);

        return response()->json(['success' => true, 'data' => self::present($type)]);
    }

    /** @return array<string, mixed> */
    public static function present(PlanElementType $type): array
    {
        return [
            'id' => (string) $type->id,
            'key' => $type->key,
            'labels' => (object) ($type->labels ?? []),
            'label' => $type->label(),
            'category' => $type->category,
            'kind' => $type->kind,
            'layer' => $type->layer,
            'default_w' => $type->default_w,
            'default_h' => $type->default_h,
            'seat_rule' => $type->seat_rule,
            'style' => $type->style,
            'icon' => $type->icon,
            'defaults' => $type->defaults,
            'unit_price' => $type->unit_price === null ? null : (string) $type->unit_price,
            'is_system' => $type->is_system,
            'is_active' => $type->is_active,
            'position' => $type->position,
        ];
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'labels' => [$required, 'array', 'min:1'],
            'labels.*' => ['nullable', 'string', 'max:80'],
            'category' => [$required, Rule::in(PlanElementType::CATEGORIES)],
            'kind' => [$required, Rule::in(PlanDocumentNormalizer::KINDS)],
            'layer' => [$required, Rule::in(['structure', 'furniture', 'annotation'])],
            'default_w' => [$required, 'integer', 'min:1', 'max:'.PlanDocumentNormalizer::MAX_SIDE],
            'default_h' => [$required, 'integer', 'min:1', 'max:'.PlanDocumentNormalizer::MAX_SIDE],
            'seat_rule' => ['sometimes', 'nullable', 'array'],
            'seat_rule.type' => ['required_with:seat_rule', Rule::in(['around', 'sides', 'row', 'single'])],
            'seat_rule.count' => ['required_if:seat_rule.type,around', 'integer', 'min:1', 'max:'.PlanDocumentNormalizer::MAX_SEATS_PER_ELEMENT],
            'seat_rule.spacing' => ['required_if:seat_rule.type,sides,row', 'integer', 'min:20', 'max:500'],
            'seat_rule.ends' => ['sometimes', 'boolean'],
            'style' => ['sometimes', 'nullable', 'array'],
            'style.fill' => ['sometimes', 'nullable', 'string', self::HEX],
            'style.stroke' => ['sometimes', 'nullable', 'string', self::HEX],
            'style.stroke_width' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:4096', 'regex:/^[MmLlHhVvCcSsQqTtAaZz0-9eE.,\s+-]+$/'],
            'defaults' => ['sometimes', 'nullable', 'array'],
            'defaults.thickness' => ['sometimes', 'numeric', 'min:1', 'max:500'],
            'defaults.angle' => ['sometimes', 'numeric', 'min:1', 'max:360'],
            'defaults.leaves' => ['sometimes', 'integer', 'in:1,2'],
            'defaults.zone' => ['sometimes', 'array'],
            'defaults.zone.standing_per_m2' => ['required_with:defaults.zone', 'numeric', 'min:0', 'max:10'],
            'defaults.text' => ['sometimes', 'string', 'max:500'],
            'defaults.font_size' => ['sometimes', 'numeric', 'min:5', 'max:1000'],
            // A placed-whole polygon (the triangle): points relative to the centre.
            'defaults.points' => ['sometimes', 'array', 'min:3', 'max:50'],
            'defaults.points.*' => ['array', 'size:2'],
            'defaults.points.*.*' => ['numeric', 'min:-50000', 'max:50000'],
            'unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
        ];
    }

    /**
     * Only the fields the rules know, each in its stored shape: a seat rule
     * or a defaults object carries no key the editor would not understand.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        if (isset($data['labels'])) {
            $data['labels'] = array_map('trim', array_filter(
                array_intersect_key($data['labels'], array_flip(config('app.available_locales', ['en', 'pt', 'es', 'fr']))),
                fn ($label) => is_string($label) && trim($label) !== '',
            ));

            // A type with no name in any language cannot be shown in a palette.
            if ($data['labels'] === []) {
                throw ValidationException::withMessages(['labels' => __('plans.label_required')]);
            }
        }

        if (isset($data['seat_rule'])) {
            $data['seat_rule'] = array_intersect_key($data['seat_rule'], array_flip(['type', 'count', 'spacing', 'ends']));
        }

        if (isset($data['style'])) {
            $data['style'] = array_intersect_key($data['style'], array_flip(['fill', 'stroke', 'stroke_width']));
        }

        if (isset($data['defaults'])) {
            $data['defaults'] = array_intersect_key($data['defaults'], array_flip(['thickness', 'angle', 'leaves', 'zone', 'text', 'font_size', 'points'])) ?: null;

            if (isset($data['defaults']['points'])) {
                $data['defaults']['points'] = array_map(fn ($p) => [(float) $p[0], (float) $p[1]], array_values($data['defaults']['points']));
            }
        }

        return $data;
    }

    private function can(Request $request, string $permission): void
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), $permission);
    }
}
