<?php

use App\Models\DisposisiSurat;
use App\Models\SuratMasuk;
use App\Services\EArsipService;
use App\Support\Akses;
use Flux\Flux;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Detail Surat Masuk')] class extends Component {
    #[Locked]
    public SuratMasuk $surat;

    public string $catatanParaf = '';

    /** @var array<string, bool> kunci opsiPenerima (j{id}/u{id}) => dipilih */
    public array $target = [];

    /** @var array<int, bool> indeks harapan (urutan SuratMasuk::HARAPAN) => dipilih */
    public array $harapan = [];

    /** @var array<int, string> indeks harapan => isian unit/jabatan */
    public array $harapanIsian = [];

    public string $catatanDisposisi = '';

    public string $balasan = '';

    /** @var array<string, bool> */
    public array $terusan = [];

    public string $catatanTerusan = '';

    public function mount(SuratMasuk $surat, EArsipService $svc): void
    {
        abort_unless(EArsipService::bolehLihat(auth()->user(), Akses::jabatan(), $surat), 403);
        $this->surat = $surat;
        $svc->tandaiDibaca(auth()->user(), Akses::jabatan(), $surat);
        $this->balasan = (string) $this->milikSaya()?->balasan;
    }

    private function milikSaya(): ?DisposisiSurat
    {
        return EArsipService::disposisiSaya(auth()->user(), Akses::jabatan(), $this->surat);
    }

    public function paraf(EArsipService $svc): void
    {
        $this->validate(['catatanParaf' => 'nullable|string|max:1000']);
        $svc->paraf(auth()->user(), Akses::jabatan(), $this->surat, $this->catatanParaf ?: null);
        $this->surat->refresh();
        Flux::toast(variant: 'success', text: 'Surat diparaf dan diteruskan ke Kepala Dinas.');
    }

    public function disposisi(EArsipService $svc): void
    {
        $this->validate(['catatanDisposisi' => 'nullable|string|max:2000'], [], ['catatanDisposisi' => 'catatan']);

        $dipilih = collect(SuratMasuk::HARAPAN)->flatten(1)->values()
            ->filter(fn ($item, $i) => $this->harapan[$i] ?? false)
            ->map(fn ($item, $i) => isset($item['prefix']) && trim($this->harapanIsian[$i] ?? '') !== ''
                ? $item['prefix'].trim($this->harapanIsian[$i])
                : $item['text'])
            ->values()->all();

        $svc->disposisi(auth()->user(), Akses::jabatan(), $this->surat, collect($this->target)->filter()->keys()->all(), $dipilih, $this->catatanDisposisi ?: null);
        $this->reset('target', 'harapan', 'harapanIsian', 'catatanDisposisi');
        $this->surat->refresh();
        Flux::toast(variant: 'success', text: 'Disposisi terkirim.');
    }

    public function batalDisposisi(EArsipService $svc): void
    {
        $svc->batalDisposisi(auth()->user(), Akses::jabatan(), $this->surat);
        $this->surat->refresh();
        Flux::toast(text: 'Disposisi dibatalkan, silakan disposisi ulang.');
    }

    public function kirimBalasan(EArsipService $svc): void
    {
        $this->validate(['balasan' => 'required|string|max:2000']);
        $svc->balas(auth()->user(), Akses::jabatan(), $this->milikSaya() ?? abort(403), $this->balasan);
        Flux::toast(variant: 'success', text: 'Balasan terkirim ke pemberi disposisi.');
    }

    public function teruskan(EArsipService $svc): void
    {
        $this->validate(['catatanTerusan' => 'nullable|string|max:2000'], [], ['catatanTerusan' => 'catatan']);
        $svc->teruskan(auth()->user(), Akses::jabatan(), $this->milikSaya() ?? abort(403), collect($this->terusan)->filter()->keys()->all(), $this->catatanTerusan ?: null);
        $this->reset('terusan', 'catatanTerusan');
        Flux::toast(variant: 'success', text: 'Disposisi diteruskan ke bawahan.');
    }

    public function selesai(bool $selesai, EArsipService $svc): void
    {
        $svc->selesai(auth()->user(), Akses::jabatan(), $this->milikSaya() ?? abort(403), $selesai);
        Flux::toast(variant: 'success', text: $selesai ? 'Disposisi ditandai selesai.' : 'Disposisi dibuka kembali.');
    }

    public function hapus(EArsipService $svc): void
    {
        $svc->hapus(auth()->user(), Akses::jabatan(), $this->surat);
        Flux::toast(text: 'Surat dihapus.');
        $this->redirectRoute('arsip.index', navigate: true);
    }

    public function with(): array
    {
        $user = auth()->user();
        $jab = Akses::jabatan();
        $this->surat->load(['operator', 'operatorJabatan', 'verifikatorJabatan.pegawai', 'parafUser', 'disposisiUser', 'kadisJabatan',
            'disposisi.keJabatan.pegawai', 'disposisi.keUser', 'disposisi.dariUser', 'disposisi.dariJabatan', 'disposisi.whatsappPesan', 'whatsappPesan']);
        $mine = $this->milikSaya();
        $isKadis = EArsipService::isKadis($jab);
        $opsi = $isKadis || $mine ? EArsipService::opsiPenerima($jab) : collect();

        return [
            'mine' => $mine,
            'isVerifikator' => EArsipService::isVerifikator($jab, $this->surat),
            'isKadis' => $isKadis,
            'bolehUbah' => EArsipService::bolehUbah($user, $jab, $this->surat),
            'opsi' => $opsi,
            'stafTanpaAkses' => $opsi->isNotEmpty() || $isKadis || $mine ? EArsipService::stafTanpaAkses($jab) : 0,
            'sudahDiteruskan' => $mine ? $mine->children()->get()->map(fn ($c) => $c->ke_user_id ? 'u'.$c->ke_user_id : 'j'.$c->ke_jabatan_id)->all() : [],
            'pohon' => $this->surat->disposisi->groupBy(fn ($d) => $d->parent_id ?? 0),
            'bolehBatal' => $isKadis && $this->surat->disposisi_at && $this->surat->disposisi->whereNotNull('parent_id')->isEmpty(),
        ];
    }
}; ?>

