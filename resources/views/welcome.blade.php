<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Microweber Virtualmin Dashboard</title>

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700" rel="stylesheet" />
    <link rel="icon" type="image/x-icon" href="/favicon.ico">

    <style>
        :root {
            --bg:        #0f172a;
            --bg-card:   #1e293b;
            --border:    #334155;
            --text:      #e2e8f0;
            --text-mute: #94a3b8;
            --accent:    #f59e0b;
            --accent-h:  #fbbf24;
        }
        @media (prefers-color-scheme: light) {
            :root {
                --bg:        #f8fafc;
                --bg-card:   #ffffff;
                --border:    #e2e8f0;
                --text:      #0f172a;
                --text-mute: #475569;
                --accent:    #f59e0b;
                --accent-h:  #d97706;
            }
        }
        *, *::before, *::after { box-sizing: border-box; }
        html, body {
            margin: 0; padding: 0;
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
            min-height: 100vh;
        }
        .container {
            max-width: 960px;
            margin: 0 auto;
            padding: 4rem 1.5rem;
        }
        header { text-align: center; margin-bottom: 3rem; }
        .logo {
            display: inline-flex; align-items: center; gap: 0.75rem;
            padding: 0.5rem 1rem; border: 1px solid var(--border);
            border-radius: 999px; background: var(--bg-card);
            font-weight: 500; font-size: 0.875rem; color: var(--text-mute);
            margin-bottom: 2rem;
        }
        .logo svg { width: 1.25rem; height: 1.25rem; color: var(--accent); }
        h1 {
            font-size: clamp(2rem, 5vw, 3rem);
            font-weight: 700; line-height: 1.15;
            margin: 0 0 1rem 0;
            letter-spacing: -0.025em;
        }
        h1 .accent { color: var(--accent); }
        .tagline {
            font-size: 1.125rem; color: var(--text-mute);
            max-width: 36rem; margin: 0 auto;
        }
        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 1rem;
            margin-bottom: 3rem;
        }
        .card {
            display: block;
            padding: 1.5rem;
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 0.75rem;
            color: var(--text);
            text-decoration: none;
            transition: border-color 0.15s, transform 0.15s;
        }
        .card:hover { border-color: var(--accent); transform: translateY(-2px); }
        .card .card-icon {
            display: inline-flex; align-items: center; justify-content: center;
            width: 2.5rem; height: 2.5rem; border-radius: 0.5rem;
            background: rgba(245, 158, 11, 0.1); color: var(--accent);
            margin-bottom: 1rem;
        }
        .card .card-icon svg { width: 1.5rem; height: 1.5rem; }
        .card h2 { font-size: 1rem; font-weight: 600; margin: 0 0 0.5rem 0; }
        .card p { font-size: 0.875rem; color: var(--text-mute); margin: 0; }
        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 1rem;
            margin-bottom: 2rem;
            padding: 1.5rem;
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 0.75rem;
        }
        .stat .label {
            font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em;
            color: var(--text-mute); margin-bottom: 0.25rem; font-weight: 500;
        }
        .stat .value {
            font-size: 1.5rem; font-weight: 600; color: var(--text);
            font-variant-numeric: tabular-nums;
        }
        .stat .value.muted { color: var(--text-mute); font-weight: 400; font-size: 1rem; }
        .stat .sub {
            font-size: 0.75rem; color: var(--text-mute); margin-top: 0.125rem;
            font-family: ui-monospace, 'SF Mono', Menlo, monospace;
            word-break: break-all;
        }
        .footer {
            text-align: center;
            padding-top: 2rem;
            border-top: 1px solid var(--border);
            color: var(--text-mute);
            font-size: 0.875rem;
        }
        .footer code {
            font-family: ui-monospace, 'SF Mono', Menlo, monospace;
            font-size: 0.8125rem;
            background: var(--bg-card);
            padding: 0.125rem 0.375rem;
            border-radius: 0.25rem;
            border: 1px solid var(--border);
        }
        .footer a { color: var(--accent); text-decoration: none; }
        .footer a:hover { color: var(--accent-h); text-decoration: underline; }
    </style>
</head>
<body>
    <div class="container">
        <header>
            <div class="logo">
                <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <span>Virtualmin plugin · live</span>
            </div>

            <h1>Microweber <span class="accent">Virtualmin</span> Dashboard</h1>
            <p class="tagline">
                Manage Microweber installs across every Virtualmin domain on this host.
                Provision, update, brand, monitor — from one place.
            </p>
        </header>

        <div class="stats" aria-label="Live cluster status">
            <div class="stat">
                <div class="label">Active installs</div>
                @if ($installCount === null)
                    <div class="value muted">—</div>
                @else
                    <div class="value">{{ $installCount }}</div>
                @endif
            </div>
            <div class="stat">
                <div class="label">Shared MW core</div>
                @if (!empty($sharedVersion))
                    <div class="value">{{ $sharedVersion }}</div>
                @else
                    <div class="value muted">— not present</div>
                @endif
                @if (!empty($sharedPath))
                    <div class="sub">{{ $sharedPath }}</div>
                @endif
            </div>
            <div class="stat">
                <div class="label">Dashboard URL</div>
                <div class="value muted">{{ $dashboardUrl ?: request()->getSchemeAndHttpHost() }}</div>
            </div>
        </div>

        <div class="grid">
            <a class="card" href="/admin/login">
                <div class="card-icon">
                    <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                    </svg>
                </div>
                <h2>Admin dashboard</h2>
                <p>Filament admin: domains, installations, whitelabel, settings, queue jobs.</p>
            </a>

            <a class="card" href="/api/health">
                <div class="card-icon">
                    <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z"/>
                    </svg>
                </div>
                <h2>Health probe</h2>
                <p>Public JSON endpoint for monitors and load balancers — no auth required.</p>
            </a>

            <a class="card" href="https://github.com/microweber/virtualmin-plugin">
                <div class="card-icon">
                    <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/>
                    </svg>
                </div>
                <h2>Source on GitHub</h2>
                <p>Plugin code, install recipe, REST API reference, release notes.</p>
            </a>
        </div>

        <div class="footer">
            REST under <code>/api</code> · Webhook at <code>/api/virtualmin/webhook</code> · CLI: <code>php artisan microweber:*</code>
            <br>
            <span>Built for <a href="https://www.virtualmin.com/">Virtualmin</a> + <a href="https://microweber.com/">Microweber</a>.</span>
        </div>
    </div>
</body>
</html>
