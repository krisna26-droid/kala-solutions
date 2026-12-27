@php
    $message = $exception->getMessage() !== '' ? $exception->getMessage() : __('errors.forbidden_page');
    $home = auth()->check() ? url('/dashboard') : url('/login');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>403 · Kala Solutions</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #F7F6F3; color: #18181b; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { max-width: 26rem; margin: 1.5rem; padding: 1.75rem; background: #fff; border: 1px solid #E7E5E0; border-radius: .75rem; }
        .code { font: 600 .75rem ui-monospace, monospace; color: #71717a; letter-spacing: .05em; }
        h1 { margin: .4rem 0 .5rem; font-size: 1.05rem; }
        p { margin: 0 0 1.25rem; font-size: .85rem; line-height: 1.5; color: #52525b; }
        .actions { display: flex; gap: .5rem; flex-wrap: wrap; }
        a, button { font-size: .8rem; font-weight: 500; padding: .45rem .8rem; border-radius: .4rem; text-decoration: none; cursor: pointer; }
        a { background: #18181b; color: #fff; border: 1px solid #18181b; }
        button { background: #fff; color: #3f3f46; border: 1px solid #DCD9D0; }
    </style>
</head>
<body>
    <main>
        <div class="code">403</div>
        <h1>{{ __('errors.forbidden_title') }}</h1>
        <p>{{ $message }}</p>
        <div class="actions">
            <a href="{{ $home }}">{{ __('errors.forbidden_home') }}</a>
            <button type="button" onclick="history.back()">{{ __('errors.forbidden_back') }}</button>
        </div>
    </main>
</body>
</html>
