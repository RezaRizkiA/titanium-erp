<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Daily Demo Reset — Titanium ERP</title>
    <style>
        *, *::before, *::after {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background-color: #f8fafc;
            color: #0f172a;
            line-height: 1.5;
        }

        .card {
            width: 100%;
            max-width: 28rem;
            background-color: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 0.75rem;
            padding: 2rem;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.06), 0 4px 12px rgba(15, 23, 42, 0.04);
            text-align: center;
        }

        .badge {
            display: inline-block;
            padding: 0.25rem 0.75rem;
            margin-bottom: 1rem;
            border-radius: 9999px;
            background-color: #fef3c7;
            color: #92400e;
            font-size: 0.75rem;
            font-weight: 600;
            letter-spacing: 0.025em;
            text-transform: uppercase;
        }

        h1 {
            margin: 0 0 0.75rem;
            font-size: 1.375rem;
            font-weight: 600;
            color: #0f172a;
        }

        p {
            margin: 0 0 1.5rem;
            font-size: 0.9375rem;
            color: #475569;
        }

        .refresh-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.625rem 1.25rem;
            border-radius: 0.5rem;
            background-color: #0f172a;
            color: #ffffff;
            font-size: 0.875rem;
            font-weight: 500;
            text-decoration: none;
            transition: background-color 150ms ease;
        }

        .refresh-btn:hover {
            background-color: #1e293b;
        }

        .meta {
            margin-top: 1.25rem;
            margin-bottom: 0;
            font-size: 0.75rem;
            color: #94a3b8;
        }
    </style>
</head>
<body>
    <main class="card" role="status" aria-live="polite">
        <span class="badge">Maintenance</span>
        <h1>Daily demo reset is in progress</h1>
        <p>
            The public demo environment is refreshing to its clean baseline state.
            This typically takes about 15 seconds. Please wait a moment and refresh this page.
        </p>
        <a href="" class="refresh-btn">Refresh Page</a>
        <p class="meta">HTTP 503 &middot; Retry-After: 15s</p>
    </main>
</body>
</html>