@php $berkas = route('arsip.berkas', $surat); @endphp
<div>
    <x-brief.hero :kicker="'No. Agenda '.$surat->no_agenda" :title="$surat->pengirim" :back="route('arsip.index')">
        <div class="flex flex-wrap gap-1.5">
            <x-brief.status :tone="$surat->sifatTone()">{{ $surat->sifatLabel() }}</x-brief.status>
            <x-brief.status :tone="$surat->tahapTone()">{{ $surat->tahapLabel() }}</x-brief.status>
            @if ($mine)<x-brief.status :tone="$mine->statusTone()">Disposisi Anda: {{ $mine->statusLabel() }}</x-brief.status>@endif
        </div>
    </x-brief.hero>

    <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start">
        {{-- Data & file surat --}}
        <div class="flex flex-col gap-3 lg:col-span-3 lg:gap-5">
            <section class="b-card flex flex-col gap-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="b-h2">Data surat</h2>
                    <div class="flex flex-wrap gap-1.5">
                        @if ($surat->disposisi_at)
                            <a href="{{ route('arsip.cetak', $surat) }}" target="_blank" class="b-btn-outline min-h-9 px-3 text-xs" title="Lembar disposisi + file surat dalam satu PDF"><flux:icon name="printer" class="size-4" /> Cetak disposisi</a>
                            <a href="{{ route('arsip.cetak', $surat) }}?unduh=1" class="b-btn-outline min-h-9 px-3 text-xs" title="Unduh PDF gabungan">PDF</a>
                        @endif
                        @if ($bolehUbah)<a href="{{ route('arsip.edit', $surat) }}" wire:navigate class="b-btn-outline min-h-9 px-3 text-xs"><flux:icon name="pencil-square" class="size-4" /> Ubah</a>@endif
                    </div>
                </div>
                <dl class="grid grid-cols-[110px_1fr] gap-x-3 gap-y-1.5 text-sm">
                    <dt class="text-muted">Surat dari</dt><dd class="font-semibold">{{ $surat->pengirim }}</dd>
                    <dt class="text-muted">Nomor</dt><dd>{{ $surat->nomor_surat }}</dd>
                    <dt class="text-muted">Tgl. surat</dt><dd>{{ $surat->tanggal_surat->translatedFormat('d F Y') }}</dd>
                    <dt class="text-muted">Diterima</dt><dd>{{ $surat->tanggal_terima->translatedFormat('d F Y') }}</dd>
                    <dt class="text-muted">Perihal</dt><dd class="whitespace-pre-line">{{ $surat->perihal }}</dd>
                    <dt class="text-muted">Diinput</dt><dd class="text-xs">{{ $surat->operator?->name }} · {{ $surat->created_at->format('d/m/Y H.i') }}</dd>
                </dl>
                <div class="overflow-hidden rounded-xl border border-line bg-surface">
                    @if ($surat->isPdf())
                        <iframe src="{{ $berkas }}" class="h-[45dvh] w-full lg:h-[70dvh]" title="Pratinjau surat"></iframe>
                    @else
                        <img src="{{ $berkas }}" alt="Pindaian surat" class="mx-auto max-h-[70dvh] object-contain">
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ $berkas }}" target="_blank" class="b-btn-outline min-h-9 px-3 text-xs"><flux:icon name="arrows-pointing-out" class="size-4" /> Layar penuh</a>
                    <a href="{{ $berkas }}?unduh=1" class="b-btn-outline min-h-9 px-3 text-xs"><flux:icon name="arrow-down-tray" class="size-4" /> Unduh {{ str($surat->file_nama)->limit(24) }}</a>
                </div>
                @if ($bolehUbah)
                    <button type="button" wire:click="hapus" wire:confirm="Hapus surat {{ $surat->no_agenda }}? File juga ikut terhapus." class="self-start text-xs font-bold text-red-700 underline">Hapus surat</button>
                @endif
            </section>
        </div>

        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            {{-- Alur surat --}}
            <section class="b-card flex flex-col gap-3">
                <h2 class="b-h2">Alur surat</h2>
                <ol class="flex flex-col gap-2.5 text-xs">
                    <li class="flex gap-2"><span class="mt-0.5 size-2.5 shrink-0 rounded-full bg-green-600"></span>
                        <span><b>Diinput</b> {{ $surat->operator?->name }} ({{ $surat->operatorJabatan?->nama ?? 'Operator Surat' }}) · {{ $surat->created_at->format('d/m H.i') }}</span></li>
                    <li class="flex gap-2"><span @class(['mt-0.5 size-2.5 shrink-0 rounded-full', 'bg-green-600' => $surat->paraf_at, 'bg-gold-500' => ! $surat->paraf_at])></span>
                        <span><b>Paraf</b> {{ $surat->verifikatorJabatan?->nama ?? '—' }} · {{ $surat->paraf_at ? $surat->parafUser?->name.' · '.$surat->paraf_at->format('d/m H.i') : 'menunggu' }}
                            @if ($surat->catatan_paraf)<span class="block text-muted">“{{ $surat->catatan_paraf }}”</span>@endif
                            <span class="mt-0.5 block"><x-brief.wa :pesan="$surat->whatsappUntuk('arsip_paraf')" label="Notifikasi ke pemaraf" /></span></span></li>
                    <li class="flex gap-2"><span @class(['mt-0.5 size-2.5 shrink-0 rounded-full', 'bg-green-600' => $surat->disposisi_at, 'bg-gold-500' => $surat->paraf_at && ! $surat->disposisi_at, 'bg-line-strong' => ! $surat->paraf_at])></span>
                        <span><b>Disposisi Kepala Dinas</b> · {{ $surat->disposisi_at ? $surat->disposisiUser?->name.' · '.$surat->disposisi_at->format('d/m H.i') : 'menunggu' }}
                            <span class="mt-0.5 block"><x-brief.wa :pesan="$surat->whatsappUntuk('arsip_kadis')" label="Notifikasi ke Kadis" /></span></span></li>
                </ol>
                @if ($surat->disposisi_at)
                    <div class="rounded-xl bg-navy-900 p-3 text-white">
                        <div class="b-kicker text-gold-500">Dengan harapan</div>
                        <ul class="mt-1 list-inside list-disc text-sm">
                            @forelse ($surat->harapan ?? [] as $h)<li>{{ $h }}</li>@empty<li>—</li>@endforelse
                        </ul>
                        @if ($surat->catatan_disposisi)<p class="mt-2 text-sm text-navy-100"><b class="text-white">Catatan:</b> {{ $surat->catatan_disposisi }}</p>@endif
                    </div>
                    @include('arsip.pohon', ['parentId' => 0, 'depth' => 0])
                    @if ($bolehBatal)
                        <button type="button" wire:click="batalDisposisi" wire:confirm="Batalkan disposisi ini dan disposisi ulang?" class="b-btn-outline min-h-9 self-start px-3 text-xs">Perbarui disposisi</button>
                    @endif
                    @error('batal')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                @endif
            </section>

            {{-- Paraf atasan operator --}}
            @if ($isVerifikator && ! $surat->paraf_at)
                <section class="b-card flex flex-col gap-2 !border-gold-500">
                    <h2 class="b-h2">Paraf & teruskan ke Kepala Dinas</h2>
                    <textarea wire:model="catatanParaf" rows="2" class="b-input" placeholder="Catatan untuk Kepala Dinas (opsional)"></textarea>
                    @error('paraf')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    <button type="button" wire:click="paraf" class="b-btn-gold">Paraf & teruskan</button>
                </section>
            @endif

            {{-- Disposisi Kepala Dinas --}}
            @if ($isKadis && $surat->paraf_at && ! $surat->disposisi_at)
                <form wire:submit="disposisi" class="b-card flex flex-col gap-3 !border-gold-500">
                    <h2 class="b-h2">Disposisi kepada</h2>
                    <div class="flex flex-col gap-1.5">
                        @foreach ($opsi as $o)
                            <label wire:key="t-{{ $o['key'] }}" class="flex cursor-pointer items-center gap-2.5 rounded-xl border border-line px-3 py-2 text-sm hover:bg-navy-50">
                                <input type="checkbox" wire:model="target.{{ $o['key'] }}" class="size-4 accent-navy-900">
                                <span class="flex min-w-0 flex-col"><span class="font-semibold">{{ $o['nama'] }}</span><span class="text-[11px] text-muted">{{ $o['ket'] }}</span></span>
                            </label>
                        @endforeach
                        @if ($stafTanpaAkses)<p class="text-[11px] text-muted">{{ $stafTanpaAkses }} staf langsung tidak tampil karena belum diberi akses E-Arsip.</p>@endif
                        @error('target')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <h3 class="b-h2">Dengan harapan</h3>
                    @php $idx = 0; @endphp
                    @foreach (\App\Models\SuratMasuk::HARAPAN as $grup => $items)
                        <div>
                            <div class="b-kicker mb-1 text-muted">{{ $grup }}</div>
                            <div class="flex flex-col gap-1">
                                @foreach ($items as $item)
                                    <label class="flex items-start gap-2 text-sm" wire:key="h-{{ $idx }}">
                                        <input type="checkbox" wire:model.live="harapan.{{ $idx }}" class="mt-0.5 size-4 accent-navy-900">
                                        <span class="flex-1">{{ $item['text'] }}{{ isset($item['prefix']) ? ' …' : '' }}
                                            @if (isset($item['prefix']) && ($harapan[$idx] ?? false))
                                                <input type="text" wire:model="harapanIsian.{{ $idx }}" class="b-input mt-1 !py-1.5 text-xs" placeholder="Nama unit / jabatan">
                                            @endif
                                        </span>
                                    </label>
                                    @php $idx++; @endphp
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                    <div><label class="b-label" for="catatanDisposisi">Catatan</label><textarea id="catatanDisposisi" wire:model="catatanDisposisi" rows="3" class="b-input"></textarea></div>
                    <button type="submit" class="b-btn-gold">Kirim disposisi</button>
                </form>
            @endif

            {{-- Tindak lanjut penerima disposisi --}}
            @if ($mine)
                <section class="b-card flex flex-col gap-3 !border-gold-500">
                    <div>
                        <h2 class="b-h2">Disposisi untuk Anda</h2>
                        <p class="text-[11px] text-muted">Dari {{ $mine->dariJabatan?->nama }} ({{ $mine->dariUser?->name }}) · {{ $mine->created_at->format('d/m H.i') }}</p>
                    </div>
                    @if ($mine->parent_id && $mine->catatan)<p class="rounded-xl bg-surface p-2.5 text-sm"><b>Catatan:</b> {{ $mine->catatan }}</p>@endif

                    <form wire:submit="kirimBalasan" class="flex flex-col gap-2">
                        <label class="b-label !mb-0" for="balasan">Balasan / laporan tindak lanjut</label>
                        <textarea id="balasan" wire:model="balasan" rows="2" class="b-input" placeholder="Tulis balasan ke pemberi disposisi"></textarea>
                        @error('balasan')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        <button class="b-btn-navy">{{ $mine->dibalas_at ? 'Perbarui balasan' : 'Kirim balasan' }}</button>
                    </form>

                    @if ($opsi->isNotEmpty() && ! $mine->selesai_at)
                        <form wire:submit="teruskan" class="flex flex-col gap-2 border-t border-line pt-3">
                            <span class="b-label !mb-0">Teruskan ke bawahan</span>
                            @foreach ($opsi as $o)
                                @php $terkirim = in_array($o['key'], $sudahDiteruskan, true); @endphp
                                <label wire:key="f-{{ $o['key'] }}" @class(['flex items-center gap-2.5 rounded-xl border border-line px-3 py-2 text-sm', 'opacity-50' => $terkirim, 'cursor-pointer hover:bg-navy-50' => ! $terkirim])>
                                    <input type="checkbox" wire:model="terusan.{{ $o['key'] }}" class="size-4 accent-navy-900" @disabled($terkirim)>
                                    <span class="flex min-w-0 flex-col"><span class="font-semibold">{{ $o['nama'] }}</span><span class="text-[11px] text-muted">{{ $o['ket'] }}{{ $terkirim ? ' · sudah diteruskan' : '' }}</span></span>
                                </label>
                            @endforeach
                            @if ($stafTanpaAkses)<p class="text-[11px] text-muted">{{ $stafTanpaAkses }} staf langsung tidak tampil karena belum diberi akses E-Arsip.</p>@endif
                            @error('terusan')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                            <textarea wire:model="catatanTerusan" rows="2" class="b-input" placeholder="Catatan / arahan untuk bawahan"></textarea>
                            <button class="b-btn-outline">Teruskan disposisi</button>
                        </form>
                    @endif

                    <div class="border-t border-line pt-3">
                        @if ($mine->selesai_at)
                            <div class="flex items-center justify-between gap-2">
                                <x-brief.status tone="green">Selesai · {{ $mine->selesai_at->format('d/m H.i') }}</x-brief.status>
                                <button type="button" wire:click="selesai(false)" class="text-xs font-bold text-muted underline">Buka kembali</button>
                            </div>
                        @else
                            <button type="button" wire:click="selesai(true)" class="b-btn-primary w-full">Tandai selesai / arsipkan</button>
                        @endif
                    </div>
                </section>
            @endif
        </div>
    </x-brief.page>
</div>
