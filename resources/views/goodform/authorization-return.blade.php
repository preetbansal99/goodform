<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @if($autoReturn ?? false)<meta http-equiv="refresh" content="0;url={{ $returnUrl }}">@endif
    <title>Return to Goodform</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; font: 16px/1.6 system-ui, sans-serif; }
        main { width: min(100% - 3rem, 32rem); margin: 4rem auto; }
        a { display: inline-block; padding: .65rem 1rem; border-radius: .65rem; background: #322555; color: #fff; }
    </style>
</head>
<body>
    <main>
        <h1>Goodform</h1>
        <p>{{ $message }}</p>
        <a href="{{ $returnUrl }}">Return to Goodform</a>
    </main>
</body>
</html>
