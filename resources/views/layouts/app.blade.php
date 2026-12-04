@php
    use App\Support\Akses;
    use App\Support\Menu;
    $user = auth()->user();
    $jab = Akses::jabatan();
    $tersedia = Akses::jabatanTersedia();
    $grup = Menu::grup();
    $mobile = Menu::mobile();
    $unread = \App\Models\Notifikasi::milikSaya()->whereNull('dibaca_at')->count()
        + \App\Models\PesanLangsung::masuk()->whereNull('dibaca_at')->count();
    $arsipTertunda = Akses::boleh('earsip') ? \App\Services\EArsipService::tertunda($user, $jab) : 0;
    $bebasTertunda = $jab?->isPejabat() ? \App\Services\BebasTugasService::tertunda($jab) : 0;
    $verifTertunda = Akses::boleh('verifikasi') ? \App\Models\Laporan::where('tujuan_jabatan_id', $jab->id)->where('verifikasi', 'menunggu')->count() : 0;
    $isCurrent = fn ($r) => request()->routeIs($r) || request()->routeIs($r.'.*') || ($r === 'arsip.index' && request()->routeIs('arsip.show', 'arsip.edit'));
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    @include('partials.head')
</head>
<body class="min-h-screen bg-surface font-sans text-ink antialiased">

    {{-- Sidebar (desktop) + drawer (HP) --}}
    <div x-data x-cloak x-show="$store.nav.open" x-transition.opacity class="fixed inset-0 z-40 bg-navy-950/60 lg:hidden" @click="$store.nav.open = false"></div>
    <aside x-data @keydown.escape.window="$store.nav.open = false"
        class="fixed inset-y-0 left-0 z-50 flex w-72 -translate-x-full flex-col bg-navy-900 text-white transition-transform duration-200 lg:w-64 lg:translate-x-0"
        :style="$store.nav.open ? 'translate: 0 0' : ''">
        <div class="flex items-center gap-3 px-5 pt-5 pb-4">
            <div class="flex size-10 items-center justify-center rounded-xl bg-white"><img src="/img/logo-brief.png" alt="Logo BRIEF" class="size-8 object-contain"></div>
            <div class="flex flex-col leading-tight">
                <span class="text-lg font-extrabold tracking-[2px]">BRIEF</span>
                <span class="text-[11px] text-navy-200">DPMPTSP Kab. Bengkalis</span>
            </div>
            <button class="ms-auto rounded-lg p-1.5 text-navy-200 hover:bg-navy-700 lg:hidden" @click="$store.nav.open = false" aria-label="Tutup menu"><flux:icon name="x-mark" class="size-5" /></button>
        </div>

        <div class="mx-4 mb-3 rounded-xl bg-navy-700/60 px-3 py-2.5">
            <div class="truncate text-sm font-bold">{{ $user->name }}</div>
            <div class="truncate text-[11px] text-navy-200">{{ $jab?->nama ?? $user->role->label() }}</div>
            @if (count($tersedia) > 1)
                <form method="POST" action="{{ route('ganti-jabatan') }}" class="mt-2">
                    @csrf
                    <select name="jabatan_id" onchange="this.form.submit()" class="w-full rounded-lg border-0 bg-navy-900 px-2 py-1.5 text-xs text-white focus:ring-1 focus:ring-gold-500" aria-label="Jalankan sebagai">
                        @foreach ($tersedia as $j)
                            <option value="{{ $j->id }}" @selected($jab?->id === $j->id)>{{ $j->id === $user->jabatan_id ? 'Definitif: ' : 'Plh: ' }}{{ $j->nama }}</option>
                        @endforeach
                    </select>
                </form>
            @endif
        </div>

        <nav class="flex-1 overflow-y-auto px-3 pb-4">
            @foreach ($grup as $g)
                <div class="px-2 pt-3 pb-1 text-[10px] font-bold uppercase tracking-wider text-navy-300">{{ $g['judul'] }}</div>
                @foreach ($g['items'] as $it)
                    <a href="{{ route($it['route']) }}" wire:navigate @click="$store.nav.open = false"
                       @class(['flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-semibold transition',
                               'bg-white text-navy-900' => $isCurrent($it['route']),
                               'text-navy-100 hover:bg-navy-700' => ! $isCurrent($it['route'])])>
                        <flux:icon :name="$it['icon']" variant="outline" class="size-5 shrink-0" />
                        <span class="truncate">{{ $it['label'] }}</span>
                        @if ($it['route'] === 'pesan' && $unread)
                            <span class="ms-auto rounded-full bg-gold-500 px-1.5 text-[10px] font-extrabold text-navy-900">{{ $unread }}</span>
                        @elseif ($it['route'] === 'arsip.index' && $arsipTertunda)
                            <span class="ms-auto rounded-full bg-gold-500 px-1.5 text-[10px] font-extrabold text-navy-900">{{ $arsipTertunda }}</span>
                        @elseif ($it['route'] === 'tim.verifikasi' && $verifTertunda)
                            <span class="ms-auto rounded-full bg-gold-500 px-1.5 text-[10px] font-extrabold text-navy-900" title="Laporan menunggu verifikasi Anda">{{ $verifTertunda }}</span>
                        @elseif ($it['route'] === 'bebas-tugas' && $bebasTertunda)
                            <span class="ms-auto rounded-full bg-gold-500 px-1.5 text-[10px] font-extrabold text-navy-900" title="Pengajuan bawahan menunggu keputusan">{{ $bebasTertunda }}</span>
                        @endif
                    </a>
                @endforeach
            @endforeach
        </nav>

        <div class="border-t border-navy-700 px-3 py-3">
            <a href="{{ route('profile.edit') }}" wire:navigate @class(['flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-semibold', 'bg-white text-navy-900' => request()->routeIs('profile.edit', 'security.edit'), 'text-navy-100 hover:bg-navy-700' => ! request()->routeIs('profile.edit', 'security.edit')])>
                <flux:icon name="user-circle" class="size-5" /> Profil & keamanan
            </a>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-sm font-semibold text-navy-100 hover:bg-navy-700" data-test="logout-button">
                    <flux:icon name="arrow-right-start-on-rectangle" class="size-5" /> Keluar
                </button>
            </form>
        </div>
    </aside>

    <div class="flex min-h-screen flex-col lg:ps-64">
        {{-- Topbar desktop --}}
        <header class="sticky top-0 z-30 hidden h-14 items-center gap-4 border-b border-line bg-white/90 px-8 backdrop-blur lg:flex">
            <span class="text-sm text-muted">{{ \App\Support\Jam::tanggal() }}</span>
            @if (Akses::sebagaiPlh())
                <span class="b-chip bg-gold-50 text-gold-800">Sebagai Plh · {{ $jab->nama }}</span>
            @endif
            <div class="ms-auto flex items-center gap-2">
                <a href="{{ route('pesan') }}" wire:navigate class="relative rounded-lg p-2 text-navy-900 hover:bg-navy-50" aria-label="Pesan dan notifikasi">
                    <flux:icon name="bell" class="size-5" />
                    @if ($unread)
                        <span class="absolute -top-0.5 -right-0.5 flex min-w-4 items-center justify-center rounded-full bg-red-700 px-1 text-[10px] font-bold text-white">{{ $unread }}</span>
                    @endif
                </a>
                <span class="hidden h-6 w-px bg-line xl:block"></span>
                <div class="hidden text-right leading-tight xl:block">
                    <div class="text-sm font-bold">{{ $user->name }}</div>
                    <div class="text-[11px] text-muted">{{ $jab?->nama ?? $user->role->label() }}</div>
                </div>
                <flux:avatar :name="$user->name" :initials="$user->initials()" size="sm" color="auto" />
            </div>
        </header>

        <main class="flex-1 pb-24 lg:pb-10">
            {{ $slot }}
        </main>
    </div>

    {{-- Bottom nav (HP) --}}
    <nav class="fixed inset-x-0 bottom-0 z-30 grid h-16 border-t border-line bg-white pb-[env(safe-area-inset-bottom)] lg:hidden"
         style="grid-template-columns: repeat({{ count($mobile) + 1 }}, minmax(0, 1fr));">
        @foreach ($mobile as $m)
            <a href="{{ route($m['route']) }}" wire:navigate
               @class(['relative flex flex-col items-center justify-center gap-0.5 text-[11px]',
                       'font-bold text-navy-900' => $isCurrent($m['route']),
                       'font-semibold text-muted' => ! $isCurrent($m['route'])])>
                <flux:icon :name="$m['icon']" :variant="$isCurrent($m['route']) ? 'solid' : 'outline'" class="size-[22px]" />
                {{ $m['label'] }}
                @if (($m['route'] === 'pesan' && $unread) || ($m['route'] === 'arsip.index' && $arsipTertunda) || ($m['route'] === 'tim.verifikasi' && $verifTertunda))
                    <span class="absolute top-2 left-1/2 ms-2 size-2 rounded-full bg-red-700"></span>
                @endif
            </a>
        @endforeach
        <button type="button" x-data @click="$store.nav.open = true" aria-label="Buka menu" class="flex flex-col items-center justify-center gap-0.5 text-[11px] font-semibold text-muted">
            <span class="relative"><flux:icon name="bars-3" class="size-[22px]" />
                @if (($unread && ! collect($mobile)->contains('route', 'pesan')) || ($arsipTertunda && ! collect($mobile)->contains('route', 'arsip.index')) || $bebasTertunda)<span class="absolute -top-0.5 -right-1 size-2 rounded-full bg-red-700"></span>@endif
            </span> Menu
        </button>
    </nav>

    @persist('toast')
        <flux:toast.group position="top end">
            <flux:toast />
        </flux:toast.group>
    @endpersist

    @fluxScripts
</body>
</html>
