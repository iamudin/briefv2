<?php

use App\Models\Laporan;
use App\Models\LokasiKerja;
use App\Models\Tugas;
use App\Services\TugasService;
use App\Support\Akses;
use App\Support\Geo;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Lapor tugas. Setelah dikirim, pelapor tetap melihat laporan & buktinya, dan dapat merevisinya
 * (hasil, status, bukti) selama belum diverifikasi; setelah diverifikasi laporan terkunci.
 */
new #[Title('Lapor Tugas')] class extends Component {
    use WithFileUploads;

    public const MIMES = 'jpg,jpeg,png,webp,pdf,doc,docx,xls,xlsx';

    public ?Tugas $tugas = null;
    /** Mode revisi laporan yang menunggu verifikasi. */
    public bool $revisi = false;
    /** Id bukti lama yang ditandai untuk dihapus saat revisi disimpan. */
    public array $hapusBuktiLama = [];
    public string $hasil = '';
    public string $statusHasil = 'tuntas';
    public bool $dinasLuar = false;
    public string $tujuan = '';
    public array $bukti = [];

    public function mount(?Tugas $tugas = null): void
    {
        if ($tugas?->exists) {
            $jab = Akses::jabatan();
            $milik = $tugas->pic_user_id ? $tugas->pic_user_id === auth()->id() : ($jab && $tugas->pic_jabatan_id === $jab->id);
            abort_unless($milik, 403);
            abort_if($tugas->status === 'dialihkan', 403, 'Tugas ini sudah diteruskan ke bawahan. Laporannya diteruskan ke atasan lewat Verifikasi Laporan.');
            $this->tugas = $tugas;
        } else {
            $this->tugas = null;
        }
    }

    #[Computed]
    public function daftar()
    {
        return Tugas::milik(auth()->user(), Akses::jabatan())->where('tanggal', today()->toDateString())->aktif()
            ->whereIn('status', ['baru', 'dikembalikan'])->orderBy('tenggat')->get();
    }

    /** Tugas hari ini yang laporannya menunggu verifikasi (masih dapat direvisi). */
    #[Computed]
    public function menungguVerifikasi()
    {
        return Tugas::milik(auth()->user(), Akses::jabatan())->where('tanggal', '>=', today()->subDays(6)->toDateString())
            ->where('status', 'dilaporkan')->whereHas('laporans', fn ($q) => $q->where('verifikasi', 'menunggu')->whereNull('asal_laporan_id'))
            ->with(['laporanTerakhir' => fn ($q) => $q->withCount('buktis')])->orderByDesc('tanggal')->orderBy('tenggat')->get();
    }

    /** Laporan atas tugas ini yang sedang menunggu verifikasi. */
    #[Computed]
    public function laporanMenunggu(): ?Laporan
    {
        return $this->tugas?->laporans()->where('verifikasi', 'menunggu')->with('buktis', 'tujuanJabatan', 'lokasiKerja', 'asal.jabatan')->first();
    }

    #[Computed]
    public function bolehRevisi(): bool
    {
        return (bool) $this->laporanMenunggu?->bolehDirevisi(auth()->user(), Akses::jabatan());
    }

    public function mulaiRevisi(): void
    {
        abort_unless($this->bolehRevisi, 422, 'Laporan sudah diverifikasi sehingga tidak dapat direvisi.');
        $l = $this->laporanMenunggu;
        $this->hasil = $l->hasil;
        $this->statusHasil = $l->status_hasil;
        $this->reset('bukti', 'hapusBuktiLama');
        $this->resetErrorBag();
        $this->revisi = true;
    }

    public function batalRevisi(): void
    {
        $this->reset('revisi', 'bukti', 'hapusBuktiLama', 'hasil');
        $this->statusHasil = 'tuntas';
        $this->resetErrorBag();
    }

    public function tandaiHapusBukti(int $id): void
    {
        $this->hapusBuktiLama = in_array($id, $this->hapusBuktiLama, true)
            ? array_values(array_diff($this->hapusBuktiLama, [$id]))
            : [...$this->hapusBuktiLama, $id];
    }

    public function simpanRevisi(): void
    {
        unset($this->laporanMenunggu, $this->bolehRevisi);
        if (! $this->bolehRevisi) {
            $this->batalRevisi();
            Flux::toast(variant: 'warning', text: 'Laporan sudah diverifikasi sehingga tidak dapat direvisi lagi.');

            return;
        }
        $l = $this->laporanMenunggu;
        $sisa = $l->buktis->whereNotIn('id', $this->hapusBuktiLama)->count();
        $this->validate([
            'hasil' => 'required|min:5|max:2000',
            'statusHasil' => 'required|in:tuntas,sebagian,kendala',
            'bukti' => 'array|max:'.max(0, TugasService::MAKS_BUKTI - $sisa),
            'bukti.*' => 'file|max:5120|mimes:'.self::MIMES,
        ], ['bukti.max' => 'Total bukti maksimal '.TugasService::MAKS_BUKTI.' berkas. Hapus bukti lama atau kurangi berkas baru.'], ['hasil' => 'hasil pekerjaan']);

        app(TugasService::class)->revisiLaporan($l, auth()->user(), Akses::jabatan(), ['hasil' => $this->hasil, 'status_hasil' => $this->statusHasil], $this->hapusBuktiLama, $this->bukti);
        $this->batalRevisi();
        unset($this->laporanMenunggu, $this->bolehRevisi);
        Flux::toast(variant: 'success', text: 'Revisi laporan tersimpan '.now()->format('H.i').'. Masih menunggu verifikasi atasan.');
    }

    #[Computed]
    public function lokasiKerja()
    {
        return LokasiKerja::where('aktif', true)->get(['nama', 'lat', 'lng', 'radius_m']);
    }

    public function updatedBukti(): void
    {
        $this->validate(['bukti.*' => 'file|max:5120|mimes:'.self::MIMES], [], ['bukti.*' => 'bukti']);
    }

    public function hapusBukti(int $i): void
    {
        unset($this->bukti[$i]);
        $this->bukti = array_values($this->bukti);
    }

    public function kirim(?float $lat = null, ?float $lng = null, ?int $akurasi = null): void
    {
        if ($this->laporanMenunggu || $this->tugas->status === 'tuntas') {
            // Cegah laporan ganda: laporan yang menunggu verifikasi direvisi, bukan dikirim ulang
            Flux::toast(variant: 'warning', text: $this->tugas->status === 'tuntas' ? 'Tugas ini sudah tuntas.' : 'Laporan Anda masih menunggu verifikasi. Gunakan Revisi laporan untuk mengubahnya.');

            return;
        }
        if ($this->tugas->inisiatifLewat()) {
            Flux::toast(variant: 'warning', text: 'Tugas inisiatif hanya dapat dilaporkan pada hari dibuat.');

            return;
        }
        $this->validate([
            'hasil' => 'required|min:5|max:2000',
            'statusHasil' => 'required|in:tuntas,sebagian,kendala',
            'tujuan' => $this->dinasLuar ? 'required|min:5|max:200' : 'nullable',
            'bukti' => 'array|max:5',
            'bukti.*' => 'file|max:5120|mimes:'.self::MIMES,
        ], [], ['hasil' => 'hasil pekerjaan', 'tujuan' => 'tujuan dinas luar']);

        $geo = Geo::cek($lat, $lng);
        $laporan = app(TugasService::class)->lapor($this->tugas, auth()->user(), Akses::jabatan(), [
            'status_hasil' => $this->statusHasil, 'hasil' => $this->hasil,
            'lat' => $lat, 'lng' => $lng, 'akurasi_m' => $akurasi,
            'dinas_luar' => $this->dinasLuar, 'tujuan_dinas_luar' => $this->dinasLuar ? $this->tujuan : null,
        ] + $geo);

        app(TugasService::class)->simpanBukti($laporan, $this->bukti);

        Flux::toast(variant: 'success', text: 'Laporan terkirim '.now()->format('H.i').'.'.($laporan->verifikasi === 'menunggu' ? ' Menunggu verifikasi atasan.' : ''));
        $this->redirectRoute('hari-ini', navigate: true);
    }
}; ?>

