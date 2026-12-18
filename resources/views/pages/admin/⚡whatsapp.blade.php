<?php

use App\Models\AuditLog;
use App\Models\Pengaturan;
use App\Models\User;
use App\Models\WhatsappPesan;
use App\Services\WhatsAppService;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/** Konfigurasi WA gateway + pairing QR + log pengiriman (diadopsi dari newbrief). */
new #[Title('WhatsApp Gateway')] class extends Component {
    use WithPagination;

    public bool $aktif = false;
    public bool $verifikasiTls = true;
    public string $host = '';
    public string $sesi = '';
    public string $apiKey = ''; // kosong = pertahankan key tersimpan
    /** Kategori notifikasi BRIEF yang diteruskan ke WhatsApp. */
    public array $kategoriAktif = [];

    public bool $pairing = false;
    public string $statusPairing = 'idle'; // idle | waiting | stale | connected | error
    public ?string $qr = null;
    public ?string $galatPairing = null;
    public ?int $qrDibuat = null;

    public string $nomorUji = '';

    /** Pengaman anti-blokir nomor pengirim. */
    public int $jedaMin = WhatsAppService::JEDA_MIN;
    public int $jedaMaks = WhatsAppService::JEDA_MAKS;
    public int $batasJam = WhatsAppService::BATAS_PENGIRIM_PER_JAM;

    public function mount(): void
    {
        $this->aktif = Pengaturan::get('wa.aktif') === '1';
        $this->verifikasiTls = Pengaturan::get('wa.verifikasi_tls') !== '0';
        $this->host = (string) Pengaturan::get('wa.host');
        $this->sesi = (string) (Pengaturan::get('wa.session') ?: 'brief');
        $this->kategoriAktif = array_values(array_diff(array_keys(WhatsAppService::KATEGORI), WhatsAppService::kategoriMati()));
        [$this->jedaMin, $this->jedaMaks] = WhatsAppService::jeda();
        $this->batasJam = WhatsAppService::batasPengirimPerJam();
    }

    public function simpanPengaman(): void
    {
        $this->validate([
            'jedaMin' => ['required', 'integer', 'min:3', 'max:300'],
            'jedaMaks' => ['required', 'integer', 'gte:jedaMin', 'max:600'],
            'batasJam' => ['required', 'integer', 'min:10', 'max:600'],
        ], [], ['jedaMin' => 'jeda minimum', 'jedaMaks' => 'jeda maksimum', 'batasJam' => 'batas per jam']);

        Pengaturan::set('wa.jeda_min', (string) $this->jedaMin);
        Pengaturan::set('wa.jeda_maks', (string) $this->jedaMaks);
        Pengaturan::set('wa.batas_jam', (string) $this->batasJam);
        AuditLog::catat('ubah_whatsapp_pengaman', null, ['jeda' => [$this->jedaMin, $this->jedaMaks], 'batas_jam' => $this->batasJam]);
        Flux::toast(variant: 'success', text: 'Pengaman pengiriman disimpan.');
    }

    /** Hentikan semua pengiriman WA sementara (mis. nomor terindikasi dibatasi WhatsApp). */
    public function hentikanPengiriman(): void
    {
        WhatsAppService::pasangRem('Dihentikan manual oleh '.auth()->user()->name.'.');
        AuditLog::catat('wa_rem_pasang');
        Flux::toast(variant: 'success', text: 'Pengiriman WhatsApp dihentikan. Pesan antre ditahan.');
    }

    public function lanjutkanPengiriman(WhatsAppService $wa): void
    {
        [$ulang, $kedaluwarsa] = $wa->lepasRem();
        AuditLog::catat('wa_rem_lepas', null, ['diantrekan' => $ulang, 'kedaluwarsa' => $kedaluwarsa]);
        Flux::toast(variant: 'success', text: "Pengiriman dilanjutkan: {$ulang} pesan diantrekan ulang bertahap".($kedaluwarsa ? ", {$kedaluwarsa} kedaluwarsa tidak dikirim." : '.'));
    }

    public function simpan(): void
    {
        $this->validate([
            'host' => ['nullable', 'url:https,http', 'max:255'],
            'sesi' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/'],
            'apiKey' => ['nullable', 'string', 'max:255'],
        ], ['sesi.regex' => 'Nama session hanya huruf, angka, - dan _.'], ['host' => 'URL API', 'sesi' => 'nama session', 'apiKey' => 'API key']);

        if ($this->aktif && blank($this->host)) {
            $this->addError('host', 'Isi URL API gateway sebelum mengaktifkan WhatsApp.');

            return;
        }
        if ($this->aktif && blank($this->apiKey) && blank(WhatsAppService::apiKey())) {
            $this->addError('apiKey', 'wa-gateway v5 mewajibkan API key. Buat di dashboard gateway → API Keys.');

            return;
        }
        if (filled($this->apiKey)) {
            WhatsAppService::simpanApiKey($this->apiKey);
            $this->apiKey = '';
        }

        Pengaturan::set('wa.host', rtrim($this->host, '/'));
        Pengaturan::set('wa.session', $this->sesi);
        Pengaturan::set('wa.aktif', $this->aktif ? '1' : '0');
        Pengaturan::set('wa.verifikasi_tls', $this->verifikasiTls ? '1' : '0');
        Pengaturan::set('wa.kategori_mati', implode(',', array_diff(array_keys(WhatsAppService::KATEGORI), $this->kategoriAktif)) ?: null);
        WhatsAppService::ingatKoneksi(null); // gateway/session bisa berubah → cek ulang
        AuditLog::catat('ubah_whatsapp', null, ['host' => $this->host, 'session' => $this->sesi, 'aktif' => $this->aktif, 'kategori' => $this->kategoriAktif]);
        Flux::toast(variant: 'success', text: 'Pengaturan WhatsApp disimpan.');
    }

    /** Cek status perangkat ke gateway (otomatis saat halaman dibuka & berkala, atau manual). */
    public function cekKoneksi(bool $manual = false): void
    {
        $terakhir = Pengaturan::get('wa.koneksi_dicek');
        if (! $manual && Pengaturan::get('wa.koneksi') && $terakhir && now()->diffInSeconds($terakhir, true) < 45) {
            return;
        }

        $st = app(WhatsAppService::class)->cekKoneksi();
        if ($manual) {
            Flux::toast(variant: $st['state'] === 'connected' ? 'success' : 'danger', text: match ($st['state']) {
                'connected' => 'WhatsApp terhubung.',
                'needs_scan' => 'Belum terhubung — perlu scan QR.',
                'unreachable' => 'Gateway tidak dapat dihubungi.',
                default => 'Gateway belum dikonfigurasi.',
            });
        }
    }

    /** Buka jendela pairing. QR diminta SEKALI; selanjutnya hanya status yang dipantau. */
    public function bukaPairing(WhatsAppService $wa): void
    {
        $this->pairing = true;
        $this->reset('qr', 'galatPairing');

        if (! WhatsAppService::terkonfigurasi()) {
            $this->statusPairing = 'error';
            $this->galatPairing = 'Simpan URL API dan nama session terlebih dahulu.';

            return;
        }
        if ($wa->cekKoneksi()['state'] === 'connected') {
            $this->statusPairing = 'connected';

            return;
        }
        $this->mintaQr($wa);
    }

    public function tutupPairing(): void
    {
        $this->reset('pairing', 'qr', 'galatPairing');
        $this->statusPairing = 'idle';
    }

    /**
     * Minta QR ke gateway. Gateway hanya mengirim QR saat session baru dibuat, jadi bila belum
     * terhubung session direset SEKALI lalu dimulai ulang — hanya atas klik, tidak dari polling.
     */
    public function mintaQr(WhatsAppService $wa, bool $bolehReset = true): void
    {
        $hasil = $wa->mulaiSesi();

        if (empty($hasil['qr']) && ($hasil['status'] ?? null) !== 'connected' && $bolehReset && $wa->cekKoneksi()['state'] !== 'connected') {
            $wa->putusSesi();
            usleep(800_000);
            $hasil = $wa->mulaiSesi();
        }

        if (isset($hasil['error']) && empty($hasil['qr'])) {
            if ($wa->cekKoneksi()['state'] === 'connected') {
                $this->statusPairing = 'connected';

                return;
            }
            $this->statusPairing = 'error';
            $this->galatPairing = $hasil['error'];

            return;
        }

        if (($hasil['status'] ?? null) === 'connected') {
            WhatsAppService::ingatKoneksi('connected');
            $this->statusPairing = 'connected';
            $this->qr = null;

            return;
        }

        if (! empty($hasil['qr'])) {
            WhatsAppService::ingatKoneksi('needs_scan', 'Menunggu scan QR.');
            $this->statusPairing = 'waiting';
            $this->qr = $hasil['qr'];
            $this->qrDibuat = now()->timestamp;
            $this->galatPairing = null;

            return;
        }

        $this->statusPairing = 'stale';
        $this->qr = null;
        $this->galatPairing = 'Gateway belum mengirim QR'.(isset($hasil['message']) ? ' ('.$hasil['message'].')' : '').'. Klik "Buat QR baru" untuk mencoba lagi.';
    }

    public function resetDanMintaQr(WhatsAppService $wa): void
    {
        $wa->putusSesi();
        usleep(800_000);
        $this->mintaQr($wa, bolehReset: false);
    }

    /** Polling selama jendela terbuka: hanya membaca status, TIDAK membuat QR baru. */
    public function pantauPairing(WhatsAppService $wa): void
    {
        if (! $this->pairing || $this->statusPairing === 'connected') {
            return;
        }
        if ($wa->cekKoneksi()['state'] === 'connected') {
            $this->statusPairing = 'connected';
            $this->qr = null;
            $this->galatPairing = null;
            Flux::toast(variant: 'success', text: 'WhatsApp berhasil terhubung.');
        }
    }

    public function putusPerangkat(WhatsAppService $wa): void
    {
        $hasil = $wa->putusSesi();
        if (! isset($hasil['error'])) {
            WhatsAppService::ingatKoneksi('needs_scan', 'Perangkat diputus. Scan QR untuk menghubungkan kembali.');
        }
        $this->qr = null;
        $this->statusPairing = 'idle';
        Flux::toast(variant: isset($hasil['error']) ? 'danger' : 'success', text: $hasil['error'] ?? 'Perangkat WhatsApp diputus.');
    }

    public function kirimUji(WhatsAppService $wa): void
    {
        $this->validate(['nomorUji' => 'required|string|max:20'], [], ['nomorUji' => 'nomor tujuan']);
        $tujuan = WhatsAppService::formatNomor($this->nomorUji);
        if (! $tujuan || ! WhatsAppService::terkonfigurasi()) {
            $this->addError('nomorUji', $tujuan ? 'Simpan konfigurasi gateway terlebih dahulu.' : 'Nomor tidak valid.');

            return;
        }

        $wa->antrekan($tujuan, '*BRIEF* — Pesan uji notifikasi WhatsApp. Jika pesan ini diterima, konfigurasi sudah benar.', 'uji');
        Flux::toast(text: "Pesan uji diantrekan ke {$tujuan}. Pastikan queue worker berjalan.");
    }

    public function ulangi(int $id): void
    {
        $pesan = WhatsappPesan::findOrFail($id);
        $pesan->update(['status' => 'antre', 'galat' => null, 'created_at' => now()]); // tidak dianggap kedaluwarsa
        app(WhatsAppService::class)->jadwalkan($pesan);
    }

    public function with(): array
    {
        return [
            'daftar' => WhatsappPesan::with('user')->latest('id')->paginate(15),
            'statistik' => WhatsappPesan::whereDate('created_at', today())->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            'tanpaNomor' => User::where('aktif', true)->whereNotNull('jabatan_id')->get(['id', 'no_wa'])->filter(fn ($u) => ! WhatsAppService::formatNomor($u->no_wa))->count(),
            'terkonfigurasi' => WhatsAppService::terkonfigurasi(),
            'sumberKey' => filled(Pengaturan::get('wa.api_key')) ? 'tersimpan' : (config('services.wa_gateway.key') ? 'env' : null),
            'koneksi' => WhatsAppService::koneksi(),
            'rem' => WhatsAppService::rem(),
            'selesai' => WhatsAppService::perkiraanSelesai(),
            'terkirimSejam' => WhatsappPesan::where('status', 'terkirim')->where('terkirim_at', '>=', now()->subHour())->count(),
        ];
    }
}; ?>

