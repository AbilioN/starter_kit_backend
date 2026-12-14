<?php

namespace App\Http\Controllers\LeadForms;

use App\Application\Leads\LeadFormFields;
use App\Application\Leads\LeadFormTexts;
use App\Application\Services\TenantApiUrls;
use App\Application\Services\TenantLocales;
use App\Application\UseCases\Leads\ReceiveLeadUseCase;
use App\Domain\Leads\LeadFormUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\LeadForm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The page a tenant puts on its own website (root docs/35 §3).
 *
 * Public, on the tenant's address, outside the `web` and `api` groups: no
 * session, no cookie, no CSRF token. A cross-site iframe cannot keep a
 * session, so a token would fail every time; the honeypot and the per-address
 * rate limit stand in for it. Nothing is loaded from a third party, so
 * embedding the form adds nothing to the tenant's cookie banner.
 *
 * Every refusal of the form itself — unknown key, old key, switched off,
 * deleted — is the same 404 page.
 */
class LeadFormPageController extends Controller
{
    /** The hidden field a person never sees and a bot fills in. */
    public const HONEYPOT = 'website';

    public const UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    private const PER_TEN_MINUTES = 5;

    private const PER_DAY = 20;

    public function __construct(
        private LeadFormFields $fields,
        private LeadFormTexts $texts,
        private ReceiveLeadUseCase $receive,
        private TenantApiUrls $urls,
        private TenantLocales $locales,
    ) {}

    public function show(Request $request, string $key): Response
    {
        $form = $this->find($key);

        if ($form === null) {
            return $this->unavailable($request);
        }

        App::setLocale((string) $form->locale);

        // Where the visitor came from: the embed script passes the host
        // page's address and its UTM tags; a plain link has its own.
        $context = [
            'page_url' => $this->pageUrl((string) ($request->query('page') ?? $request->headers->get('referer', ''))),
            'utm' => $this->utm($request->query()),
        ];

        return $this->page($request, $form, new MessageBag, [], $context);
    }

    public function submit(Request $request, string $key): Response|JsonResponse|RedirectResponse
    {
        $form = $this->find($key);
        $json = $request->expectsJson() || $request->isJson();

        if ($form === null) {
            return $json ? response()->json(['message' => __('leads.page.unavailable_title')], 404) : $this->unavailable($request);
        }

        App::setLocale((string) $form->locale);

        $limitKeys = $this->limitKeys($request, $form);

        if (RateLimiter::tooManyAttempts($limitKeys[0], self::PER_TEN_MINUTES) || RateLimiter::tooManyAttempts($limitKeys[1], self::PER_DAY)) {
            return $json
                ? response()->json(['message' => __('leads.page.too_many')], 429)
                : $this->page($request, $form, new MessageBag(['form' => __('leads.page.too_many')]), $request->all(), $this->context($request), 429);
        }

        // A bot that fills the field nobody sees is thanked, and nothing is
        // stored: telling it apart would teach it which field to leave alone.
        if (trim((string) $request->input(self::HONEYPOT, '')) !== '') {
            $this->hit($limitKeys);

            return $this->succeeded($request, $form, $json);
        }

        try {
            $this->receive->execute($form, $request->except([self::HONEYPOT, 'page_url', ...self::UTM]), $this->context($request));
        } catch (ValidationException $e) {
            return $json
                ? response()->json(['message' => __('leads.page.errors'), 'errors' => $e->errors()], 422)
                : $this->page($request, $form, $e->validator->errors(), $request->all(), $this->context($request), 422);
        } catch (LeadFormUnavailableException) {
            return $json ? response()->json(['message' => __('leads.page.unavailable_title')], 503) : $this->unavailable($request, 503, known: true);
        }

        $this->hit($limitKeys);

        return $this->succeeded($request, $form, $json);
    }

    public function thanks(Request $request, string $key): Response
    {
        $form = $this->find($key);

        if ($form === null) {
            return $this->unavailable($request);
        }

        App::setLocale((string) $form->locale);

        return $this->render($request, 'lead-forms.thanks', [
            'form' => $form,
            'texts' => $this->texts->resolve($form),
            'redirect' => $form->redirect_url,
        ]);
    }

