<?php

namespace App\Http\Controllers\Api\Admin\Leads;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Leads\LeadFormFields;
use App\Application\Leads\LeadFormPresenter;
use App\Application\Leads\LeadFormTexts;
use App\Application\Services\AdminFactory;
use App\Application\Services\TenantLocales;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Leads\SaveLeadFormUseCase;
use App\Http\Controllers\Controller;
use App\Models\LeadForm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Settings > Lead forms (root docs/35 §4), behind `lead-form-manage`.
 */
class LeadFormController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private SaveLeadFormUseCase $save,
        private LeadFormPresenter $presenter,
        private LeadFormFields $fields,
        private LeadFormTexts $texts,
        private FieldViewerFactory $viewers,
        private TenantLocales $locales,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        $forms = LeadForm::query()
            ->withCount('submissions')
            ->withMax('submissions', 'created_at')
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $forms->map(fn (LeadForm $form) => $this->presenter->present($form))->values()->all(),
        ]);
    }

    /** What a form may ask, the languages it may be in, and the default texts in each. */
    public function options(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        $locales = $this->locales->enabled();

        return response()->json([
            'success' => true,
            'data' => [
                'fields' => $this->fields->options($this->viewers->forAdmin($request->user())),
                'locales' => $locales,
                'default_locale' => $this->locales->default(),
                'default_texts' => collect($locales)->mapWithKeys(fn (string $l) => [$l => $this->texts->defaults($l)])->all(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        $form = $this->save->execute(null, $request->validate($this->rules(partial: false)), $request->user(), $this->viewers->forAdmin($request->user()));

        return response()->json(['success' => true, 'data' => $this->presenter->present($form)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->authorizeManage($request);

        return response()->json(['success' => true, 'data' => $this->presenter->present(LeadForm::query()->findOrFail($id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->authorizeManage($request);

        $form = LeadForm::query()->findOrFail($id);
        $form = $this->save->execute($form, $request->validate($this->rules(partial: true)), $request->user(), $this->viewers->forAdmin($request->user()));

        return response()->json(['success' => true, 'data' => $this->presenter->present($form)]);
    }

    /** A new public address; the old one stops answering at once. */
    public function regenerateKey(Request $request, string $id): JsonResponse
    {
        $this->authorizeManage($request);

        $form = LeadForm::query()->findOrFail($id);
        $form->public_key = LeadForm::newPublicKey();
        $form->save();

        return response()->json(['success' => true, 'data' => $this->presenter->present($form)]);
    }

    /** Soft: the leads it brought keep saying where they came from. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->authorizeManage($request);

        LeadForm::query()->findOrFail($id)->delete();

        return response()->json(['success' => true]);
    }

    private function authorizeManage(Request $request): void
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'lead-form-manage');
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(bool $partial): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:120'],
            'locale' => [$required, 'string', Rule::in($this->locales->enabled())],
            'is_active' => ['sometimes', 'boolean'],
            'pipeline_id' => ['sometimes', 'nullable', 'string', Rule::exists('pipelines', 'id')],
            'assigned_admin_id' => ['sometimes', 'nullable', 'string', Rule::exists('admins', 'id')],
            'notify_by_email' => ['sometimes', 'boolean'],
            'fields' => [$required, 'array', 'min:1', 'max:'.LeadFormFields::MAX_FIELDS],
            'fields.*' => ['array'],
            'fields.*.key' => ['required', 'string', 'max:64'],
            'fields.*.required' => ['sometimes', 'boolean'],
            'fields.*.label' => ['sometimes', 'nullable', 'string', 'max:200'],
            'texts' => ['sometimes', 'array'],
            'texts.title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'texts.intro' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'texts.submit_label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'texts.success_message' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'texts.consent_label' => ['sometimes', 'nullable', 'string', 'max:500'],
            'texts.privacy_url' => ['sometimes', 'nullable', 'string', 'max:500', 'url:http,https'],
            'redirect_url' => ['sometimes', 'nullable', 'string', 'max:500', 'url:http,https'],
        ];
    }
}
