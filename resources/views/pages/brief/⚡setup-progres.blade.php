<?php

use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\SetupJabatan;
use App\Support\Akses;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Progres Setup')] class extends Component {
    #[Computed]
    public function grup(): array
    {
        $jab = Jabatan::whereIn('jenjang', ['eselon3', 'jf_madya', 'eselon4', 'jf_muda'])->where('aktif', true)
            ->with(['setups' => fn ($q) => $q->limit(50), 'pegawai', 'atasan'])->orderBy('urutan')->get();
        if (! Akses::boleh('progres-setup')) {
            // Pejabat penyetuju hanya melihat bawahannya
            $jab = $jab->where('atasan_id', Akses::jabatan()?->id);
        }

        return [
            'Eselon III dan JF Ahli Madya · gelombang 1' => $jab->filter(fn ($j) => $j->jenjang->level() === 2),
            'Eselon IV · gelombang 2' => $jab->filter(fn ($j) => $j->jenjang->value === 'eselon4'),
            'JF Ahli Muda / Ketua Tim · gelombang 2' => $jab->filter(fn ($j) => $j->jenjang->value === 'jf_muda'),
        ];
    }

    public function ingatkan(int $jabatanId): void
    {
        $j = Jabatan::findOrFail($jabatanId);
        Notifikasi::kirim($j, null, 'Pengingat: lengkapi setup jabatan', 'Mohon lengkapi formulir setup F1–F6 agar tugas rutin tim dapat terbit otomatis.', route('setup'), 'setup');
        SetupJabatan::where('jabatan_id', $j->id)->orderByDesc('versi')->first()?->update(['diingatkan_at' => now()]);
        session()->push('diingatkan', $j->id);
        Flux::toast(variant: 'success', text: 'Pengingat dikirim ke '.$j->nama.'.');
    }
}; ?>

@php
    $semua = collect($this->grup)->flatten();
    $st = $semua->map(fn ($j) => $j->setups->first()?->status ?? 'none');
    $cnt = ['disetujui' => $st->filter(fn ($s) => in_array($s, ['disetujui']))->count(), 'diajukan' => $st->filter(fn ($s) => $s === 'diajukan')->count(),
        'draf' => $st->filter(fn ($s) => in_array($s, ['draf', 'ditolak']))->count(), 'none' => $st->filter(fn ($s) => $s === 'none')->count()];
    $pct = $semua->count() ? round($cnt['disetujui'] * 100 / $semua->count()) : 0;
    $diingatkan = session('diingatkan', []);
@endphp
<div>
    <x-brief.hero kicker="Kadis, Sekretaris, dan admin Sekretariat" title="Progres Setup Pejabat" />
    <x-brief.page>
        <div class="grid gap-3 lg:grid-cols-3 lg:gap-5">
            <section class="b-card flex items-center gap-5">
                <x-brief.donut :pct="$pct" :status="$pct >= 80 ? 'ok' : ($pct >= 50 ? 'dekat' : 'jauh')" size="96" />
                <div class="flex flex-col gap-1.5 text-[13px]">
                    <span class="flex items-center gap-2"><span class="size-2.5 rounded-full bg-green-600"></span>Disetujui <b>{{ $cnt['disetujui'] }}</b></span>
                    <span class="flex items-center gap-2"><span class="size-2.5 rounded-full bg-gold-500"></span>Menunggu persetujuan <b>{{ $cnt['diajukan'] }}</b></span>
                    <span class="flex items-center gap-2"><span class="size-2.5 rounded-full bg-navy-700"></span>Sedang diisi <b>{{ $cnt['draf'] }}</b></span>
                    <span class="flex items-center gap-2"><span class="size-2.5 rounded-full bg-red-700"></span>Belum mulai <b>{{ $cnt['none'] }}</b></span>
                </div>
            </section>
            <section class="rounded-2xl border border-gold-200 bg-gold-50 p-4 text-[13px] leading-relaxed text-gold-800 lg:col-span-2">
                <b>Urutan setup:</b> Eselon III dan JF Madya lebih dulu, lalu Eselon IV dan Ketua Tim. Tugas rutin seorang staf baru terbit setelah setup atasannya disetujui. Setup melekat pada jabatan, sehingga pejabat pengganti tidak perlu mengisi ulang.
            </section>
        </div>

        <div class="grid gap-3 lg:grid-cols-3 lg:gap-5">
            @foreach ($this->grup as $judul => $list)
                @continue($list->isEmpty())
                <section class="b-card flex flex-col gap-1">
                    <h2 class="b-kicker mb-1 text-muted">{{ $judul }}</h2>
                    @foreach ($list as $j)
                        @php
                            $s = $j->setups->first();
                            $status = $s?->status ?? 'none';
                            $fg = ['disetujui' => 'text-green-800', 'diajukan' => 'text-gold-800', 'draf' => 'text-navy-700', 'ditolak' => 'text-red-700', 'none' => 'text-red-700'][$status] ?? 'text-muted';
                        @endphp
                        <div class="flex items-center justify-between gap-2 border-b border-line py-2.5 last:border-0">
                            <div class="flex min-w-0 flex-col">
                                <span class="truncate text-[13px] font-semibold">{{ $j->nama_tim ? 'Ketua '.$j->nama_tim : $j->nama }}</span>
                                <span class="text-xs {{ $fg }}">{{ $s ? $s->statusLabel() : 'Belum mulai' }} · {{ $j->pemegang()?->name ?? 'kosong' }}</span>
                            </div>
                            @if (in_array($status, ['draf', 'ditolak', 'none']))
                                @php $sudah = in_array($j->id, $diingatkan); @endphp
                                <button wire:click="ingatkan({{ $j->id }})" @class(['shrink-0 rounded-[10px] border px-3 py-1.5 text-xs font-bold', 'border-green-100 bg-green-100 text-green-800' => $sudah, 'border-red-200 bg-white text-red-700' => ! $sudah])>{{ $sudah ? 'Diingatkan ✓' : 'Ingatkan' }}</button>
                            @elseif ($s)
                                <a href="{{ route('setup.tinjau', $s) }}" wire:navigate @class(['shrink-0 rounded-[10px] px-3 py-1.5 text-xs font-bold', 'bg-navy-900 text-white' => $status === 'diajukan', 'border border-line-strong text-navy-900' => $status !== 'diajukan'])>{{ $status === 'diajukan' ? 'Tinjau' : 'Lihat' }}</a>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endforeach
        </div>
    </x-brief.page>
</div>
