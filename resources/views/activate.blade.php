<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir(app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Activate the system') }} - {{ \App\Models\Setting::get('site_name', config('app.name', 'Masmari')) }}</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <style>
        :root { color-scheme: light dark; --bg: #f3f4fb; --card: #fff; --text: #1f2937; --muted: #6b7280; --border: #d1d5db; --accent: #b5532e; --red: #dc2626; }
        @media (prefers-color-scheme: dark) { :root { --bg: #0f172a; --card: #1e293b; --text: #e5e7eb; --muted: #94a3b8; --border: #334155; --accent: #e07a50; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; background: var(--bg); color: var(--text); font-family: Tahoma, "Segoe UI", sans-serif; }
        .card { width: 100%; max-width: 440px; background: var(--card); border: 1px solid var(--border); border-radius: 18px; padding: 28px 24px; }
        .logo { width: 56px; height: 56px; border-radius: 14px; display: block; margin-bottom: 14px; }
        h1 { font-size: 1.25rem; margin: 0 0 8px; }
        p { color: var(--muted); font-size: .9rem; line-height: 1.7; margin: 0 0 18px; }
        label { display: block; font-size: .85rem; margin-bottom: 6px; }
        input { width: 100%; padding: 12px; border-radius: 10px; border: 1px solid var(--border); background: transparent; color: var(--text); font-size: 1.1rem; letter-spacing: 2px; text-align: center; direction: ltr; text-transform: uppercase; }
        button { margin-top: 14px; width: 100%; padding: 12px; border: 0; border-radius: 10px; background: var(--accent); color: #fff; font-size: 1rem; cursor: pointer; }
        .error { color: var(--red); font-size: .85rem; margin-top: 8px; }
        .machine { margin-top: 20px; padding-top: 14px; border-top: 1px solid var(--border); font-size: .8rem; color: var(--muted); }
        .machine code { direction: ltr; display: inline-block; font-size: .9rem; color: var(--text); }
    </style>
</head>
<body>
    <form class="card" method="POST" action="/activate">
        @csrf
        <img class="logo" src="/favicon.svg" alt="">
        <h1>{{ __('Activate the system on this computer') }}</h1>
        <p>{{ __('Enter your activation code (from the license platform). Activation needs internet only once; after that the system works offline. Each code works on one computer only.') }}</p>
        <label for="code">{{ __('Activation code') }}</label>
        <input id="code" name="code" value="{{ old('code') }}" placeholder="XXXX-XXXX-XXXX-XXXX" autocomplete="off" required autofocus>
        @error('code') <div class="error">{{ $message }}</div> @enderror
        <button type="submit">{{ __('Activate') }}</button>
        <div class="machine">{{ __('This computer ID:') }} <code>{{ $machineId }}</code> ({{ $machineName }})</div>
    </form>
</body>
</html>