<div>
    @if (! $tugas)
        <x-brief.hero kicker="Pilih tugas yang akan dilaporkan" title="Lapor Tugas" :back="route('hari-ini')" />
        <x-brief.page class="lg:max-w-3xl">
            <section class="b-card flex flex-col gap-2.5">
                @forelse ($this->daftar as $t)
                    <a href="{{ route('lapor', $t) }}" wire:navigate class="flex items-center gap-3 rounded-xl border border-line px-3 py-2.5 hover:border-navy-300">
                        <div class="flex min-w-0 flex-1 flex-col gap-1">
                            <span class="text-sm font-semibold">{{ $t->judul }}</span>
                            <div class="flex flex-wrap items-center gap-1.5"><x-brief.tag :sumber="$t->sumber" /><span class="text-xs text-muted">Tenggat {{ $t->tenggat }}</span>
                                @if ($t->status === 'dikembalikan')<x-brief.status tone="red">Dikembalikan</x-brief.status>@endif</div>
                        </div>
                        <flux:icon name="chevron-right" class="size-4 text-muted" />
                    </a>
                @empty
                    <x-brief.kosong icon="check-circle" judul="Semua tugas sudah dilaporkan">Tambahkan tugas dari tupoksi bila masih ada waktu kerja.</x-brief.kosong>
                @endforelse
            </section>

            @if ($this->menungguVerifikasi->isNotEmpty())
                <section class="b-card flex flex-col gap-2.5" data-menunggu-verifikasi>
                    <div><h2 class="b-h2">Menunggu verifikasi</h2><span class="b-sub">Laporan dan buktinya masih dapat dilihat dan direvisi sampai diverifikasi atasan.</span></div>
                    @foreach ($this->menungguVerifikasi as $t)
                        <a href="{{ route('lapor', $t) }}" wire:navigate class="flex items-center gap-3 rounded-xl border border-line px-3 py-2.5 hover:border-navy-300">
                            <div class="flex min-w-0 flex-1 flex-col gap-1">
                                <span class="text-sm font-semibold">{{ $t->judul }}</span>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <x-brief.status tone="navy">Menunggu verifikasi</x-brief.status>
                                    <span class="text-xs text-muted">dilaporkan {{ $t->laporanTerakhir?->dilaporkan_at?->format($t->tanggal->isToday() ? 'H.i' : 'd/m H.i') }} · {{ $t->laporanTerakhir?->buktis_count ?: 'tanpa' }} bukti</span>
                                </div>
                            </div>
                            <span class="shrink-0 text-xs font-bold text-navy-700">Lihat / revisi</span>
                        </a>
                    @endforeach
                </section>
            @endif
        </x-brief.page>
    @else
        @php
            $tenggat = \App\Support\Jam::pada($tugas->tenggat, $tugas->tanggal);
            $menunggu = $this->laporanMenunggu;
            $tuntas = $tugas->status === 'tuntas';
            $sebelumnya = $tugas->laporans()->with('buktis')->get()->reject(fn ($l) => $menunggu && $l->id === $menunggu->id);
            $lewat = ! $menunggu && ! $tuntas && $tugas->inisiatifLewat(); // inisiatif hanya berlaku pada hari dibuat
            $formBaru = ! $menunggu && ! $tuntas && ! $lewat;
            $sisaBukti = $revisi ? max(0, \App\Services\TugasService::MAKS_BUKTI - $menunggu->buktis->whereNotIn('id', $hapusBuktiLama)->count()) : \App\Services\TugasService::MAKS_BUKTI;
        @endphp
        <x-brief.hero :kicker="'Tenggat '.$tugas->tenggat.' · batas lapor '.\App\Support\Jam::batasLaporan(\App\Support\Akses::jabatan())->format('H.i')" :title="$tugas->judul" :back="route('lapor')"
            :badge="$lewat ? 'Sudah lewat' : ($tuntas ? 'Tuntas ✓' : ($menunggu ? ($revisi ? 'Revisi laporan' : 'Menunggu verifikasi') : (now()->gt($tenggat) ? 'Lewat tenggat' : \App\Support\Jam::sisa($tenggat))))"
            :tone="$lewat ? 'red' : ($tuntas ? 'green' : ($menunggu ? 'navy' : (now()->gt($tenggat) ? 'red' : 'gold')))" />

        <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start" x-data="briefLokasi()">
            <div class="flex flex-col gap-3 lg:col-span-3 lg:gap-5">
                @if ($tugas->status === 'dikembalikan')
                    @foreach ($sebelumnya->where('verifikasi', 'dikembalikan')->take(1) as $l)
                        <section class="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm">
                            <b class="text-red-700">Dikembalikan {{ $l->diverifikasi_at?->format('d/m H.i') }}:</b> {{ $l->catatan_verifikasi ?? 'Perbaiki dan lengkapi bukti.' }}
                        </section>
                    @endforeach
                @endif

                @if ($tugas->punyaLampiran() && ! $formBaru && ! $revisi)
                    <a href="{{ route('tugas.lampiran', $tugas) }}" target="_blank" class="flex items-center gap-2 rounded-xl border border-navy-100 bg-navy-50 px-3 py-2.5 text-[13px] font-semibold text-navy-900 hover:border-navy-300" data-lampiran-tugas>
                        <flux:icon name="paper-clip" class="size-4 shrink-0" />
                        <span class="min-w-0 truncate">Lampiran dari atasan: {{ $tugas->lampiran_nama }}</span>
                        <flux:icon name="arrow-top-right-on-square" variant="micro" class="ms-auto size-4 shrink-0 text-muted" />
                    </a>
                @endif

                @if ($lewat)
                    <x-brief.kosong icon="clock" judul="Tugas inisiatif ini sudah lewat" data-inisiatif-lewat>Tugas inisiatif hanya dapat dilaporkan pada hari dibuat ({{ $tugas->tanggal->translatedFormat('j F Y') }}). Bila masih dikerjakan, tambahkan lagi sebagai inisiatif hari ini di Tupoksi Saya.</x-brief.kosong>
                @elseif (($menunggu && ! $revisi) || ($tuntas && ! $menunggu))
                    {{-- Laporan yang sudah dikirim: tetap dapat dilihat beserta buktinya --}}
                    @php
                        $lap = $menunggu ?? $tugas->laporans()->where('verifikasi', 'diterima')->with('buktis', 'verifikatorUser', 'lokasiKerja')->first();
                    @endphp
                    @if ($lap)
                        <section class="b-card flex flex-col gap-3" data-laporan-saya="{{ $lap->id }}">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h2 class="b-h2">{{ $menunggu ? 'Laporan Anda' : 'Laporan diterima' }}</h2>
                                @if ($menunggu)
                                    <x-brief.status tone="navy">Menunggu verifikasi{{ $lap->tujuanJabatan ? ' · '.$lap->tujuanJabatan->nama : '' }}</x-brief.status>
                                @else
                                    <x-brief.status tone="green">Diterima {{ $lap->diverifikasi_at?->format('d/m H.i') }}</x-brief.status>
                                @endif
                            </div>
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted">
                                <span class="b-chip bg-navy-50 text-navy-900">{{ \App\Models\Laporan::HASIL[$lap->status_hasil] }}</span>
                                <span>Dilaporkan {{ $lap->dilaporkan_at->format('d/m H.i') }}</span>
                                @if ($lap->direvisi_at)<span>· direvisi {{ $lap->direvisi_at->format('d/m H.i') }}{{ $lap->jumlah_revisi > 1 ? ' ('.$lap->jumlah_revisi.'×)' : '' }}</span>@endif
                                <span>· {{ $lap->lokasiTeks() }}</span>
                            </div>
                            @if ($lap->asal_laporan_id)
                                <span class="rounded-lg bg-navy-50 px-3 py-2 text-xs text-navy-900">Laporan bawahan yang Anda teruskan{{ $lap->asal?->jabatan ? ' dari '.$lap->asal->jabatan->nama : '' }}. Untuk mengubahnya, teruskan ulang setelah dikembalikan.</span>
                            @endif
                            <p class="whitespace-pre-line rounded-lg bg-surface px-3 py-2 text-[13px]">{{ $lap->hasil }}</p>
                            <div class="flex flex-col gap-1.5">
                                <span class="text-xs font-bold text-muted">Bukti ({{ $lap->buktis->count() }})</span>
                                @if ($lap->buktis->isNotEmpty())
                                    <x-brief.bukti :buktis="$lap->buktis" ukuran="size-20" />
                                @else
                                    <span class="text-xs text-muted">Tanpa bukti.</span>
                                @endif
                            </div>
                            @if (! $menunggu && $lap->catatan_verifikasi)<span class="text-xs text-muted">Catatan atasan: {{ $lap->catatan_verifikasi }}</span>@endif
                            @if ($menunggu && $this->bolehRevisi)
                                <button type="button" wire:click="mulaiRevisi" class="b-btn-outline border-navy-900" data-revisi>
                                    <flux:icon name="pencil-square" class="size-4" /> Revisi laporan & bukti
                                </button>
                                <span class="text-[11px] text-muted">Revisi dapat dilakukan sampai laporan diverifikasi atasan.</span>
                            @endif
                        </section>
                    @endif
                @else
                    <section class="b-card flex flex-col gap-3">
                        @if ($revisi)
                            <div class="flex items-center justify-between gap-2">
                                <h2 class="b-h2">Revisi laporan</h2>
                                <span class="text-xs text-muted">dilaporkan {{ $menunggu->dilaporkan_at->format('d/m H.i') }}</span>
                            </div>
                        @endif
                        <div class="flex flex-wrap items-center gap-2 text-xs text-muted">
                            <x-brief.tag :sumber="$tugas->sumber" /> Dari {{ $tugas->pemberiJabatan?->nama ?? 'tupoksi' }} @if ($tugas->output) · output: <b class="text-ink">{{ $tugas->output }}</b> @endif
                        </div>
                        @if ($tugas->punyaLampiran())
                            <a href="{{ route('tugas.lampiran', $tugas) }}" target="_blank" class="flex items-center gap-2 rounded-xl border border-navy-100 bg-navy-50 px-3 py-2.5 text-[13px] font-semibold text-navy-900 hover:border-navy-300" data-lampiran-tugas>
                                <flux:icon name="paper-clip" class="size-4 shrink-0" />
                                <span class="min-w-0 truncate">Lampiran dari atasan: {{ $tugas->lampiran_nama }}</span>
                                <flux:icon name="arrow-top-right-on-square" variant="micro" class="ms-auto size-4 shrink-0 text-muted" />
                            </a>
                        @endif
                        <div>
                            <label class="b-label" for="hasil">Hasil pekerjaan</label>
                            <textarea id="hasil" wire:model="hasil" rows="4" class="b-input" placeholder="Tuliskan hasil kerja secara singkat dan terukur, mis. 2 izin terbit, 1 berkas menunggu rekomendasi teknis."></textarea>
                            @error('hasil')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @foreach (\App\Models\Laporan::HASIL as $k => $v)
                                <button type="button" wire:click="$set('statusHasil', '{{ $k }}')" @class(['b-pill', 'b-pill-on' => $statusHasil === $k, 'b-pill-off' => $statusHasil !== $k])>{{ $v }}</button>
                            @endforeach
                        </div>

                        @if ($revisi && $menunggu->buktis->isNotEmpty())
                            {{-- Bukti yang sudah diunggah: tetap dapat dibuka, tandai untuk dihapus --}}
                            <div class="flex flex-col gap-2" data-bukti-lama>
                                <span class="b-label !mb-0">Bukti yang sudah diunggah</span>
                                <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                                    @foreach ($menunggu->buktis as $b)
                                        @php $dihapus = in_array($b->id, $hapusBuktiLama, true); @endphp
                                        <div @class(['relative overflow-hidden rounded-xl border bg-surface', 'border-line' => ! $dihapus, 'border-red-300' => $dihapus]) wire:key="bl-{{ $b->id }}">
                                            <a href="{{ $b->url() }}" target="_blank" @class(['block', 'opacity-35' => $dihapus])>
                                                @if ($b->isGambar())
                                                    <img src="{{ $b->url() }}" class="aspect-square w-full object-cover" alt="Bukti {{ $b->nama }}">
                                                @else
                                                    <div class="flex aspect-square items-center justify-center p-2 text-center text-[11px] font-semibold">{{ $b->nama }}</div>
                                                @endif
                                            </a>
                                            <button type="button" wire:click="tandaiHapusBukti({{ $b->id }})" data-hapus-bukti="{{ $b->id }}"
                                                @class(['absolute inset-x-1 bottom-1 rounded-lg px-1 py-0.5 text-[11px] font-bold', 'bg-white/90 text-red-700' => ! $dihapus, 'bg-red-700 text-white' => $dihapus])>
                                                {{ $dihapus ? 'Batal hapus' : 'Hapus' }}
                                            </button>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        <div class="flex flex-col gap-2">
                            @if ($sisaBukti > 0)
                                <label class="flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-xl border border-dashed border-line-strong text-sm font-bold text-navy-900 hover:bg-navy-50">
                                    <flux:icon name="camera" class="size-5" /> {{ $revisi ? 'Tambah bukti baru' : 'Tambah foto atau dokumen bukti' }}
                                    <input type="file" wire:model="bukti" multiple class="hidden" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx" capture="environment">
                                </label>
                            @endif
                            <div wire:loading wire:target="bukti" class="text-xs text-muted">Mengunggah…</div>
                            @error('bukti')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                            @error('bukti.*')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                            @if ($bukti)
                                <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                                    @foreach ($bukti as $i => $f)
                                        <div class="relative overflow-hidden rounded-xl border border-green-200 bg-surface">
                                            @if (str_starts_with($f->getMimeType(), 'image/'))
                                                <img src="{{ $f->temporaryUrl() }}" class="aspect-square w-full object-cover" alt="">
                                            @else
                                                <div class="flex aspect-square items-center justify-center p-2 text-center text-[11px] font-semibold">{{ $f->getClientOriginalName() }}</div>
                                            @endif
                                            <button type="button" wire:click="hapusBukti({{ $i }})" class="absolute top-1 right-1 rounded-full bg-white/90 p-0.5" aria-label="Hapus"><flux:icon name="x-mark" variant="micro" class="size-4" /></button>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                            <span class="text-[11px] text-muted">Laporan berbukti lebih kuat sebagai bahan realisasi SKP. Maks. {{ \App\Services\TugasService::MAKS_BUKTI }} berkas, 5 MB per berkas{{ $revisi ? ' · sisa '.$sisaBukti.' slot' : '' }}.</span>
                        </div>
                    </section>
                @endif
            </div>

            <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
                @if ($formBaru)
                    <section class="b-card flex flex-col gap-2.5">
                        <div class="flex items-center justify-between">
                            <h2 class="b-h2">Lokasi saat melapor</h2>
                            <label class="flex items-center gap-2 text-xs font-semibold">Dinas luar <input type="checkbox" wire:model.live="dinasLuar" class="size-5 accent-navy-700"></label>
                        </div>
                        <div wire:ignore x-data="{ peta: null, lokasi: @js($this->lokasiKerja) }"
                             x-init="$nextTick(() => {
                                peta = L.map($refs.peta, { zoomControl: false, attributionControl: false }).setView([lokasi[0]?.lat ?? 1.4730, lokasi[0]?.lng ?? 102.1170], 15);
                                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(peta);
                                lokasi.forEach(l => L.circle([l.lat, l.lng], { radius: l.radius_m, color: '#147346', weight: 1, fillOpacity: .12 }).addTo(peta).bindTooltip(l.nama));
                                $watch('status', v => { if (v === 'ok') { L.circleMarker([lat, lng], { radius: 7, color: '#fff', weight: 2, fillColor: '#1A4272', fillOpacity: 1 }).addTo(peta); peta.setView([lat, lng], 16); } });
                             })">
                            <div x-ref="peta" class="h-44 overflow-hidden rounded-xl border border-line bg-[#EEF1F4]"></div>
                        </div>
                        <button type="button" class="b-btn-outline min-h-9 text-xs" @click="ambil()" x-show="status !== 'ok'">
                            <flux:icon name="map-pin" class="size-4" /> <span x-text="status === 'mencari' ? 'Membaca lokasi…' : 'Baca lokasi saya'"></span>
                        </button>
                        <span class="rounded-[10px] px-3 py-2 text-xs font-semibold" :class="status === 'gagal' ? 'bg-gold-50 text-gold-800' : 'bg-green-100 text-green-800'"
                              x-text="status === 'ok' ? 'Lokasi terbaca · akurasi ' + akurasi + ' m' : (status === 'gagal' ? pesan : 'Lokasi direkam sekali saat menekan Kirim Laporan.')"></span>
                        @if ($dinasLuar)
                            <div>
                                <label class="b-label" for="tujuan">Tujuan dinas luar</label>
                                <input id="tujuan" wire:model="tujuan" class="b-input" placeholder="mis. Dinas PUPR – koordinasi rekomendasi teknis">
                                @error('tujuan')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                                <p class="mt-1 text-[11px] text-muted">Tercatat sebagai tugas lapangan, bukan pelanggaran.</p>
                            </div>
                        @endif
                        <span class="text-[11px] text-muted">Lokasi hanya direkam saat SIAP dan saat melapor, pada jam kerja. Tidak ada pelacakan terus-menerus.</span>
                    </section>

                    <button type="button" class="b-btn-primary h-[52px] w-full text-base" wire:loading.attr="disabled" wire:target="kirim,bukti"
                        @click="let p = (status === 'ok') ? { lat, lng, akurasi } : await ambil(); $wire.kirim(p?.lat ?? null, p?.lng ?? null, p?.akurasi ?? null)">
                        <span wire:loading.remove wire:target="kirim">Kirim Laporan</span><span wire:loading wire:target="kirim">Mengirim…</span>
                    </button>
                @elseif ($revisi)
                    <section class="b-card flex flex-col gap-2.5">
                        <h2 class="b-h2">Simpan revisi</h2>
                        <span class="text-xs text-muted">Lokasi & jam lapor awal tetap tercatat: {{ $menunggu->lokasiTeks() }}, {{ $menunggu->dilaporkan_at->format('d/m H.i') }}. Atasan melihat tanda "direvisi".</span>
                        @if ($hapusBuktiLama)<span class="text-xs font-semibold text-red-700">{{ count($hapusBuktiLama) }} bukti lama akan dihapus.</span>@endif
                        <button type="button" wire:click="simpanRevisi" wire:loading.attr="disabled" wire:target="simpanRevisi,bukti" class="b-btn-primary h-[50px] text-base">
                            <span wire:loading.remove wire:target="simpanRevisi">Simpan revisi</span><span wire:loading wire:target="simpanRevisi">Menyimpan…</span>
                        </button>
                        <button type="button" wire:click="batalRevisi" class="b-btn-outline">Batal</button>
                    </section>
                @endif

                @if ($sebelumnya->isNotEmpty())
                    <section class="b-card flex flex-col gap-2">
                        <h2 class="b-h2">Laporan sebelumnya</h2>
                        @foreach ($sebelumnya as $l)
                            <div class="flex flex-col gap-1.5 border-b border-line pb-2 text-xs last:border-0">
                                <div class="font-semibold">{{ $l->dilaporkan_at->format('d/m H.i') }} · {{ \App\Models\Laporan::HASIL[$l->status_hasil] }} · {{ ucfirst($l->verifikasi) }}</div>
                                <div class="text-muted">{{ $l->hasil }}</div>
                                @if ($l->catatan_verifikasi)<div class="text-muted">Catatan atasan: {{ $l->catatan_verifikasi }}</div>@endif
                                <x-brief.bukti :buktis="$l->buktis" ukuran="size-12" />
                            </div>
                        @endforeach
                    </section>
                @endif
            </div>
        </x-brief.page>
    @endif
</div>
