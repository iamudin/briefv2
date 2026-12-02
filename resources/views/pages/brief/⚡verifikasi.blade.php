<?php

use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\Tugas;
use App\Services\TugasService;
use App\Support\Akses;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Verifikasi Laporan')] class extends Component {
    public array $catatan = [];
    public string $filter = 'menunggu';

    #[Computed]
    public function jabatan()
    {
        return Akses::jabatan();
    }

    #[Computed]
    public function anggota()
    {
        return $this->jabatan->stafLangsung();
    }

    #[Computed]
    public function laporan()
    {
        return Laporan::whereIn('user_id', $this->anggota->pluck('id'))
            ->where(fn ($q) => $q->where('tanggal', today()->toDateString())->orWhere('verifikasi', 'menunggu'))
            ->when($this->filter === 'menunggu', fn ($q) => $q->where('verifikasi', 'menunggu'))
            ->with(['tugas', 'user', 'buktis', 'lokasiKerja'])->orderBy('dilaporkan_at')->get();
    }

    #[Computed]
    public function inisiatif()
    {
        return Tugas::whereIn('pic_user_id', $this->anggota->pluck('id'))->where('status_inisiatif', 'menunggu')->with('picUser')->get();
    }

    #[Computed]
    public function ringkas(): array
    {
        $ids = $this->anggota->pluck('id');
        $hari = Laporan::whereIn('user_id', $ids)->where('tanggal', today()->toDateString());
        $sudah = (clone $hari)->distinct('user_id')->pluck('user_id');

        return [
            'total' => (clone $hari)->count(),
            'diverifikasi' => (clone $hari)->where('verifikasi', '!=', 'menunggu')->count(),
            'belum' => $this->anggota->whereNotIn('id', $sudah),
        ];
    }

    public function putuskan(int $id, string $putusan): void
    {
        $l = Laporan::whereIn('user_id', $this->anggota->pluck('id'))->findOrFail($id);
        if ($putusan === 'dikembalikan') {
            $this->validate(["catatan.$id" => 'required|min:3|max:500'], ["catatan.$id.required" => 'Tulis catatan agar pegawai tahu apa yang perlu diperbaiki.']);
        }
        app(TugasService::class)->verifikasi($l, $putusan, $this->jabatan, auth()->user(), $this->catatan[$id] ?? null);
        unset($this->laporan, $this->ringkas);
        Flux::toast(variant: $putusan === 'diterima' ? 'success' : 'warning', text: 'Laporan '.($putusan === 'diterima' ? 'diterima' : 'dikembalikan').'.');
    }

    public function inisiatifPutus(int $id, bool $setuju): void
    {
        $t = Tugas::whereIn('pic_user_id', $this->anggota->pluck('id'))->where('status_inisiatif', 'menunggu')->findOrFail($id);
        $t->update(['status_inisiatif' => $setuju ? 'disetujui' : 'ditolak', 'disetujui_jabatan_id' => $this->jabatan->id]);
        Notifikasi::kirim(null, $t->picUser, 'Tugas inisiatif '.($setuju ? 'disetujui' : 'belum disetujui'), $t->judul, route('hari-ini'), 'inisiatif');
        unset($this->inisiatif);
        Flux::toast(variant: 'success', text: $setuju ? 'Inisiatif disetujui dan masuk tugas hari ini.' : 'Inisiatif ditolak.');
    }
}; ?>

