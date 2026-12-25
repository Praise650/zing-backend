@props(['title'])
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title }} · Zing</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 22rem; margin: 3rem auto; padding: 0 1rem; }
        label, input, button { display: block; width: 100%; box-sizing: border-box; font-size: 1rem; }
        input { margin: .25rem 0 1rem; padding: .6rem; }
        button { padding: .7rem; }
        .error { color: #b00020; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    {{ $slot }}
</body>
</html>
