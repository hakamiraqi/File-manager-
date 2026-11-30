<!DOCTYPE html>
@php($locale = app()->getLocale())
<html lang="{{ $locale }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('Install Masmari') }}</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <style>
        :root { color-scheme: light dark; --bg: #f5f1ea; --card: #fff; --text: #1f2937; --muted: #6b7280; --border: #d6d3d1; --accent: #b5532e; --ok: #15803d; --red: #dc2626; --soft: #faf7f2; }
        @media (prefers-color-scheme: dark) { :root { --bg: #0f172a; --card: #1e293b; --text: #e5e7eb; --muted: #94a3b8; --border: #334155; --accent: #e07a50; --ok: #4ade80; --red: #f87171; --soft: #172033; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px 16px; background: var(--bg); color: var(--text); font-family: system-ui, "Segoe UI", Tahoma, sans-serif; }
        .card { width: 100%; max-width: 520px; background: var(--card); border: 1px solid var(--border); border-radius: 18px; padding: 28px 24px; }
        .top { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 18px; }
        .brand { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 1.1rem; }
        .brand img { width: 40px; height: 40px; border-radius: 10px; }
        .lang a { color: var(--muted); font-size: .85rem; text-decoration: none; margin-inline-start: 8px; }
        .lang a.on { color: var(--accent); font-weight: 600; }
        .steps { display: flex; gap: 6px; margin-bottom: 20px; }
        .steps span { flex: 1; height: 4px; border-radius: 4px; background: var(--border); }
        .steps span.on { background: var(--accent); }
        h1 { font-size: 1.25rem; margin: 0 0 6px; }
        p { color: var(--muted); font-size: .92rem; line-height: 1.7; margin: 0 0 18px; }
        ul.req { list-style: none; padding: 0; margin: 0 0 18px; border: 1px solid var(--border); border-radius: 12px; overflow: hidden; }
        ul.req li { display: flex; justify-content: space-between; padding: 8px 12px; font-size: .88rem; border-top: 1px solid var(--border); background: var(--soft); }
        ul.req li:first-child { border-top: 0; }
        .ok { color: var(--ok); } .bad { color: var(--red); font-weight: 600; }
        label { display: block; font-size: .85rem; margin: 12px 0 6px; }
        input, select { width: 100%; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border); background: transparent; color: var(--text); font-size: 1rem; }
        input.ltr { direction: ltr; }
        .row { display: grid; grid-template-columns: 1fr 120px; gap: 10px; }
        .btn { display: block; margin-top: 20px; width: 100%; padding: 12px; border: 0; border-radius: 10px; background: var(--accent); color: #fff; font-size: 1rem; cursor: pointer; text-align: center; text-decoration: none; }
        .btn[disabled] { opacity: .5; cursor: not-allowed; }
        .error { color: var(--red); font-size: .85rem; margin-top: 10px; word-break: break-word; }
        .hint { font-size: .8rem; color: var(--muted); margin-top: 4px; }
        code { direction: ltr; unicode-bidi: embed; }
    </style>
</head>
<body>
<div class="card">
    <div class="top">
        <div class="brand"><img src="/favicon.svg" alt=""> {{ __('Masmari') }}</div>
        @if ($step === 'welcome')
            <div class="lang"><a href="/install?lang=en" class="{{ $locale === 'en' ? 'on' : '' }}">English</a><a href="/install?lang=ar" class="{{ $locale === 'ar' ? 'on' : '' }}">العربية</a></div>
        @endif
    </div>
    @php($index = ['welcome' => 1, 'database' => 2, 'admin' => 3, 'done' => 4][$step])
    <div class="steps">@for ($i = 1; $i <= 4; $i++)<span class="{{ $i <= $index ? 'on' : '' }}"></span>@endfor</div>

    @if ($step === 'welcome')
        <h1>{{ __('Welcome') }}</h1>
        <p>{{ __('This installer checks your server, creates the database tables and your administrator account. It takes about a minute.') }}</p>
        <ul class="req">
            @foreach ($requirements as $row)
                <li><span>{{ $row['label'] }}</span><span class="{{ $row['ok'] ? 'ok' : 'bad' }}">{{ $row['ok'] ? '✓' : '✗' }} {{ $row['value'] }}</span></li>
            @endforeach
        </ul>
        @unless ($ready)
            <div class="error">{{ __('Fix the items marked ✗ on your server, then reload this page.') }}</div>
        @endunless
        <a class="btn" href="{{ $ready ? '/install/database' : '#' }}" @unless($ready) aria-disabled="true" style="opacity:.5;pointer-events:none" @endunless>{{ __('Next') }}</a>

    @elseif ($step === 'database')
        <h1>{{ __('Database') }}</h1>
        <p>{{ __('Create an empty MySQL or MariaDB database in your hosting panel, then enter its details.') }}</p>
        <form method="POST" action="/install/database">
            @csrf
            <div class="row">
                <div><label for="host">{{ __('Host') }}</label><input class="ltr" id="host" name="host" value="{{ old('host', $db['host']) }}" required></div>
                <div><label for="port">{{ __('Port') }}</label><input class="ltr" id="port" name="port" value="{{ old('port', $db['port']) }}" required inputmode="numeric"></div>
            </div>
            <label for="database">{{ __('Database name') }}</label><input class="ltr" id="database" name="database" value="{{ old('database', $db['database']) }}" required>
            <label for="username">{{ __('Username') }}</label><input class="ltr" id="username" name="username" value="{{ old('username', $db['username']) }}" required autocomplete="off">
            <label for="password">{{ __('Password') }}</label><input class="ltr" id="password" name="password" type="password" autocomplete="new-password">
            @if ($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
            <button class="btn" type="submit" onclick="this.textContent='{{ __('Setting up, please wait…') }}'">{{ __('Connect and create tables') }}</button>
        </form>

    @elseif ($step === 'admin')
        <h1>{{ __('Your administrator account') }}</h1>
        <p>{{ __('The database is ready. Name your site and create the account you will sign in with.') }}</p>
        <form method="POST" action="/install/admin">
            @csrf
            <label for="site_name">{{ __('Site name') }}</label><input id="site_name" name="site_name" value="{{ old('site_name', __('Masmari')) }}" required>
            <div class="row">
                <div><label for="timezone">{{ __('Time zone') }}</label>
                    <select id="timezone" name="timezone" class="ltr">
                        @foreach (timezone_identifiers_list() as $zone)<option value="{{ $zone }}" @selected(old('timezone', 'UTC') === $zone)>{{ $zone }}</option>@endforeach
                    </select></div>
                <div><label for="currency">{{ __('Currency (for library fines)') }}</label><input class="ltr" id="currency" name="currency" value="{{ old('currency', 'USD') }}" maxlength="3" required style="text-transform:uppercase"></div>
            </div>
            @unless (old('timezone'))
                <script>try { const z = Intl.DateTimeFormat().resolvedOptions().timeZone; const s = document.getElementById('timezone'); if (z && [...s.options].some(o => o.value === z)) s.value = z; } catch (e) {}</script>
            @endunless
            <label for="name">{{ __('Your name') }}</label><input id="name" name="name" value="{{ old('name') }}" required>
            <label for="email">{{ __('Email') }}</label><input class="ltr" id="email" name="email" type="email" value="{{ old('email') }}" required>
            <label for="pw">{{ __('Password') }}</label><input class="ltr" id="pw" name="password" type="password" required minlength="8" autocomplete="new-password">
            <div class="hint">{{ __('At least 8 characters. Suggestion:') }} <code>{{ $suggested }}</code></div>
            <label for="pw2">{{ __('Confirm password') }}</label><input class="ltr" id="pw2" name="password_confirmation" type="password" required minlength="8" autocomplete="new-password">
            @if ($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
            <button class="btn" type="submit">{{ __('Finish installation') }}</button>
        </form>

    @else
        <h1>{{ __('Masmari is installed') }}</h1>
        <p>{{ __('Sign in with :email. Then add the scheduler to cron so OCR, reminders and clean-up run on time:', ['email' => $email]) }}</p>
        <p><code>* * * * * cd {{ base_path() }} &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</code></p>
        <a class="btn" href="/login">{{ __('Go to sign in') }}</a>
    @endif
</div>
</body>
</html>
