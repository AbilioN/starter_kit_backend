<?php

namespace App\Http\Controllers\Api\Admin\Plans;

use App\Application\Plans\PlanCatalogue;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Domain\Plans\InvalidPlanDocumentException;
use App\Domain\Plans\PlanDocumentNormalizer;
use App\Domain\Plans\PlanGenerators;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "Fill this area" (root docs/28 §7.2): parameters in, elements out, already
 * validated. Nothing is saved — the editor inserts the result and the person
 * saves, so a generator can never change a plan behind anyone's back.
 */
class GeneratorController extends Controller
{
    private const MAX = PlanDocumentNormalizer::MAX_SIDE;

    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private PlanGenerators $generators,
        private PlanCatalogue $catalogue,
        private PlanDocumentNormalizer $normalizer,
    ) {}

    public function generate(Request $request, string $generator): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'resource-manage');

        $common = [
            'area' => ['required', 'array'],
            'area.x' => ['required', 'numeric', 'min:0', 'max:'.self::MAX],
            'area.y' => ['required', 'numeric', 'min:0', 'max:'.self::MAX],
            'area.w' => ['required', 'numeric', 'min:10', 'max:'.self::MAX],
            'area.h' => ['required', 'numeric', 'min:10', 'max:'.self::MAX],
            'section' => ['sometimes', 'nullable', 'string', 'max:40'],
            'chair' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9_]{1,40}$/'],
        ];

        $params = match ($generator) {
            'rows' => $request->validate($common + [
                'type' => ['sometimes', 'string', 'max:40'],
                'seat_spacing' => ['sometimes', 'numeric', 'min:30', 'max:200'],
                'row_spacing' => ['sometimes', 'numeric', 'min:50', 'max:400'],
                'aisle_width' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
                'blocks' => ['sometimes', 'integer', 'min:1', 'max:4'],
                'first_row' => ['sometimes', 'string', 'regex:/^[A-Za-z]{1,2}$/'],
            ]),
            'banquet' => $request->validate($common + [
                'type' => ['required', 'string', 'max:40'],
                'gap' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
                'start_number' => ['sometimes', 'integer', 'min:1', 'max:9999'],
            ]),
            default => abort(404),
        };

        $type = $this->catalogue->typeData($params['type'] ?? 'seat_row');

        $expected = $generator === 'rows' ? ['row'] : ['table'];

        if ($type === null || ! in_array($type['category'], $expected, true) || empty($type['seat_rule'])) {
            throw ValidationException::withMessages(['type' => __('plans.generator.wrong_type')]);
        }

        $elements = $generator === 'rows'
            ? $this->generators->rows($type, $params)
            : $this->generators->banquet($type, $params);

        if (count($elements) > PlanDocumentNormalizer::MAX_ELEMENTS) {
            throw new InvalidPlanDocumentException(['area' => __('plans.document.too_many_elements', ['max' => PlanDocumentNormalizer::MAX_ELEMENTS])]);
        }

        // The same check every saved element passes, minus "inside the room",
        // which is the save's to make against the real bounds.
        $icons = empty($type['icon']) ? [] : [$type['key'] => $type['icon']];
        $out = [];

        foreach ($elements as $i => $element) {
            $out[] = $this->normalizer->element($element, "elements.{$i}", [$type['layer']], null, $icons);
        }

        $errors = $this->normalizer->takeErrors();

        if ($errors !== []) {
            throw new InvalidPlanDocumentException($errors);
        }

        return response()->json(['success' => true, 'data' => [
            'elements' => $out,
            'icons' => $icons === [] ? (object) [] : $icons,
        ]]);
    }
}
