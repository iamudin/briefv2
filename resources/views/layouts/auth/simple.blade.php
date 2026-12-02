<!DOCTYPE html>
<html lang="id">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-surface font-sans text-ink antialiased">
        <div class="grid min-h-svh lg:grid-cols-2">
            <div class="relative hidden flex-col justify-between bg-navy-900 p-12 text-white lg:flex">
                <div class="flex items-center gap-3">
                    <div class="flex size-12 items-center justify-center rounded-2xl bg-white"><img src="/img/logo-brief.png" alt="" class="size-10"></div>
                    <div><div class="text-2xl font-extrabold tracking-[3px]">BRIEF</div><div class="text-xs text-navy-200">DPMPTSP Kabupaten Bengkalis</div></div>
                </div>
                <div class="flex flex-col gap-5">
                    <p class="text-4xl font-bold leading-tight">Kerja Benar,<br>Benar Kerja.</p>
                    <p class="max-w-md text-sm leading-relaxed text-navy-200">Arahan berjenjang, akuntabilitas harian, dan pembinaan berkelanjutan untuk seluruh pegawai DPMPTSP.</p>
                    <div class="grid max-w-md grid-cols-5 gap-2 text-center">
                        @foreach (['B' => 'Bersama', 'R' => 'Responsif', 'I' => 'Integratif', 'E' => 'Efektif', 'F' => 'Fokus'] as $h => $n)
                            <div class="rounded-xl bg-navy-700/70 px-1 py-3"><div class="text-xl font-extrabold text-gold-500">{{ $h }}</div><div class="text-[10px] text-navy-100">{{ $n }}</div></div>
                        @endforeach
                    </div>
                </div>
                <p class="text-xs text-navy-300">Lokasi hanya direkam saat SIAP dan melapor, pada jam kerja.</p>
            </div>
            <div class="flex flex-col items-center justify-center gap-6 p-6 md:p-10">
                <div class="flex w-full max-w-sm flex-col gap-6">
                    <div class="flex items-center gap-3 lg:hidden">
                        <div class="flex size-11 items-center justify-center rounded-xl bg-navy-900"><img src="/img/logo-brief.png" alt="" class="size-9 rounded-md bg-white p-0.5"></div>
                        <div><div class="text-xl font-extrabold tracking-[3px] text-navy-900">BRIEF</div><div class="text-xs text-muted">DPMPTSP Kabupaten Bengkalis</div></div>
                    </div>
                    {{ $slot }}
                </div>
            </div>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
