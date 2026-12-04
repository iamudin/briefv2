<?php

use App\Models\Arahan;
use App\Models\BebasTugas;
use App\Models\Siap;
use App\Models\Tugas;
use App\Support\Akses;
use App\Support\Geo;
use App\Support\Jam;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Hari Ini')] class extends Component {
    public bool $dinasLuar = false;
    public string $tujuan = '';

    #[Computed]
    public function jabatan()
    {
        return Akses::jabatan();
    }

    #[Computed]
    public function siap(): ?Siap
    {
        return Siap::where('user_id', auth()->id())->where('tanggal', today()->toDateString())->with('lokasiKerja')->first();
    }

    /** Bebas tugas (cuti/izin/sakit) yang disetujui untuk hari ini. */
    #[Computed]
    public function bebas(): ?BebasTugas
    {
        return BebasTugas::untuk(auth()->user());
    }

    /** Tugas pertama hari ini yang diinstruksikan / diteruskan atasan (pemicu tombol SIAP). */
    #[Computed]
    public function pemicu(): ?Tugas
    {
        return Siap::tugasPemicu(auth()->user(), $this->jabatan);
    }

    /** Eselon IV & staf: SIAP baru muncul setelah tugas pertama dari atasan. */
    public function bolehSiap(): bool
    {
        return ! $this->bebas && (! Siap::perluTugas($this->jabatan) || $this->pemicu !== null);
    }

    #[Computed]
    public function tugas()
    {
        return Tugas::milik(auth()->user(), $this->jabatan)
            ->where('tanggal', today()->toDateString())
            ->where('status', '!=', 'batal')
            ->where(fn ($q) => $q->whereNull('status_inisiatif')->orWhere('status_inisiatif', '!=', 'ditolak'))
            ->with(['laporanTerakhir', 'pemberiJabatan', 'anak.picUser', 'anak.picJabatan'])
            ->orderByRaw("case status when 'dikembalikan' then 0 when 'baru' then 1 when 'dilaporkan' then 2 when 'dialihkan' then 3 else 4 end")
            ->orderBy('tenggat')->get();
    }

    #[Computed]
    public function arahanAtasan(): ?Arahan
    {
        $atasan = $this->jabatan?->atasan_id;

        return $atasan ? Arahan::where('tanggal', today()->toDateString())->where('pengirim_jabatan_id', $atasan)->with('pengirimJabatan')->first() : null;
    }

    #[Computed]
    public function arahanKadis(): ?Arahan
    {
        return Arahan::where('tanggal', today()->toDateString())->where('tingkat', 'kadis')->first();
    }

    public function konfirmasiSiap(?float $lat = null, ?float $lng = null, ?int $akurasi = null): void
    {
        if ($this->siap) {
            return;
        }
        if (! Jam::hariKerja(now())) {
            Flux::toast(variant: 'warning', text: 'Hari ini bukan hari kerja.');

            return;
        }
        unset($this->pemicu);
        if (! $this->bolehSiap()) {
            Flux::toast(variant: 'warning', text: $this->bebas ? 'Anda sedang bebas tugas hari ini.' : 'Tombol SIAP muncul setelah atasan menginstruksikan atau meneruskan tugas pertama hari ini.');

            return;
        }
        $this->validate(['tujuan' => $this->dinasLuar ? 'required|min:5|max:200' : 'nullable']);
        $geo = Geo::cek($lat, $lng);
        Siap::create([
            'user_id' => auth()->id(),
            'jabatan_id' => $this->jabatan?->id,
            'tanggal' => today()->toDateString(),
            'waktu' => now(),
            'lat' => $lat, 'lng' => $lng, 'akurasi_m' => $akurasi,
            'dinas_luar' => $this->dinasLuar,
            'tujuan_dinas_luar' => $this->dinasLuar ? $this->tujuan : null,
            'terlambat' => now()->gt(Siap::batasUntuk($this->pemicu?->created_at)),
        ] + $geo);
        unset($this->siap);
        Flux::toast(variant: 'success', text: 'SIAP tercatat pukul '.now()->format('H.i').'. Selamat bekerja!');
    }
}; ?>

