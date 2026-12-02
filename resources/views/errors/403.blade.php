<!DOCTYPE html>
<html lang="id">
<head>@include('partials.head', ['title' => 'Menu tidak tersedia'])</head>
<body class="flex min-h-screen items-center justify-center bg-surface p-6 font-sans text-ink">
    <div class="flex max-w-sm flex-col items-center gap-3 text-center">
        <div class="flex size-14 items-center justify-center rounded-2xl bg-navy-900"><img src="/img/logo-brief.png" alt="" class="size-11 rounded-lg bg-white p-0.5"></div>
        <div class="text-5xl font-extrabold text-navy-900">403</div>
        <h1 class="text-lg font-bold">Menu tidak tersedia</h1>
        <p class="text-sm text-muted">{{ $exception->getMessage() ?: "Menu ini tidak tersedia untuk jabatan Anda." }}</p>
        <a href="{{ url('/beranda') }}" class="mt-2 rounded-xl bg-navy-900 px-5 py-2.5 text-sm font-bold text-white">Kembali ke beranda</a>
    </div>
</body>
</html>
