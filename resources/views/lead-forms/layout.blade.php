{{-- A lead form page (root docs/35 §3): self-contained, no cookies, nothing from a third party. --}}
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · {{ $tenantName }}</title>
    <style>
        :root { --brand: {{ $colour }}; --on-brand: {{ $onColour }}; --ink: #1f2328; --muted: #59636e; --line: #c9d1d9; --error: #b3261e; }
        * { box-sizing: border-box; }
        html, body { margin: 0; }
        body { font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; color: var(--ink); background: {{ $framed ? 'transparent' : '#f6f7f9' }}; }
        main { max-width: 560px; margin: 0 auto; padding: {{ $framed ? '4px 2px 8px' : '32px 16px 48px' }}; }
        .card { background: #fff; border-radius: 12px; padding: {{ $framed ? '0' : '28px 24px' }}; {{ $framed ? '' : 'box-shadow: 0 1px 3px rgba(0,0,0,.08), 0 1px 2px rgba(0,0,0,.04);' }} }
        .logo { display: block; max-height: 56px; max-width: 200px; margin: 0 0 20px; }
        h1 { font-size: 1.5rem; line-height: 1.25; margin: 0 0 8px; }
        .intro { color: var(--muted); margin: 0 0 20px; }
        .field { margin: 0 0 16px; }
        label { display: block; font-weight: 600; margin: 0 0 6px; }
        .req { color: var(--error); margin-left: 2px; }
        .sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
        input[type=text], input[type=email], input[type=tel], input[type=number], input[type=date], select, textarea {
            width: 100%; min-height: 44px; padding: 10px 12px; font: inherit; color: inherit;
            border: 1px solid var(--line); border-radius: 8px; background: #fff;
        }
        textarea { min-height: 120px; resize: vertical; }
        input:focus, select:focus, textarea:focus, button:focus-visible, a:focus-visible { outline: 3px solid var(--brand); outline-offset: 1px; }
        .check { display: flex; gap: 10px; align-items: flex-start; font-weight: 400; }
        .check input { width: 20px; height: 20px; margin: 2px 0 0; flex: none; accent-color: var(--brand); }
        .help { color: var(--muted); font-size: .875rem; margin: 4px 0 0; }
        .has-error input, .has-error select, .has-error textarea { border-color: var(--error); }
        .error { color: var(--error); font-size: .875rem; margin: 4px 0 0; }
        .alert { border: 1px solid var(--error); color: var(--error); background: #fdf2f1; border-radius: 8px; padding: 10px 12px; margin: 0 0 16px; }
        .hp { position: absolute; left: -10000px; top: auto; width: 1px; height: 1px; overflow: hidden; }
        button { min-height: 44px; padding: 10px 22px; font: inherit; font-weight: 600; border: 0; border-radius: 8px; background: var(--brand); color: var(--on-brand); cursor: pointer; }
        a { color: var(--brand); }
        .done { font-size: 1.125rem; margin: 0; }
    </style>
</head>
<body>
<main>
    <div class="card">
        @if (! $framed && $logo)
            <img class="logo" src="{{ $logo }}" alt="{{ $tenantName }}">
        @endif
        @yield('content')
    </div>
</main>
<script nonce="{{ $nonce }}">
    (function () {
        // Inside an iframe: tell the embed script how tall the page is.
        if (window.parent === window) return;
        var send = function () {
            window.parent.postMessage({ type: 'lead-form:height', height: document.documentElement.scrollHeight }, '*');
        };
        window.addEventListener('load', send);
        if (window.ResizeObserver) new ResizeObserver(send).observe(document.body);
    })();
    @yield('script')
</script>
</body>
</html>
