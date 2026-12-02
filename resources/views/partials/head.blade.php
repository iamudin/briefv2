<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
<meta name="theme-color" content="#0E2B4B" />

<title>
    {{ filled($title ?? null) ? $title.' · BRIEF' : 'BRIEF · DPMPTSP Bengkalis' }}
</title>

<link rel="icon" href="/img/logo-brief.png" type="image/png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
