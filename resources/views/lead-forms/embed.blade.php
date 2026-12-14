/* Lead form embed (root docs/35 §3). Paste where the form should appear. */
(function () {
    var script = document.currentScript;
    if (!script || !script.parentNode) return;

    var src = new URL(@json($page));
    var params = new URLSearchParams(window.location.search);
    @json($utm).forEach(function (key) {
        var value = params.get(key);
        if (value) src.searchParams.set(key, value);
    });
    src.searchParams.set('page', window.location.href.split('#')[0].slice(0, 500));
    src.searchParams.set('embed', '1');

    var frame = document.createElement('iframe');
    frame.src = src.toString();
    frame.title = @json($title);
    frame.style.width = '100%';
    frame.style.border = '0';
    frame.style.display = 'block';
    frame.style.minHeight = '420px';
    script.parentNode.insertBefore(frame, script.nextSibling);

    window.addEventListener('message', function (event) {
        if (event.source !== frame.contentWindow || event.origin !== src.origin) return;
        var data = event.data || {};
        if (data.type === 'lead-form:height' && typeof data.height === 'number') {
            frame.style.height = Math.ceil(data.height) + 'px';
        }
        if (data.type === 'lead-form:submitted' && typeof data.redirect === 'string' && /^https?:\/\//.test(data.redirect)) {
            window.location.href = data.redirect;
        }
    });
})();