@php $r = $this->ringkas; @endphp
<div>
    <x-brief.hero :kicker="\App\Support\Jam::tanggal().' · '.now()->format('H.i')" title="Verifikasi Laporan" :badge="'Selesai ≤ '.\App\Support\Jam::teks('batas_verifikasi')">
        <div class="grid grid-cols-2 gap-1 rounded-xl bg-navy-700 p-1">
            <a href="{{ route('tim.bagi') }}" wire:navigate class="rounded-lg px-2 py-2 text-center text-xs font-bold text-navy-200 hover:text-white lg:text-sm">Pagi · bagi tugas</a>
            <span class="rounded-lg bg-white px-2 py-2 text-center text-xs font-bold text-navy-900 lg:text-sm">Sore · verifikasi</span>
        </div>
    </x-brief.hero>

    <x-brief.page class="lg:grid lg:grid-cols-3 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <section class="b-card flex items-center justify-between gap-3">
                <span class="text-sm"><b>{{ $r['diverifikasi'] }} dari {{ $r['total'] }}</b> laporan hari ini diverifikasi</span>
                <div class="flex gap-1.5">
                    <button wire:click="$set('filter', 'menunggu')" @class(['b-pill', 'b-pill-on' => $filter === 'menunggu', 'b-pill-off' => $filter !== 'menunggu'])>Perlu verifikasi</button>
                    <button wire:click="$set('filter', 'semua')" @class(['b-pill', 'b-pill-on' => $filter === 'semua', 'b-pill-off' => $filter !== 'semua'])>Semua</button>
                </div>
            </section>

            @forelse ($this->laporan as $l)
                @php $tone = ['diterima' => 'green', 'dikembalikan' => 'red', 'menunggu' => 'gold'][$l->verifikasi]; @endphp
                <section @class(['b-card flex flex-col gap-2', 'border-gold-200' => $l->verifikasi === 'menunggu']) wire:key="l-{{ $l->id }}">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-sm font-bold">{{ $l->user->name }}</span>
                        <x-brief.status :tone="$tone">{{ ['diterima' => 'Diterima', 'dikembalikan' => 'Dikembalikan', 'menunggu' => 'Perlu verifikasi'][$l->verifikasi] }}</x-brief.status>
                    </div>
                    <span class="text-sm font-semibold">{{ $l->tugas->judul }}</span>
                    <span class="text-xs text-muted">{{ \App\Models\Laporan::HASIL[$l->status_hasil] }} {{ $l->dilaporkan_at->format($l->tanggal->isToday() ? 'H.i' : 'd/m H.i') }}
                        · {{ $l->jumlah_bukti ? $l->jumlah_bukti.' bukti' : 'tanpa bukti' }} · {{ $l->lokasiTeks() }}
                        @if ($l->tugas->tepat_waktu === false) · <span class="text-red-700">lewat tenggat {{ $l->tugas->tenggat }}</span>@endif</span>
                    <p class="rounded-lg bg-surface px-3 py-2 text-[13px]">{{ $l->hasil }}</p>
                    @if ($l->buktis->isNotEmpty())
                        <div class="flex flex-wrap gap-2">
                            @foreach ($l->buktis as $b)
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
                    @elseif ($l->catatan_verifikasi)
                        <span class="text-xs text-muted">Catatan: {{ $l->catatan_verifikasi }}</span>
                    @endif
                </section>
            @empty
                <x-brief.kosong icon="check-badge" judul="Tidak ada laporan yang menunggu">Laporan anggota akan muncul di sini begitu dikirim.</x-brief.kosong>
            @endforelse
        </div>

        <div class="flex flex-col gap-3 lg:gap-5">
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Belum melapor hari ini · {{ $r['belum']->count() }}</h2>
                @forelse ($r['belum'] as $u)
                    <a href="{{ route('pegawai.profil', $u) }}" wire:navigate class="flex justify-between text-[13px] hover:underline"><span>{{ $u->name }}</span><span class="text-xs text-muted">{{ \Illuminate\Support\Str::limit($u->jabatan->nama, 22) }}</span></a>
                @empty
                    <span class="text-xs font-semibold text-green-800">Semua anggota sudah melapor.</span>
                @endforelse
            </section>

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Usulan tugas inisiatif</h2>
                @forelse ($this->inisiatif as $t)
                    <div class="flex flex-col gap-2 rounded-xl border border-gold-200 bg-gold-50/50 p-3">
                        <span class="text-sm font-semibold">{{ $t->judul }}</span>
                        <span class="text-xs text-muted">{{ $t->picUser->name }} · tenggat {{ $t->tenggat }}</span>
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
