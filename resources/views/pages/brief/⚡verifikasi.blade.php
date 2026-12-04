<?php

use App\Models\BebasTugas;
use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\Tugas;
use App\Services\TugasService;
use App\Support\Akses;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Verifikasi laporan berjenjang untuk Kepala Dinas, Eselon III / JF Madya, dan Eselon IV / Ketua Tim.
 * Laporan masuk = laporan yang ditujukan ke jabatan saya (tujuan_jabatan_id: pemberi tugas / atasan
 * langsung), melekat pada jabatan sehingga terlihat Plh / pejabat pengganti. Laporan yang sudah
 * diterima dapat diteruskan ke atasan s.d. Kepala Dinas; meneruskan terhitung mengerjakan.
 */
new #[Title('Verifikasi Laporan')] class extends Component {
    public const DENGAN_RANTAI = ['picUser', 'picJabatan.pegawai', 'picJabatan.plh', 'laporanTerakhir',
        'anak.picUser', 'anak.picJabatan.pegawai', 'anak.laporanTerakhir',
        'anak.anak.picUser', 'anak.anak.picJabatan.pegawai', 'anak.anak.laporanTerakhir',
        'anak.anak.anak.picUser', 'anak.anak.anak.laporanTerakhir'];

    public array $catatan = [];
    public array $pengantar = [];
    public string $filter = 'menunggu';

    #[Computed]
    public function jabatan()
    {
        return Akses::jabatan();
    }

    #[Computed]
    public function staf()
    {
        return $this->jabatan->stafLangsung();
    }

    #[Computed]
    public function pejabat()
    {
        return $this->jabatan->pejabatBawahan()->load('pegawai', 'plh');
    }

    /** Laporan yang ditujukan ke jabatan saya untuk diverifikasi. */
    protected function lingkupLaporan($q)
    {
        return $q->where('tujuan_jabatan_id', $this->jabatan->id);
    }

    /** Laporan diterima yang dapat diteruskan ke atasan (Kepala Dinas adalah jenjang akhir). */
    protected function siapDiteruskan($q)
    {
        return $this->lingkupLaporan($q)->where('verifikasi', 'diterima')->where('tanggal', '>=', today()->subDays(6)->toDateString())
            ->whereDoesntHave('penerusan', fn ($p) => $p->where('verifikasi', '!=', 'dikembalikan'));
    }

    #[Computed]
    public function bolehTeruskan(): bool
    {
        return $this->jabatan->atasan_id !== null;
    }

    /** Laporan atas tugas turunan dari tugas jabatan saya (tugas dari atasan yang saya teruskan) — perlu dikembalikan ke atas. */
    protected function dariAtasan($q)
    {
        return $q->whereHas('tugas.induk', fn ($i) => $i->whereNull('pic_user_id')->where('pic_jabatan_id', $this->jabatan->id));
    }

    /** Jumlah laporan yang perlu diteruskan ke atasan (tugas dari atasan); laporan lain boleh diteruskan bila perlu. */
    #[Computed]
    public function jumlahTeruskan(): int
    {
        return $this->bolehTeruskan ? $this->dariAtasan($this->siapDiteruskan(Laporan::query()))->count() : 0;
    }

    /** Batasi query Tugas ke anggota tim saya. */
    protected function lingkupTugas($q)
    {
        return $q->where(fn ($w) => $w->whereIn('pic_user_id', $this->staf->pluck('id'))
            ->orWhere(fn ($p) => $p->whereNull('pic_user_id')->whereIn('pic_jabatan_id', $this->pejabat->pluck('id'))));
    }

    #[Computed]
    public function laporan()
    {
        $q = $this->filter === 'teruskan' && $this->bolehTeruskan
            ? $this->siapDiteruskan(Laporan::query())
            : $this->lingkupLaporan(Laporan::query())
                ->where(fn ($q) => $q->where('tanggal', today()->toDateString())->orWhere('verifikasi', 'menunggu'))
                ->when($this->filter === 'menunggu', fn ($q) => $q->where('verifikasi', 'menunggu'));

        $hasil = $q->with(['tugas.induk', 'user', 'jabatan', 'buktis', 'lokasiKerja', 'penerusan.tujuanJabatan', 'asal.user', 'asal.jabatan', 'asal.asal'])
            ->orderBy('dilaporkan_at')->get();

        // Filter teruskan: laporan atas tugas dari atasan didahulukan
        return $this->filter === 'teruskan'
            ? $hasil->sortBy(fn ($l) => $this->tugasDariAtasan($l) ? 0 : 1)->values()
            : $hasil;
    }

    public function tugasDariAtasan(Laporan $l): bool
    {
        $i = $l->tugas->induk;

        return $i && $i->pic_user_id === null && (int) $i->pic_jabatan_id === $this->jabatan->id;
    }

    /** Tugas yang saya instruksikan / teruskan (hari ini, atau belum tuntas 7 hari terakhir) beserta jejaknya. */
    #[Computed]
    public function pantau()
    {
        return Tugas::where('pemberi_jabatan_id', $this->jabatan->id)->whereNotNull('pemberi_user_id')
            ->where('sumber', '!=', 'inisiatif')->where('status', '!=', 'batal')
            ->where('tanggal', '>=', today()->subDays(6)->toDateString())
            ->where(fn ($q) => $q->where('tanggal', today()->toDateString())->orWhere('status', '!=', 'tuntas'))
            ->with(self::DENGAN_RANTAI)->orderByDesc('tanggal')->orderBy('tenggat')->limit(40)->get();
    }

    #[Computed]
    public function inisiatif()
    {
        return $this->lingkupTugas(Tugas::query())->where('status_inisiatif', 'menunggu')->with('picUser', 'picJabatan')->get();
    }

    #[Computed]
    public function ringkas(): array
    {
        $hari = $this->lingkupLaporan(Laporan::query())->where('tanggal', today()->toDateString());
        $sudahUser = (clone $hari)->distinct()->pluck('user_id');
        $sudahJabatan = (clone $hari)->distinct()->pluck('jabatan_id');
        $bebas = BebasTugas::userIdsPada(today());
        // Pejabat bawahan dihitung "belum melapor" bila punya tugas terbuka hari ini tanpa laporan
        $adaTugas = Tugas::where('tanggal', today()->toDateString())->whereNull('pic_user_id')->whereIn('pic_jabatan_id', $this->pejabat->pluck('id'))
            ->aktif()->whereIn('status', ['baru', 'dikembalikan'])->distinct()->pluck('pic_jabatan_id');
        $belum = $this->staf->whereNotIn('id', $sudahUser)->whereNotIn('id', $bebas)
            ->map(fn ($u) => ['nama' => $u->name, 'ket' => $u->jabatan->nama, 'profil' => $u])
            ->concat($this->pejabat->filter(fn ($j) => $adaTugas->contains($j->id) && ! $sudahJabatan->contains($j->id) && ! $j->bebasTugasHariIni() && $j->pelaksana())
                ->map(fn ($j) => ['nama' => $j->pelaksana()->name, 'ket' => $j->nama_tim ?: $j->nama, 'profil' => $j->pelaksana()]))
            ->values();

        return [
            'total' => (clone $hari)->count(),
            'diverifikasi' => (clone $hari)->where('verifikasi', '!=', 'menunggu')->count(),
            'belum' => $belum,
            'bebas' => $this->staf->whereIn('id', $bebas)->count() + $this->pejabat->filter(fn ($j) => $j->bebasTugasHariIni())->count(),
        ];
    }

    public function putuskan(int $id, string $putusan): void
    {
        abort_unless(in_array($putusan, ['diterima', 'dikembalikan'], true), 422);
        $l = $this->lingkupLaporan(Laporan::query())->findOrFail($id);
        if ($putusan === 'dikembalikan') {
            $this->validate(["catatan.$id" => 'required|min:3|max:500'], ["catatan.$id.required" => 'Tulis catatan agar pegawai tahu apa yang perlu diperbaiki.']);
        }
        abort_unless($l->verifikasi === 'menunggu', 422);
        app(TugasService::class)->verifikasi($l, $putusan, $this->jabatan, auth()->user(), $this->catatan[$id] ?? null);
        unset($this->laporan, $this->ringkas, $this->jumlahTeruskan, $this->pantau);
        Flux::toast(variant: $putusan === 'diterima' ? 'success' : 'warning', text: 'Laporan '.($putusan === 'diterima' ? 'diterima' : 'dikembalikan').'.'
            .($putusan === 'diterima' && $this->bolehTeruskan ? ' Dapat diteruskan ke '.$this->jabatan->atasan?->nama.'.' : ''));
    }

    /** Teruskan laporan yang sudah diterima ke atasan untuk diverifikasi (berjenjang s.d. Kepala Dinas). */
    public function teruskan(int $id): void
    {
        abort_unless($this->bolehTeruskan, 403);
        $this->resetErrorBag();
        $this->validate(["pengantar.$id" => 'nullable|max:500'], [], ["pengantar.$id" => 'catatan pengantar']);
        $l = $this->siapDiteruskan(Laporan::query())->findOrFail($id);
        $baru = app(TugasService::class)->teruskanLaporan($l, $this->jabatan, auth()->user(), $this->pengantar[$id] ?? null);
        unset($this->laporan, $this->jumlahTeruskan, $this->pantau);
        Flux::toast(variant: 'success', text: 'Laporan diteruskan ke '.($baru->tujuanJabatan?->nama ?? 'atasan').'.');
    }

    public function inisiatifPutus(int $id, bool $setuju): void
    {
        $t = $this->lingkupTugas(Tugas::query())->where('status_inisiatif', 'menunggu')->findOrFail($id);
        $t->update(['status_inisiatif' => $setuju ? 'disetujui' : 'ditolak', 'disetujui_jabatan_id' => $this->jabatan->id]);
        Notifikasi::kirim($t->pic_user_id ? null : $t->picJabatan, $t->picUser, 'Tugas inisiatif '.($setuju ? 'disetujui' : 'belum disetujui'), $t->judul, route('hari-ini'), 'inisiatif');
        unset($this->inisiatif);
        Flux::toast(variant: 'success', text: $setuju ? 'Inisiatif disetujui dan masuk tugas hari ini.' : 'Inisiatif ditolak.');
    }
}; ?>