    /** The embed script: an iframe sized to its content, with the host page's address and UTM tags. */
    public function embed(Request $request, string $key): Response
    {
        $form = $this->find($key);

        if ($form === null) {
            return response('/* This form is not available. */', 404, ['Content-Type' => 'application/javascript; charset=utf-8']);
        }

        App::setLocale((string) $form->locale);

        return response(view('lead-forms.embed', [
            'page' => $this->urls->to('/forms/'.$form->public_key),
            'title' => __('leads.page.frame_title'),
            'utm' => self::UTM,
        ])->render(), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function find(string $key): ?LeadForm
    {
        if (preg_match('/^[A-Za-z0-9]{10,32}$/', $key) !== 1) {
            return null;
        }

        return LeadForm::query()->where('public_key', $key)->where('is_active', true)->first();
    }

    /**
     * JSON answers 201. A page inside an iframe goes to the thank-you page,
     * which hands any redirect to the embed script; a page opened on its own
     * goes straight to the tenant's thank-you page when there is one.
     */
    private function succeeded(Request $request, LeadForm $form, bool $json): JsonResponse|RedirectResponse
    {
        if ($json) {
            return response()->json(['received' => true], 201);
        }

        $framed = $request->headers->get('Sec-Fetch-Dest') === 'iframe' || $request->input('embed') === '1';

        if ($form->redirect_url !== null && ! $framed) {
            return redirect()->away($form->redirect_url, 303);
        }

        return redirect()->away($this->urls->to('/forms/'.$form->public_key.'/thanks'), 303);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array{page_url?: ?string, utm?: array<string, string>}  $context
     */
    private function page(Request $request, LeadForm $form, MessageBag $errors, array $old, array $context, int $status = 200): Response
    {
        return $this->render($request, 'lead-forms.page', [
            'form' => $form,
            'fields' => $this->fields->resolve($form),
            'texts' => $this->texts->resolve($form),
            'errors' => $errors,
            'old' => $old,
            'context' => $context,
            'action' => $this->urls->to('/forms/'.$form->public_key),
            'honeypot' => self::HONEYPOT,
        ], $status);
    }

    /** In the form's language when it is known, else the tenant's. */
    private function unavailable(Request $request, int $status = 404, bool $known = false): Response
    {
        if (! $known) {
            App::setLocale($this->locales->default());
        }

        return $this->render($request, 'lead-forms.unavailable', [], $status);
    }

    /** @param array<string, mixed> $data */
    private function render(Request $request, string $view, array $data, int $status = 200): Response
    {
        $nonce = Str::random(24);
        $tenant = app('currentTenant');
        $colour = (string) ($tenant->theme_primary_color ?? '');
        $colour = preg_match('/^#(?:[0-9a-fA-F]{3}){1,2}$/', $colour) === 1 ? $colour : '#1f5fbf';

        $html = view($view, [
            ...$data,
            'nonce' => $nonce,
            'tenantName' => (string) $tenant->name,
            'logo' => $tenant->logo_path ? asset('storage/'.$tenant->logo_path) : null,
            'colour' => $colour,
            'onColour' => $this->readableOn($colour),
            'framed' => $request->headers->get('Sec-Fetch-Dest') === 'iframe' || $request->query('embed') === '1' || $request->input('embed') === '1',
            'embed' => $request->query('embed') === '1' || $request->input('embed') === '1',
        ])->render();

        return response($html, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => implode('; ', [
                "default-src 'none'",
                "style-src 'unsafe-inline'",
                'img-src https: http: data:',
                "script-src 'nonce-{$nonce}'",
                // The tenant's own thank-you page may be on any site.
                "form-action 'self' https: http:",
                'frame-ancestors *',
                "base-uri 'none'",
            ]),
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** White or near-black, whichever reads better on the tenant's colour. */
    private function readableOn(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        $channel = function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        $l = 0.2126 * $channel(substr($hex, 0, 2)) + 0.7152 * $channel(substr($hex, 2, 2)) + 0.0722 * $channel(substr($hex, 4, 2));

        return (1.05 / ($l + 0.05)) >= (($l + 0.05) / 0.05) ? '#ffffff' : '#111111';
    }

    /** @return array{page_url: ?string, utm: array<string, string>} */
    private function context(Request $request): array
    {
        return [
            'page_url' => $this->pageUrl((string) $request->input('page_url', '')),
            'utm' => $this->utm($request->all()),
        ];
    }

    private function pageUrl(string $value): ?string
    {
        $value = trim($value);

        if ($value === '' || mb_strlen($value) > 500 || ! in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    private function utm(array $input): array
    {
        $out = [];

        foreach (self::UTM as $key) {
            $value = $input[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                $out[substr($key, 4)] = mb_substr(trim($value), 0, 100);
            }
        }

        return $out;
    }

    /** @return array{0: string, 1: string} per ten minutes, per day */
    private function limitKeys(Request $request, LeadForm $form): array
    {
        $base = 'lead-form|'.app('currentTenant')->subdomain.'|'.$form->id.'|'.$request->ip();

        return [$base.'|10m', $base.'|day'];
    }

    /** @param array{0: string, 1: string} $keys */
    private function hit(array $keys): void
    {
        RateLimiter::hit($keys[0], 600);
        RateLimiter::hit($keys[1], 86400);
    }
}