@php
    $tugas = $this->tugas;
    $aktif = $tugas->filter(fn ($t) => $t->status_inisiatif !== 'menunggu');
    // Tugas yang diteruskan ke bawahan terhitung sudah dikerjakan
    $selesai = $aktif->filter(fn ($t) => in_array($t->status, ['dilaporkan', 'tuntas', 'dialihkan']))->count();
    $pct = $aktif->count() ? round($selesai * 100 / $aktif->count()) : 0;
    $siap = $this->siap;
    $batasSiap = \App\Models\Siap::batasUntuk($this->pemicu?->created_at);
    $bebas = $this->bebas;
    $bolehSiap = $this->bolehSiap();
@endphp

<div>
    <x-brief.hero :kicker="\App\Support\Jam::tanggal()" :title="\App\Support\Jam::salam().', '.\Illuminate\Support\Str::of(auth()->user()->name)->explode(' ')->first()" />

    <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            {{-- SIAP --}}
            @if ($bebas && ! $siap)
                <section class="b-card flex items-start gap-3 border-navy-200 bg-navy-50" data-bebas-tugas>
                    <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-white text-navy-700"><flux:icon name="pause-circle" class="size-6" /></div>
                    <div class="flex flex-col gap-0.5">
                        <span class="text-[15px] font-bold text-navy-900">Anda sedang {{ mb_strtolower($bebas->jenisLabel()) }} · bebas tugas</span>
                        <span class="text-xs text-muted">{{ $bebas->rentangTeks() }}. Hari ini Anda tidak menerima instruksi harian dan tidak dinilai.</span>
                        <a href="{{ route('bebas-tugas') }}" wire:navigate class="mt-1 text-xs font-bold text-navy-700 underline">Lihat pengajuan</a>
                    </div>
                </section>
            @elseif (! $siap && ! $bolehSiap)
                {{-- Menunggu tugas pertama dari atasan; periksa ulang tiap 30 detik --}}
                <section class="b-card flex items-start gap-3 border-gold-200 bg-gold-50/60" wire:poll.30s data-siap-menunggu>
                    <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-white text-gold-700"><flux:icon name="clock" class="size-6" /></div>
                    <div class="flex flex-col gap-0.5">
                        <span class="text-[15px] font-bold text-gold-800">Menunggu tugas dari {{ $this->jabatan?->atasan?->nama ?? 'atasan' }}</span>
                        <span class="text-xs text-muted">Tombol SIAP muncul setelah atasan menginstruksikan atau meneruskan tugas pertama hari ini. Sambil menunggu, kerjakan tugas rutin dari tupoksi Anda.</span>
                    </div>
                </section>
            @else
            <section class="b-card flex flex-col gap-3" x-data="briefLokasi()">
                @if (! $siap)
                    @if ($this->pemicu)
                        <div class="rounded-xl bg-navy-50 px-3 py-2 text-xs text-navy-900">
                            <b>Tugas pertama dari {{ $this->pemicu->pemberiJabatan?->nama ?? 'atasan' }}</b> · {{ $this->pemicu->created_at->format('H.i') }}<br>
                            <span class="text-muted">{{ \Illuminate\Support\Str::limit($this->pemicu->judul, 90) }}</span>
                        </div>
                    @endif
                    <div class="flex items-center gap-2 text-[13px] font-semibold"
                         :class="status === 'gagal' ? 'text-gold-800' : 'text-green-800'">
                        <flux:icon name="map-pin" class="size-[18px]" />
                        <span x-show="status === 'idle'">Lokasi direkam sekali saat menekan SIAP</span>
                        <span x-show="status === 'mencari'" x-cloak>Membaca lokasi…</span>
                        <span x-show="status === 'ok'" x-cloak x-text="'Lokasi terbaca · akurasi ' + akurasi + ' m'"></span>
                        <span x-show="status === 'gagal'" x-cloak x-text="pesan"></span>
                    </div>

                    <label class="flex items-center justify-between gap-3 rounded-xl border border-line px-3 py-2.5 text-sm font-semibold">
                        Dinas luar hari ini
                        <input type="checkbox" wire:model.live="dinasLuar" class="size-5 accent-navy-700">
                    </label>
                    @if ($dinasLuar)
                        <div>
                            <label class="b-label" for="tujuan">Tujuan dinas luar</label>
                            <input id="tujuan" wire:model="tujuan" class="b-input" placeholder="mis. Dinas PUPR – koordinasi rekomendasi teknis">
                            @error('tujuan')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                        </div>
                    @endif

                    <button type="button" class="h-[54px] rounded-[14px] bg-gold-500 text-lg font-extrabold tracking-[3px] text-navy-900 transition hover:brightness-95 disabled:opacity-60"
                        :disabled="status === 'mencari'"
                        @click="let p = await ambil(); $wire.konfirmasiSiap(p?.lat ?? null, p?.lng ?? null, p?.akurasi ?? null)">
                        SIAP
                    </button>
                    <span class="text-[11px] text-muted">
                        Batas SIAP {{ $batasSiap->format('H.i') }} · batas laporan {{ \App\Support\Jam::teks('batas_laporan') }}.
                        @if (now()->gt($batasSiap)) <b class="text-red-700">Sudah lewat batas SIAP ({{ \App\Support\Jam::sisa($batasSiap) }}).</b> @endif
                    </span>
                @else
                    <div class="flex items-center gap-3">
                        <div class="flex size-10 items-center justify-center rounded-xl bg-green-100 text-green-800"><flux:icon name="check" class="size-6" /></div>
                        <div class="flex flex-col gap-0.5">
                            <span class="text-[15px] font-bold text-green-800">Sudah SIAP · {{ $siap->waktu->format('H.i') }}
                                @if ($siap->terlambat)<span class="b-chip ms-1 bg-gold-50 text-gold-800">terlambat</span>@endif
                            </span>
                            <span class="text-xs text-muted">{{ $siap->lokasiTeks() }}</span>
                        </div>
                    </div>
                @endif
            </section>
            @endif

            {{-- Arahan --}}
            <section class="flex flex-col gap-1.5 rounded-2xl bg-navy-900 p-4 text-white lg:p-5">
                @if ($this->arahanAtasan)
                    <span class="b-kicker text-gold-500">Dari {{ $this->arahanAtasan->pengirimJabatan->nama }} · {{ $this->arahanAtasan->dikirim_at->format('H.i') }}</span>
                    <p class="text-[15px] font-medium leading-relaxed">{{ $this->arahanAtasan->isi }}</p>
                @else
                    <span class="b-kicker text-gold-500">Arahan atasan</span>
                    <p class="text-sm text-navy-200">Atasan belum mengirim arahan hari ini. Kerjakan tugas rutin dari tupoksi Anda tanpa menunggu perintah.</p>
                @endif
                @if ($this->arahanKadis)
                    <span class="mt-1 text-xs leading-relaxed text-navy-200"><b class="text-white">Arahan umum Kadis:</b> {{ $this->arahanKadis->isi }}</span>
                @endif
            </section>

            <section class="hidden flex-wrap gap-3 text-[11px] text-muted lg:flex">
                <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-[3px] bg-navy-100"></span>Dari atasan</span>
                <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-[3px] bg-green-100"></span>Tupoksi rutin</span>
                <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-[3px] bg-gold-50"></span>Inisiatif sendiri</span>
                <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-[3px] bg-red-50"></span>Prioritas Kadis</span>
            </section>
        </div>

        {{-- Tugas --}}
        <section class="b-card flex flex-col gap-2.5 lg:col-span-3">
            <div class="flex items-baseline justify-between">
                <h2 class="b-h2">Tugas saya hari ini</h2>
                <span class="text-xs font-bold text-green-800">{{ $selesai }} dari {{ $aktif->count() }} dilaporkan</span>
            </div>
            <x-brief.bar :pct="$pct" />

            @forelse ($tugas as $t)
                @php
                    $done = in_array($t->status, ['dilaporkan', 'tuntas', 'dialihkan']);
                    $menunggu = $t->status_inisiatif === 'menunggu' || $t->status === 'dialihkan';
                    $ke = $t->status === 'dialihkan' ? $t->anak->where('status', '!=', 'batal')->sortByDesc('id')->first() : null;
                @endphp
                <a href="{{ $menunggu ? '#' : route('lapor', $t) }}" @if (! $menunggu) wire:navigate @endif
                   @class(['flex items-center gap-2.5 rounded-xl border px-3 py-2.5 transition',
                           'border-line bg-green-50' => $done, 'border-red-200 bg-red-50/40' => $t->status === 'dikembalikan',
                           'border-line bg-white hover:border-navy-300' => ! $done && $t->status !== 'dikembalikan',
                           'pointer-events-none opacity-70' => $menunggu])>
                    <span @class(['flex size-6 shrink-0 items-center justify-center rounded-[7px] border-2 text-white',
                                  'border-green-600 bg-green-600' => $done, 'border-[#9AA4B2] bg-white' => ! $done])>
                        <flux:icon name="check" variant="micro" class="size-3.5" />
                    </span>
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <span class="text-sm font-semibold leading-snug">{{ $t->judul }}</span>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <x-brief.tag :sumber="$t->sumber" />
                            <span class="text-xs text-muted">Tenggat {{ $t->tenggat }}</span>
                            @if ($t->punyaLampiran())<span class="inline-flex items-center gap-0.5 text-xs font-semibold text-navy-700" title="{{ $t->lampiran_nama }}"><flux:icon name="paper-clip" variant="micro" class="size-3.5" />lampiran</span>@endif
                            @if ($t->dibawa_dari)<x-brief.status tone="gold">terbawa dari {{ $t->dibawa_dari->format('d/m') }}</x-brief.status>@endif
                            @if ($t->status === 'dialihkan')<x-brief.status tone="navy">Diteruskan ke {{ $ke ? $ke->picNama() : 'bawahan' }}{{ $t->selesai_at ? ' · '.$t->selesai_at->format('H.i') : '' }}</x-brief.status>
                            @elseif ($menunggu)<x-brief.status tone="gold">Menunggu persetujuan atasan</x-brief.status>
                            @elseif ($t->status === 'dikembalikan')<x-brief.status tone="red">Dikembalikan · perbaiki laporan</x-brief.status>
                            @elseif ($t->status === 'dilaporkan')<x-brief.status tone="navy">{{ $t->laporanTerakhir?->asal_laporan_id ? 'Laporan bawahan diteruskan · ' : '' }}Menunggu verifikasi</x-brief.status>
                            @elseif ($t->status === 'tuntas')<x-brief.status tone="green">Tuntas</x-brief.status>@endif
                        </div>
                    </div>
                    @unless ($menunggu)<flux:icon name="chevron-right" class="size-4 text-muted" />@endunless
                </a>
            @empty
                <x-brief.kosong icon="clipboard-document" judul="Belum ada tugas hari ini">
                    Pilih tugas dari tupoksi Anda atau ajukan tugas inisiatif. Tugas rutin terbit otomatis pukul {{ \App\Support\Jam::teks('terbit_rutin') }} setelah setup atasan disetujui.
                </x-brief.kosong>
            @endforelse

            <div class="grid grid-cols-2 gap-2 pt-1">
                <a href="{{ route('tupoksi') }}" wire:navigate class="b-btn-outline">+ Dari tupoksi saya</a>
                <a href="{{ route('lapor') }}" wire:navigate class="b-btn-primary">Lapor tugas</a>
            </div>
        </section>
    </x-brief.page>
</div>