@php $r = $this->ringkas; @endphp
<div>
    <x-brief.hero :kicker="\App\Support\Jam::tanggal().' · '.now()->format('H.i')" title="Verifikasi Laporan" :badge="'Selesai ≤ '.\App\Support\Jam::teks('batas_verifikasi')">
        <div class="grid grid-cols-2 gap-1 rounded-xl bg-navy-700 p-1">
            @if (\App\Support\Akses::boleh('bagi-tugas'))
                <a href="{{ route('tim.bagi') }}" wire:navigate class="rounded-lg px-2 py-2 text-center text-xs font-bold text-navy-200 hover:text-white lg:text-sm">Pagi · bagi tugas</a>
            @else
                <a href="{{ route('arahan.kadis') }}" wire:navigate class="rounded-lg px-2 py-2 text-center text-xs font-bold text-navy-200 hover:text-white lg:text-sm">Pagi · arahan</a>
            @endif
            <span class="rounded-lg bg-white px-2 py-2 text-center text-xs font-bold text-navy-900 lg:text-sm">Sore · verifikasi</span>
        </div>
    </x-brief.hero>

    <x-brief.page class="lg:grid lg:grid-cols-3 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <section class="b-card flex flex-wrap items-center justify-between gap-3">
                <span class="text-sm"><b>{{ $r['diverifikasi'] }} dari {{ $r['total'] }}</b> laporan hari ini diverifikasi</span>
                <div class="flex flex-wrap gap-1.5">
                    <button wire:click="$set('filter', 'menunggu')" @class(['b-pill', 'b-pill-on' => $filter === 'menunggu', 'b-pill-off' => $filter !== 'menunggu'])>Perlu verifikasi</button>
                    @if ($this->bolehTeruskan)
                        <button wire:click="$set('filter', 'teruskan')" @class(['b-pill', 'b-pill-on' => $filter === 'teruskan', 'b-pill-off' => $filter !== 'teruskan'])>Teruskan ke atasan{{ $this->jumlahTeruskan ? ' ('.$this->jumlahTeruskan.')' : '' }}</button>
                    @endif
                    <button wire:click="$set('filter', 'semua')" @class(['b-pill', 'b-pill-on' => $filter === 'semua', 'b-pill-off' => $filter !== 'semua'])>Semua</button>
                </div>
            </section>

            @forelse ($this->laporan as $l)
                @php $tone = ['diterima' => 'green', 'dikembalikan' => 'red', 'menunggu' => 'gold'][$l->verifikasi]; @endphp
                <section @class(['b-card flex flex-col gap-2', 'border-gold-200' => $l->verifikasi === 'menunggu']) wire:key="l-{{ $l->id }}">
                    <div class="flex items-center justify-between gap-2">
                        <span class="flex min-w-0 flex-col"><span class="text-sm font-bold">{{ $l->user->name }}</span>@if ($l->tugas->pic_user_id === null)<span class="text-[11px] text-muted">{{ $l->jabatan?->nama }}</span>@endif</span>
                        <x-brief.status :tone="$tone">{{ ['diterima' => 'Diterima', 'dikembalikan' => 'Dikembalikan', 'menunggu' => 'Perlu verifikasi'][$l->verifikasi] }}</x-brief.status>
                    </div>
                    @if ($l->asal_laporan_id)
                        @php $akar = $l->akar(); @endphp
                        <div class="rounded-lg border border-navy-100 bg-navy-50 px-3 py-2 text-xs text-navy-900" data-laporan-diteruskan>
                            <b>Laporan diteruskan</b> dari {{ $l->asal?->jabatan?->nama ?? $l->asal?->user?->name }} (diterima {{ $l->asal?->diverifikasi_at?->format('d/m H.i') }})
                            · pelapor asli: <b>{{ $akar->user?->name }}</b>{{ $akar->jabatan ? ', '.$akar->jabatan->nama : '' }}
                            @if ($l->pengantar)<br><span class="text-muted">Pengantar:</span> {{ $l->pengantar }}@endif
                        </div>
                    @endif
                    <span class="text-sm font-semibold">{{ $l->tugas->judul }}
                        @if ($l->tugas->sumber === 'prioritas')<x-brief.tag sumber="prioritas" />@endif
                        @if ($l->tugas->punyaLampiran())<a href="{{ route('tugas.lampiran', $l->tugas) }}" target="_blank" class="ms-1 text-xs font-semibold text-navy-700 underline">lampiran tugas</a>@endif</span>
                    <span class="text-xs text-muted">{{ \App\Models\Laporan::HASIL[$l->status_hasil] }} {{ $l->dilaporkan_at->format($l->tanggal->isToday() ? 'H.i' : 'd/m H.i') }}@if ($l->direvisi_at) · <b class="text-gold-800" data-direvisi>direvisi {{ $l->direvisi_at->format($l->direvisi_at->isToday() ? 'H.i' : 'd/m H.i') }}</b>@endif
                        · {{ $l->jumlah_bukti ? $l->jumlah_bukti.' bukti' : 'tanpa bukti' }} · {{ $l->lokasiTeks() }}
                        @if ($l->tugas->tepat_waktu === false) · <span class="text-red-700">lewat tenggat {{ $l->tugas->tenggat }}</span>@endif</span>
                    <p class="rounded-lg bg-surface px-3 py-2 text-[13px]">{{ $l->hasil }}</p>
                    @php $buktis = $l->asal_laporan_id ? $l->akar()->buktis : $l->buktis; @endphp
                    @if ($buktis->isNotEmpty())
                        <div class="flex flex-wrap gap-2">
                            @foreach ($buktis as $b)
                                <a href="{{ $b->url() }}" target="_blank" class="block overflow-hidden rounded-lg border border-line">
                                    @if ($b->isGambar())<img src="{{ $b->url() }}" class="size-16 object-cover" alt="Bukti">@else<span class="flex size-16 items-center justify-center p-1 text-center text-[10px]">{{ \Illuminate\Support\Str::limit($b->nama, 20) }}</span>@endif
                                </a>
                            @endforeach
                        </div>
                    @endif
                    @if ($l->verifikasi === 'menunggu')
                        <input wire:model="catatan.{{ $l->id }}" class="b-input" placeholder="Catatan (wajib bila dikembalikan)">
                        @error("catatan.$l->id")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" wire:click="putuskan({{ $l->id }}, 'dikembalikan')" class="b-btn border border-red-200 bg-white text-red-700">Kembalikan</button>
                            <button type="button" wire:click="putuskan({{ $l->id }}, 'diterima')" class="b-btn-primary">Terima</button>
                        </div>
                    @else
                        @if ($l->catatan_verifikasi)<span class="text-xs text-muted">Catatan: {{ $l->catatan_verifikasi }}</span>@endif
                        @if ($l->verifikasi === 'diterima' && $this->bolehTeruskan)
                            @if ($fw = $l->sudahDiteruskan())
                                <span class="rounded-lg bg-green-50 px-3 py-2 text-xs font-semibold text-green-800">Diteruskan ke {{ $fw->tujuanJabatan?->nama ?? 'atasan' }} {{ $fw->dilaporkan_at->format('d/m H.i') }} · {{ ['menunggu' => 'menunggu verifikasi', 'diterima' => 'diterima', 'dikembalikan' => 'dikembalikan'][$fw->verifikasi] }}</span>
                            @else
                                <div class="flex flex-col gap-2 rounded-xl border border-navy-100 bg-navy-50/50 p-2.5" data-teruskan="{{ $l->id }}">
                                    @if ($this->tugasDariAtasan($l))<span class="text-[11px] font-bold text-navy-700">Tugas dari {{ $l->tugas->induk->pemberiJabatan?->nama ?? 'atasan' }} yang Anda teruskan — laporkan kembali ke atas.</span>@endif
                                    <input wire:model="pengantar.{{ $l->id }}" class="b-input" placeholder="Catatan pengantar untuk {{ $this->jabatan->atasan?->nama }} (opsional)">
                                    <button type="button" wire:click="teruskan({{ $l->id }})" class="b-btn-navy">Teruskan ke {{ $this->jabatan->atasan?->nama ?? 'atasan' }}</button>
                                </div>
                            @endif
                        @endif
                    @endif
                </section>
            @empty
                <x-brief.kosong icon="check-badge" :judul="$filter === 'teruskan' ? 'Tidak ada laporan yang perlu diteruskan' : 'Tidak ada laporan yang menunggu'">{{ $filter === 'teruskan' ? 'Laporan yang sudah Anda terima dalam 7 hari terakhir dan belum diteruskan akan muncul di sini.' : 'Laporan anggota akan muncul di sini begitu dikirim.' }}</x-brief.kosong>
            @endforelse

            @if ($this->pantau->isNotEmpty())
                <section class="b-card flex flex-col gap-2.5" data-pantau>
                    <div>
                        <h2 class="b-h2">Pantau tugas yang Anda berikan</h2>
                        <span class="b-sub">Diteruskan ke bawahan atau dilaporkan sendiri, beserta status tiap jenjang.</span>
                    </div>
                    @foreach ($this->pantau as $t)
                        <div class="flex flex-col gap-1.5 border-b border-line pb-2.5 last:border-0 last:pb-0" wire:key="p-{{ $t->id }}">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="text-[13px] font-semibold">{{ \Illuminate\Support\Str::limit($t->judul, 110) }}</span>
                                <x-brief.tag :sumber="$t->sumber" />
                                <span class="text-[11px] text-muted">{{ $t->tanggal->isToday() ? '' : $t->tanggal->format('d/m').' · ' }}tenggat {{ $t->tenggat }}</span>
                            </div>
                            <x-brief.jejak :tugas="$t" />
                        </div>
                    @endforeach
                </section>
            @endif
        </div>

        <div class="flex flex-col gap-3 lg:gap-5">
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Belum melapor hari ini · {{ $r['belum']->count() }}</h2>
                @forelse ($r['belum'] as $b)
                    <a href="{{ route('pegawai.profil', $b['profil']) }}" wire:navigate class="flex justify-between gap-2 text-[13px] hover:underline"><span class="truncate">{{ $b['nama'] }}</span><span class="shrink-0 text-xs text-muted">{{ \Illuminate\Support\Str::limit($b['ket'], 22) }}</span></a>
                @empty
                    <span class="text-xs font-semibold text-green-800">Semua anggota sudah melapor.</span>
                @endforelse
                @if ($r['bebas'])<span class="text-[11px] text-muted">{{ $r['bebas'] }} anggota bebas tugas hari ini tidak dihitung.</span>@endif
            </section>

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Usulan tugas inisiatif</h2>
                @forelse ($this->inisiatif as $t)
                    <div class="flex flex-col gap-2 rounded-xl border border-gold-200 bg-gold-50/50 p-3">
                        <span class="text-sm font-semibold">{{ $t->judul }}</span>
                        <span class="text-xs text-muted">{{ $t->pic_user_id ? $t->picUser?->name : ($t->picJabatan?->pelaksana()?->name.' · '.$t->picJabatan?->nama) }} · tenggat {{ $t->tenggat }}</span>
                        <div class="grid grid-cols-2 gap-2">
                            <button wire:click="inisiatifPutus({{ $t->id }}, false)" class="b-btn-outline min-h-9 text-xs">Tolak</button>
                            <button wire:click="inisiatifPutus({{ $t->id }}, true)" class="b-btn-primary min-h-9 text-xs">Setujui</button>
                        </div>
                    </div>
                @empty
                    <span class="text-xs text-muted">Tidak ada usulan yang menunggu.</span>
                @endforelse
            </section>
        </div>
    </x-brief.page>
</div>
