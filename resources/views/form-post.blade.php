<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Redirecting to payment gateway…</title>
</head>
<body>
    <form method="POST" action="{{ $url }}" id="payngin-form">
        @foreach ($fields as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <noscript>
            <button type="submit">Continue to payment</button>
        </noscript>
    </form>
    <script>document.getElementById('payngin-form').submit();</script>
</body>
</html>