@php
    $state = $koneksi['state'];
    $ui = [
        'connected' => ['border-green-200 bg-green-50', 'bg-green-600', 'text-green-800', 'Terhubung', 'Perangkat WhatsApp sudah ditautkan. Notifikasi siap dikirim.'],
        'needs_scan' => ['border-gold-200 bg-gold-50', 'bg-gold-500', 'text-gold-800', 'Belum terhubung — perlu scan QR', $koneksi['message'] ?? 'Perangkat belum ditautkan.'],
        'unreachable' => ['border-red-200 bg-red-50', 'bg-red-700', 'text-red-700', 'Gateway tidak dapat dihubungi', $koneksi['message'] ?? 'Periksa URL API dan pastikan gateway berjalan.'],
        'unknown' => ['border-line bg-surface', 'bg-navy-300', 'text-ink', 'Memeriksa status…', 'Menghubungi gateway untuk mengecek perangkat.'],
        'unconfigured' => ['border-line bg-surface', 'bg-navy-300', 'text-ink', 'Belum dikonfigurasi', 'Isi API URL, nama session, dan API key lalu simpan.'],
    ][$state] ?? ['border-line bg-surface', 'bg-navy-300', 'text-ink', $state, ''];
@endphp
<div>
    <x-brief.hero kicker="Master data · Super Admin" title="WhatsApp Gateway" />

    <x-brief.page class="lg:grid lg:grid-cols-3 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            {{-- Status pairing perangkat --}}
            <section class="flex items-center gap-4 rounded-2xl border p-4 {{ $ui[0] }}" data-test="wa-koneksi"
                @if ($terkonfigurasi) wire:init="cekKoneksi" wire:poll.60s="cekKoneksi" @endif>
                <span class="relative flex size-4 shrink-0">
                    @if (in_array($state, ['connected', 'unknown'], true))<span class="absolute inline-flex size-full animate-ping rounded-full opacity-60 {{ $ui[1] }}"></span>@endif
                    <span class="relative inline-flex size-4 rounded-full {{ $ui[1] }}"></span>
                </span>
                <div class="min-w-0 flex-1">
                    <div class="b-kicker text-muted">Status pairing WhatsApp</div>
                    <div class="text-base font-bold {{ $ui[2] }}">{{ $ui[3] }}</div>
                    <div class="text-xs text-muted">{{ $ui[4] }}@if ($koneksi['checked_at']) · dicek {{ \Illuminate\Support\Carbon::parse($koneksi['checked_at'])->diffForHumans() }}@endif</div>
                    @if ($terkonfigurasi)<div class="mt-0.5 font-mono text-[11px] text-muted">Session: {{ $sesi }}</div>@endif
                </div>
                @if ($terkonfigurasi)
                    <div class="flex shrink-0 flex-col gap-1.5">
                        @if ($state !== 'connected')<button type="button" wire:click="bukaPairing" class="b-btn-primary min-h-9 px-3 text-xs">Scan QR sekarang</button>@endif
                        <button type="button" wire:click="cekKoneksi(true)" wire:loading.attr="disabled" wire:target="cekKoneksi" class="b-btn-outline min-h-9 px-3 text-xs">
                            <span wire:loading.remove wire:target="cekKoneksi">Cek status</span><span wire:loading wire:target="cekKoneksi">Mengecek…</span>
                        </button>
                    </div>
                @endif
            </section>

            @if ($rem)
                <section class="flex flex-wrap items-center gap-3 rounded-2xl border border-red-200 bg-red-50 p-4" data-test="wa-rem">
                    <flux:icon name="hand-raised" class="size-8 shrink-0 text-red-700" />
                    <div class="min-w-0 flex-1">
                        <div class="text-base font-bold text-red-700">Pengiriman WhatsApp dihentikan (rem darurat)</div>
                        <div class="text-xs text-red-700">{{ $rem['alasan'] }} · sejak {{ \Illuminate\Support\Carbon::parse($rem['sejak'])->format('d/m H.i') }}</div>
                        <div class="mt-1 text-xs text-muted">Pesan baru dicatat "ditahan". Saat dilanjutkan, pesan ditahan ≤ {{ \App\Services\WhatsAppService::KEDALUWARSA_JAM }} jam dikirim ulang bertahap; yang lebih lama dilewati.</div>
                    </div>
                    <button type="button" wire:click="lanjutkanPengiriman" wire:confirm="Lanjutkan pengiriman WhatsApp? Pastikan perangkat terhubung dan nomor tidak sedang diblokir." class="b-btn-primary min-h-9 px-3 text-xs">Lanjutkan pengiriman</button>
                </section>
            @endif

            <form wire:submit="simpanPengaman" class="b-card grid gap-3 sm:grid-cols-3" data-test="wa-pengaman">
                <div class="flex flex-wrap items-center justify-between gap-2 sm:col-span-3">
                    <h2 class="b-h2">Pengaman anti-blokir</h2>
                    <span class="text-xs text-muted">{{ $terkirimSejam }} / {{ $batasJam }} terkirim sejam terakhir @if ($selesai && $selesai->isFuture()) · antrean selesai ± {{ $selesai->format('H.i') }} @endif</span>
                </div>
                <p class="text-xs text-muted sm:col-span-3">Pesan dikirim satu per satu dengan jeda acak dan disapa personal (nama, jabatan, tanggal) agar tidak dianggap spam oleh WhatsApp. Contoh: 90 pengingat dengan jeda 8–20 detik tersebar ± 20 menit. Bila gateway gagal {{ \App\Services\WhatsAppService::REM_GAGAL_BERUNTUN }}× beruntun, pengiriman berhenti otomatis. OTP masuk & lupa kata sandi tetap dikirim langsung.</p>
                <div><label class="b-label" for="jedaMin">Jeda minimum (detik)</label><input id="jedaMin" type="number" wire:model="jedaMin" class="b-input" min="3">@error('jedaMin')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="b-label" for="jedaMaks">Jeda maksimum (detik)</label><input id="jedaMaks" type="number" wire:model="jedaMaks" class="b-input">@error('jedaMaks')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="b-label" for="batasJam">Maks. pesan per jam</label><input id="batasJam" type="number" wire:model="batasJam" class="b-input" min="10">@error('batasJam')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div class="flex flex-wrap gap-2 sm:col-span-3">
                    <button class="b-btn-navy">Simpan pengaman</button>
                    @unless ($rem)
                        <button type="button" wire:click="hentikanPengiriman" wire:confirm="Hentikan semua pengiriman WhatsApp sekarang? Pesan yang antre akan ditahan sampai dilanjutkan." class="b-btn-outline">Hentikan pengiriman</button>
                    @endunless
                </div>
            </form>

            <form wire:submit="simpan" class="b-card grid gap-3 sm:grid-cols-2">
                <div class="flex items-center justify-between sm:col-span-2">
                    <h2 class="b-h2">WhatsApp API (WA Gateway)</h2>
                    <x-brief.status :tone="$aktif && $terkonfigurasi ? 'green' : 'gray'">{{ $aktif && $terkonfigurasi ? 'Notifikasi aktif' : 'Notifikasi nonaktif' }}</x-brief.status>
                </div>
                <div class="sm:col-span-2"><label class="b-label" for="host">API URL</label><input id="host" type="url" wire:model="host" class="b-input" placeholder="https://wa-gateway.domain.go.id">@error('host')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="b-label" for="sesi">API Session Name</label><input id="sesi" wire:model="sesi" class="b-input" placeholder="brief">@error('sesi')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div>
                    <label class="b-label" for="apiKey">API Key</label>
                    <input id="apiKey" type="password" wire:model="apiKey" class="b-input" autocomplete="off" placeholder="{{ $sumberKey ? '•••••••• (kosongkan bila tidak diganti)' : 'wag_…' }}">
                    <p class="mt-1 text-[11px] text-muted">{{ match ($sumberKey) { 'tersimpan' => 'Key tersimpan (terenkripsi).', 'env' => 'Memakai WA_GATEWAY_KEY dari .env.', default => 'Wajib sejak wa-gateway v5: dashboard gateway → API Keys → New key.' } }}</p>
                    @error('apiKey')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <div class="flex flex-col justify-end gap-2 sm:col-span-2">
                    <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" wire:model="aktif" class="size-5 accent-green-600"> Aktifkan notifikasi WhatsApp</label>
                    <label class="flex items-center gap-2 text-sm font-semibold" title="Matikan hanya bila gateway memakai sertifikat self-signed"><input type="checkbox" wire:model="verifikasiTls" class="size-5 accent-green-600"> Verifikasi sertifikat TLS gateway</label>
                </div>
                <fieldset class="flex flex-col gap-2 rounded-xl border border-line p-3 sm:col-span-2" data-kategori-wa>
                    <legend class="px-1 text-sm font-bold">Notifikasi yang dikirim ke WhatsApp</legend>
                    <p class="text-xs text-muted">Setiap notifikasi & pesan yang diterima pengguna di BRIEF juga dikirim ke nomor WhatsApp-nya (pejabat: pemegang jabatan + Plh aktif). Pengguna tanpa nomor WA dilewati. Matikan kategori yang tidak perlu agar tidak berlebihan.</p>
                    <div class="grid gap-1.5 sm:grid-cols-2">
                        @foreach (\App\Services\WhatsAppService::KATEGORI as $k => [$label])
                            <label class="flex items-center gap-2 text-[13px] font-semibold"><input type="checkbox" wire:model="kategoriAktif" value="{{ $k }}" class="size-4 accent-green-600"> {{ $label }}</label>
                        @endforeach
                    </div>
                </fieldset>
                <div class="flex flex-wrap gap-2 sm:col-span-2">
                    <button class="b-btn-navy">Simpan</button>
                    @if ($terkonfigurasi)
                        <button type="button" wire:click="bukaPairing" class="b-btn-primary">Scan WhatsApp Session</button>
                        <button type="button" wire:click="putusPerangkat" wire:confirm="Putuskan perangkat WhatsApp? Session beserta riwayat chat di gateway akan dihapus (DELETE /session), lalu perlu scan QR ulang." class="b-btn-outline">Putuskan perangkat</button>
                    @endif
                </div>
            </form>

            <section class="b-card flex flex-col gap-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="b-h2">Log pengiriman</h2>
                    <span class="text-xs text-muted">Hari ini: {{ $statistik['terkirim'] ?? 0 }} terkirim · {{ $statistik['antre'] ?? 0 }} antre · {{ $statistik['gagal'] ?? 0 }} gagal · {{ $statistik['ditahan'] ?? 0 }} ditahan · {{ $statistik['dilewati'] ?? 0 }} tidak dikirim</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="b-table min-w-[640px]">
                        <thead><tr><th>Waktu</th><th>Penerima</th><th>Pesan</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($daftar as $m)
                                <tr wire:key="wa-{{ $m->id }}">
                                    <td class="text-xs whitespace-nowrap text-muted">{{ $m->created_at->format('d/m H.i') }}</td>
                                    <td class="text-xs">{{ $m->user?->name ?? '—' }}<div class="font-mono text-muted">{{ $m->tujuan }}</div></td>
                                    <td class="max-w-sm text-xs whitespace-pre-line">{{ str($m->teks)->limit(140) }}@if ($m->galat)<div class="mt-1 text-red-700">{{ $m->galat }}</div>@endif</td>
                                    <td><x-brief.status :tone="$m->statusTone()">{{ $m->statusLabel() }}</x-brief.status><div class="text-[10px] text-muted">{{ $m->percobaan }}x @if ($m->status === 'antre' && $m->jadwal_at) · jadwal {{ $m->jadwal_at->format('H.i.s') }}@endif</div></td>
                                    <td class="text-right">@if (in_array($m->status, ['gagal', 'ditahan'], true) && ! $rem)<button type="button" wire:click="ulangi({{ $m->id }})" class="b-btn-outline min-h-8 px-2.5 text-xs">Ulangi</button>@endif</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="py-6 text-center text-xs text-muted">Belum ada pesan.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $daftar->links() }}
            </section>
        </div>

        <div class="flex flex-col gap-3 lg:gap-5">
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Kirim pesan uji</h2>
                <form wire:submit="kirimUji" class="flex flex-col gap-2">
                    <input wire:model="nomorUji" class="b-input" placeholder="08xxxxxxxxxx" inputmode="tel" aria-label="Nomor tujuan uji">
                    @error('nomorUji')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    <button class="b-btn-outline">Kirim uji</button>
                </form>
            </section>
            <section class="b-card flex flex-col gap-1.5 text-xs text-muted">
                <h2 class="b-h2">Notifikasi yang dikirim</h2>
                <span>• Surat masuk baru ke atasan operator (paraf)</span>
                <span>• Surat diparaf ke Kepala Dinas (disposisi)</span>
                <span>• Disposisi / terusan surat ke setiap penerima</span>
                <span>Pesan ke jabatan pejabat dikirim ke pemegang definitif dan Plh yang aktif.</span>
                @if ($tanpaNomor)
                    <a href="{{ route('admin.pegawai') }}" wire:navigate class="mt-2 rounded-xl bg-gold-50 p-2 font-semibold text-gold-800">{{ $tanpaNomor }} pegawai aktif belum punya nomor WhatsApp valid → lengkapi di Master Pegawai</a>
                @endif
                <span class="mt-2 rounded-xl bg-surface p-2">Gateway: <a href="https://github.com/mimamch/wa-gateway" target="_blank" rel="noopener" class="font-semibold text-navy-900 underline">mimamch/wa-gateway</a> v5 (Docker, port 5001). Tautkan nomor & buat API key di dashboard gateway; dokumentasi API interaktif di <code class="font-mono">{host}/docs</code>.</span>
                <span class="mt-1 rounded-xl bg-surface p-2">Pengiriman lewat antrean: jalankan <code class="font-mono">php artisan queue:work</code> di server (QUEUE_CONNECTION=database). Nomor yang tidak terdaftar di WhatsApp langsung ditandai gagal tanpa dicoba ulang.</span>
            </section>
        </div>
    </x-brief.page>

    <x-brief.sheet show="pairing" judul="Scan QR WhatsApp" lebar="lg:max-w-sm">
        {{-- Polling hanya mengecek status; QR tidak diganti otomatis --}}
        <div @if (in_array($statusPairing, ['waiting', 'stale'], true)) wire:poll.3s="pantauPairing" @endif class="flex flex-col items-center gap-3 text-center">
            @if ($statusPairing === 'connected')
                <flux:icon name="check-circle" class="size-14 text-green-600" />
                <p class="font-bold text-green-800">Perangkat sudah terhubung</p>
                <button type="button" wire:click="tutupPairing" class="b-btn-primary min-h-9 px-3 text-xs">Tutup</button>
            @elseif ($qr)
                <p class="text-sm font-semibold text-gold-800">Menunggu scan QR</p>
                {{-- wire:ignore: polling tidak boleh menggambar ulang QR; QR baru → key baru → diganti --}}
                <div wire:key="qr-{{ md5($qr) }}" wire:ignore x-data x-init="window.QRCode.toDataURL(@js($qr), { width: 260, margin: 1 }).then(url => $refs.img.src = url)">
                    <img x-ref="img" alt="QR WhatsApp" class="size-64 rounded-xl border border-line">
                </div>
                <p class="text-xs text-muted">Buka WhatsApp di HP → Perangkat tertaut → Tautkan perangkat, lalu scan QR ini. Status berubah otomatis setelah berhasil.</p>
                <p wire:key="qr-timer-{{ $qrDibuat }}" wire:ignore class="text-[11px] text-muted" x-data="{ sisa: Math.max(0, 60 - (Math.floor(Date.now() / 1000) - {{ $qrDibuat ?? 0 }})) }" x-init="setInterval(() => sisa = Math.max(0, sisa - 1), 1000)">
                    QR tidak akan berganti sendiri.
                    <span x-show="sisa > 0">Sisa waktu scan ± <b x-text="sisa"></b> detik.</span>
                    <span x-show="sisa === 0" class="font-semibold text-red-700">QR mungkin sudah kedaluwarsa — klik <b>Buat QR baru</b>.</span>
                </p>
            @elseif ($statusPairing === 'idle')
                <p class="text-sm font-semibold text-muted">Menghubungi gateway…</p>
            @endif
            @if ($galatPairing)<p class="text-xs font-semibold text-red-700">{{ $galatPairing }}</p>@endif
            @if ($statusPairing !== 'connected')
                <button type="button" wire:click="resetDanMintaQr" wire:loading.attr="disabled" class="b-btn-primary min-h-9 px-3 text-xs">Buat QR baru</button>
                <span wire:loading wire:target="mintaQr,resetDanMintaQr" class="text-[11px] font-semibold text-navy-900">Meminta QR…</span>
            @endif
        </div>
    </x-brief.sheet>
</div>
