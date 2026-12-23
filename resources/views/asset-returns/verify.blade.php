<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ trans('asset_returns.verify_title') }}</title>
    <style>
        body { background: #f5f6f8; color: #202830; font: 1rem/1.5 system-ui, sans-serif; margin: 0; padding: 1rem; }
        main { background: #fff; border: 1px solid #d7dde3; border-radius: .375rem; margin: 2rem auto; max-width: 42rem; padding: 1.5rem; }
        h1 { font-size: 1.5rem; margin: 0 0 1rem; }
        dt { font-weight: 600; }
        dd { margin: 0 0 1rem; overflow-wrap: anywhere; }
    </style>
</head>
<body>
    <main>
        <h1>{{ trans('asset_returns.verify_title') }}</h1>
        <dl>
            <dt>{{ trans('asset_returns.protocol') }}</dt>
            <dd>{{ $protocol }}</dd>
            <dt>{{ trans('asset_returns.pdf') }}</dt>
            <dd>{{ trans('asset_returns.status.'.$status) }}</dd>
            @if ($hash)
                <dt>SHA-256</dt>
                <dd><code>{{ $hash }}</code></dd>
            @endif
        </dl>
    </main>
</body>
</html>
