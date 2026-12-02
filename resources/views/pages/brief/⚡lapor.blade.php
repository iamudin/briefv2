<?php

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

new #[Title('Lapor Tugas')] class extends Component {
    use WithFileUploads;

    public ?Tugas $tugas = null;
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
            abort_if($tugas->status_inisiatif === 'menunggu', 403, 'Tugas inisiatif belum disetujui atasan.');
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

    #[Computed]
    public function lokasiKerja()
    {
        return LokasiKerja::where('aktif', true)->get(['nama', 'lat', 'lng', 'radius_m']);
    }

    public function updatedBukti(): void
    {
        $this->validate(['bukti.*' => 'file|max:5120|mimes:jpg,jpeg,png,webp,pdf,doc,docx,xls,xlsx'], [], ['bukti.*' => 'bukti']);
    }

    public function hapusBukti(int $i): void
    {
        unset($this->bukti[$i]);
        $this->bukti = array_values($this->bukti);
    }

    public function kirim(?float $lat = null, ?float $lng = null, ?int $akurasi = null): void
    {
        $this->validate([
            'hasil' => 'required|min:5|max:2000',
            'statusHasil' => 'required|in:tuntas,sebagian,kendala',
            'tujuan' => $this->dinasLuar ? 'required|min:5|max:200' : 'nullable',
            'bukti' => 'array|max:5',
            'bukti.*' => 'file|max:5120|mimes:jpg,jpeg,png,webp,pdf,doc,docx,xls,xlsx',
        ], [], ['hasil' => 'hasil pekerjaan', 'tujuan' => 'tujuan dinas luar']);

        $geo = Geo::cek($lat, $lng);
        $laporan = app(TugasService::class)->lapor($this->tugas, auth()->user(), Akses::jabatan(), [
            'status_hasil' => $this->statusHasil, 'hasil' => $this->hasil,
            'lat' => $lat, 'lng' => $lng, 'akurasi_m' => $akurasi,
            'dinas_luar' => $this->dinasLuar, 'tujuan_dinas_luar' => $this->dinasLuar ? $this->tujuan : null,
        ] + $geo);

        foreach ($this->bukti as $file) {
            $path = $file->store('bukti/'.now()->format('Y/m'), 'public');
            $laporan->buktis()->create(['path' => $path, 'nama' => $file->getClientOriginalName(), 'mime' => $file->getMimeType(), 'ukuran' => $file->getSize()]);
        }
        $laporan->update(['jumlah_bukti' => count($this->bukti)]);

        Flux::toast(variant: 'success', text: 'Laporan terkirim '.now()->format('H.i').'.'.(Akses::isPejabat() ? '' : ' Menunggu verifikasi atasan.'));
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
        </x-brief.page>
    @else
        @php
            $tenggat = \App\Support\Jam::pada($tugas->tenggat, $tugas->tanggal);
            $sebelumnya = $tugas->laporans()->with('buktis')->get();
        @endphp
        <x-brief.hero :kicker="'Tenggat '.$tugas->tenggat.' · batas lapor '.\App\Support\Jam::teks('batas_laporan')" :title="$tugas->judul" :back="route('lapor')"
            :badge="now()->gt($tenggat) ? 'Lewat tenggat' : \App\Support\Jam::sisa($tenggat)" :tone="now()->gt($tenggat) ? 'red' : 'gold'" />

        <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start" x-data="briefLokasi()">
            <div class="flex flex-col gap-3 lg:col-span-3 lg:gap-5">
                @foreach ($sebelumnya->where('verifikasi', 'dikembalikan') as $l)
                    <section class="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm">
                        <b class="text-red-700">Dikembalikan {{ $l->diverifikasi_at?->format('d/m H.i') }}:</b> {{ $l->catatan_verifikasi ?? 'Perbaiki dan lengkapi bukti.' }}
                    </section>
                @endforeach

                <section class="b-card flex flex-col gap-3">
                    <div class="flex flex-wrap items-center gap-2 text-xs text-muted">
                        <x-brief.tag :sumber="$tugas->sumber" /> Dari {{ $tugas->pemberiJabatan?->nama ?? 'tupoksi' }} @if ($tugas->output) · output: <b class="text-ink">{{ $tugas->output }}</b> @endif
                    </div>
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

                    <div class="flex flex-col gap-2">
                        <label class="flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-xl border border-dashed border-line-strong text-sm font-bold text-navy-900 hover:bg-navy-50">
                            <flux:icon name="camera" class="size-5" /> Tambah foto atau dokumen bukti
                            <input type="file" wire:model="bukti" multiple class="hidden" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx" capture="environment">
                        </label>
                        <div wire:loading wire:target="bukti" class="text-xs text-muted">Mengunggah…</div>
                        @error('bukti.*')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        @if ($bukti)
                            <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                                @foreach ($bukti as $i => $f)
                                    <div class="relative overflow-hidden rounded-xl border border-line bg-surface">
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
                        <span class="text-[11px] text-muted">Laporan berbukti lebih kuat sebagai bahan realisasi SKP. Maks. 5 berkas, 5 MB per berkas.</span>
                    </div>
                </section>
            </div>

            <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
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

                @if ($sebelumnya->isNotEmpty())
                    <section class="b-card flex flex-col gap-2">
                        <h2 class="b-h2">Laporan sebelumnya</h2>
                        @foreach ($sebelumnya as $l)
                            <div class="border-b border-line pb-2 text-xs last:border-0">
                                <div class="font-semibold">{{ $l->dilaporkan_at->format('d/m H.i') }} · {{ \App\Models\Laporan::HASIL[$l->status_hasil] }} · {{ ucfirst($l->verifikasi) }}</div>
                                <div class="text-muted">{{ $l->hasil }}</div>
                            </div>
                        @endforeach
                    </section>
                @endif
            </div>
        </x-brief.page>
    @endif
</div>
