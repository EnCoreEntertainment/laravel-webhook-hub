<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name', 'Laravel Webhook Hub') }}</title>
    <style>
        body { font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; margin: 0; background: #0f172a; color: #e2e8f0; }
        main { max-width: 720px; margin: 0 auto; padding: 64px 24px; }
        h1 { font-size: 2rem; margin-bottom: .5rem; }
        p { color: #94a3b8; line-height: 1.6; }
        ul { list-style: none; padding: 0; display: grid; gap: 12px; margin-top: 32px; }
        li { background: #1e293b; border: 1px solid #334155; border-radius: 10px; padding: 14px 16px; }
        code { color: #7dd3fc; }
        a { color: #38bdf8; text-decoration: none; }
        a:hover { text-decoration: underline; }
        small { display: block; color: #64748b; margin-top: 4px; }
    </style>
</head>
<body>
<main>
    <h1>{{ config('app.name', 'Laravel Webhook Hub') }}</h1>
    <p>
        Multi-tenant webhook integration hub: signed inbound webhooks, idempotent processing through
        Redis queues, signed outbound deliveries with SSRF protection and a circuit breaker.
    </p>
    <ul>
        <li><a href="/admin">Admin panel (Filament)</a><small>Events, deliveries, DLQ, endpoints and audit log</small></li>
        <li><code>POST /webhooks/{source}</code><small>Signed inbound webhooks</small></li>
        <li><code>/api/*</code><small>Sanctum-authenticated tenant API</small></li>
        <li><a href="/up">/up</a> · <a href="/metrics">/metrics</a><small>Health check and Prometheus metrics</small></li>
    </ul>
</main>
</body>
</html>
