<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Instant KVM Console</title>
    <style>
        * { box-sizing: border-box; }
        html, body { width: 100%; height: 100%; margin: 0; background: #0b1220; color: #f1f5f9; font: 16px/1.5 system-ui, sans-serif; }
        #instant-kvm { position: fixed; inset: 0; width: 100%; height: 100vh; height: 100dvh; overflow: auto; }
        #kvm-status { position: fixed; inset: 0; z-index: 1; display: grid; place-items: center; padding: 24px; background: #0b1220; overflow: auto; }
        #kvm-status[hidden], [hidden] { display: none !important; }
        .kvm-card { width: 100%; max-width: 480px; border: 1px solid #475569; border-radius: 12px; padding: 24px; background: #172033; }
        h1 { font-size: 24px; line-height: 1.25; margin: 0 0 16px; }
        p { margin: 0 0 20px; }
        button { min-height: 44px; max-width: 100%; padding: 10px 18px; border: 1px solid #60a5fa; border-radius: 6px; color: #fff; background: #1d4ed8; font: inherit; cursor: pointer; }
        button:focus-visible { outline: 3px solid #fbbf24; outline-offset: 3px; }
        button:disabled { opacity: .6; cursor: wait; }
    </style>
</head>
<body>
    <div id="instant-kvm" aria-label="Remote server console"></div>
    <section id="kvm-status" aria-live="polite">
        <div class="kvm-card">
            <h1>Instant KVM Console</h1>
            <p id="kvm-message">Starting your secure console…</p>
            <button id="kvm-retry" type="button" hidden>Try again</button>
            <button id="kvm-reopen" type="button" hidden>Request a fresh launch</button>
            <noscript>JavaScript is required to open the console. You can close this tab to return to your service.</noscript>
        </div>
    </section>
<script>
(() => {
    const launchUrl = @js($launchUrl);
    const origins = @js($origins);
    const csrf = @js(csrf_token());
    const status = document.getElementById('kvm-status');
    const message = document.getElementById('kvm-message');
    const retry = document.getElementById('kvm-retry');
    let busy = false;
    let mounted = false;
    async function launch() {
        if (busy || mounted) return;
        busy = true;
        retry.hidden = true;
        status.hidden = false;
        message.textContent = 'Starting your secure console…';
        try {
            const response = await fetch(launchUrl, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': csrf},
                signal: AbortSignal.timeout(65000),
            });
            if (!response.ok) throw new Error('Launch failed');
            const data = await response.json();
            const url = new URL(data.JavascriptUrl);
            if (typeof data.JavascriptUrl !== 'string' || /[\x00-\x20\x7f\\\\]/.test(data.JavascriptUrl)
                || url.protocol !== 'https:' || url.username || url.password || url.hash || !origins.includes(url.origin)) {
                throw new Error('Unexpected provider');
            }
            const script = document.createElement('script');
            script.src = data.JavascriptUrl;
            script.dataset.target = 'instant-kvm';
            script.referrerPolicy = 'no-referrer';
            script.onload = () => { status.hidden = true; };
            script.onerror = () => {
                status.hidden = false;
                message.textContent = 'Could not load the console. Request a fresh launch in a new page.';
                document.getElementById('kvm-reopen').hidden = false;
            };
            // No documented teardown API: never insert a second provider script on this page.
            mounted = true;
            message.textContent = 'Loading the provider console…';
            document.body.appendChild(script);
        } catch (_) {
            message.textContent = 'The console could not be started. Check your connection, then try again. If access expired, reopen from your service.';
            retry.hidden = mounted;
        } finally {
            busy = false;
        }
    }
    retry.addEventListener('click', launch);
    document.getElementById('kvm-reopen').addEventListener('click', () => location.reload());
    launch();
})();
</script>
</body>
</html>
