<?php

use App\Models\KelompokAnggota;
use App\Models\KelompokPembinaan;
use App\Models\Notifikasi;
use App\Models\PesanLangsung;
use App\Services\EvaluasiService;
use App\Support\Akses;
use App\Support\Jam;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Kelompok Pembinaan')] class extends Component {
    public array $ikut = ['siap' => true, 'lapor' => true, 'area' => true];
    public string $kanal = 'panggilan';
    public string $slot = 'hari';
    public string $pesan = 'Bapak/Ibu diundang mengikuti pengarahan singkat Kepala Dinas tentang pelaksanaan tugas dan pelaporan di BRIEF. Mohon hadir tepat waktu.';

    public function mount(): void
    {
        app(EvaluasiService::class)->segarkanHariIni();
    }

    #[Computed]
    public function tidakPatuh()
    {
        return app(EvaluasiService::class)->tidakPatuh(today())->groupBy('kategori');
    }

    #[Computed]
    public function ulang()
    {
        $ids = $this->tidakPatuh->flatten()->pluck('user_id')->all();

        return app(EvaluasiService::class)->hitungUlang($ids, today(), 7);
    }

    #[Computed]
    public function riwayat()
    {
        return KelompokPembinaan::with('anggota.user')->latest('jadwal_at')->limit(6)->get();
    }

    protected function jadwal()
    {
        $besok = today()->addDay();
        while ($besok->isWeekend()) {
            $besok = $besok->addDay();
        }

        return match ($this->slot) {
            'besok_pagi' => Jam::pada('07.30', $besok),
            'besok_siang' => Jam::pada('13.00', $besok),
            default => Jam::pada('15.30'),
        };
    }

    public function buat(): void
    {
        $this->validate(['pesan' => 'required|min:10|max:600', 'kanal' => 'in:panggilan,wa']);
        $anggota = $this->tidakPatuh->filter(fn ($g, $k) => $this->ikut[$k] ?? false)->flatten();
        if ($anggota->isEmpty()) {
            Flux::toast(variant: 'warning', text: 'Tidak ada anggota terpilih.');

            return;
        }
        $jadwal = $this->jadwal();
        $k = DB::transaction(function () use ($anggota, $jadwal) {
            $k = KelompokPembinaan::create([
                'tanggal' => today()->toDateString(), 'nama' => 'Pembinaan BRIEF '.today()->translatedFormat('j M'),
                'kanal' => $this->kanal, 'jadwal_at' => $jadwal, 'pesan' => $this->pesan,
                'pembuat_jabatan_id' => Akses::jabatan()?->id, 'pembuat_user_id' => auth()->id(),
            ]);
            foreach ($anggota as $r) {
                $k->anggota()->create(['user_id' => $r->user_id, 'jabatan_id' => $r->jabatan_id, 'kategori' => $r->kategori]);
                PesanLangsung::create(['jenis' => 'undangan', 'pengirim_jabatan_id' => Akses::jabatan()?->id, 'pengirim_user_id' => auth()->id(),
                    'penerima_user_id' => $r->user_id, 'tembusan_jabatan_id' => $r->user->jabatan?->atasan_id, 'kelompok_pembinaan_id' => $k->id,
                    'isi' => $this->pesan."\n\nJadwal: ".$jadwal->translatedFormat('l, j F H.i').' · '.($this->kanal === 'wa' ? 'Grup WhatsApp' : 'Panggilan grup'), 'kanal' => 'brief+wa',
                    'konteks' => \App\Models\KelompokPembinaan::KATEGORI[$r->kategori] ?? null]);
                Notifikasi::tanpaWa(fn () => Notifikasi::kirim(null, $r->user, 'Undangan pembinaan', $jadwal->translatedFormat('l H.i').' · '.($this->kanal === 'wa' ? 'Grup WhatsApp' : 'Panggilan grup'), route('pesan'), 'undangan')); // WA dari pesan langsung
            }

            return $k;
        });
        unset($this->riwayat);
        Flux::toast(variant: 'success', text: 'Kelompok "'.$k->nama.'" dibuat. '.$anggota->count().' undangan terkirim.');
    }

    public function hadir(int $anggotaId, bool $hadir): void
    {
        KelompokAnggota::findOrFail($anggotaId)->update(['hadir' => $hadir]);
        unset($this->riwayat);
    }
}; ?>

@php
    $tp = $this->tidakPatuh;
    $count = collect($ikut)->filter()->keys()->sum(fn ($k) => ($tp[$k] ?? collect())->count());
    $sudahHariIni = $this->riwayat->firstWhere(fn ($k) => $k->tanggal->isToday());
@endphp
<div>
    <x-brief.hero :kicker="'Evaluasi otomatis · '.\App\Support\Jam::tanggal().' · '.(now()->gte(\App\Support\Jam::batas('batas_verifikasi')) ? \App\Support\Jam::teks('batas_verifikasi') : 'sementara '.now()->format('H.i'))" title="Kelompok Pembinaan" :back="route('dashboard')" />
    <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-3 lg:gap-5">
            <section class="b-card flex items-center gap-4">
                <span class="text-4xl font-extrabold text-red-700">{{ $count }}</span>
                <span class="text-[13px]"><b>pegawai tidak patuh</b> {{ now()->gte(\App\Support\Jam::batas('batas_verifikasi')) ? 'sampai '.\App\Support\Jam::teks('batas_verifikasi') : 'sejauh ini' }} dan dapat diarahkan dalam satu waktu.</span>
            </section>

            <section class="b-card flex flex-col gap-2.5">
                <h2 class="b-h2">Anggota kelompok</h2>
                @foreach (\App\Models\KelompokPembinaan::KATEGORI as $k => $label)
                    @php $g = $tp[$k] ?? collect(); @endphp
                    <label @class(['flex cursor-pointer items-start gap-3 rounded-xl border px-3 py-2.5', 'border-red-200 bg-red-50/50' => $ikut[$k], 'border-line' => ! $ikut[$k]])>
                        <input type="checkbox" wire:model.live="ikut.{{ $k }}" class="mt-0.5 size-5 accent-red-700">
                        <span class="flex flex-col gap-0.5">
                            <span class="text-sm font-bold">{{ $label }} · {{ $g->count() }}</span>
                            <span class="text-xs text-muted">{{ $g->take(4)->map(fn ($r) => $r->user->name)->implode(', ') }}{{ $g->count() > 4 ? ' dan '.($g->count() - 4).' lainnya' : '' }}</span>
                        </span>
                    </label>
                @endforeach
            </section>

            <section class="b-card flex flex-col gap-3">
                <div>
                    <h2 class="b-h2 mb-2">Cara pengarahan</h2>
                    <div class="flex gap-2">@foreach (['panggilan' => 'Panggilan grup', 'wa' => 'Grup WhatsApp'] as $k => $v)<button wire:click="$set('kanal', '{{ $k }}')" @class(['b-pill', 'b-pill-on' => $kanal === $k, 'b-pill-off' => $kanal !== $k])>{{ $v }}</button>@endforeach</div>
                </div>
                <div>
                    <h2 class="b-h2 mb-2">Waktu</h2>
                    <div class="flex flex-wrap gap-2">@foreach (['hari' => 'Hari ini 15.30', 'besok_pagi' => 'Besok 07.30', 'besok_siang' => 'Besok 13.00'] as $k => $v)<button wire:click="$set('slot', '{{ $k }}')" @class(['b-pill', 'b-pill-on' => $slot === $k, 'b-pill-off' => $slot !== $k])>{{ $v }}</button>@endforeach</div>
                </div>
                <div>
                    <label class="b-label" for="undangan">Pesan undangan</label>
                    <textarea id="undangan" wire:model="pesan" rows="4" class="b-input"></textarea>
                </div>
                @if ($sudahHariIni)
                    <div class="rounded-[10px] bg-green-100 px-3 py-2 text-xs font-semibold text-green-800">Kelompok "{{ $sudahHariIni->nama }}" sudah dibuat · {{ $sudahHariIni->anggota->count() }} undangan · {{ $sudahHariIni->jadwal_at->translatedFormat('D H.i') }}.</div>
                @endif
                <button wire:click="buat" class="b-btn-danger h-[50px] text-base" @disabled(! $count)>{{ $sudahHariIni ? 'Buat kelompok tambahan' : 'Buat kelompok & undang '.$count.' pegawai' }}</button>
            </section>
        </div>

        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Berulang minggu ini</h2>
                <span class="b-sub">≥ {{ \App\Models\Pengaturan::int('aturan.ulang_teguran') }}×/minggu → teguran Kadis; ≥ {{ \App\Models\Pengaturan::int('aturan.ulang_dialog') }}×/bulan → dialog kinerja oleh atasan ≤ 7 hari.</span>
                @php $rows = $tp->flatten()->filter(fn ($r) => ($this->ulang[$r->user_id] ?? 0) >= \App\Models\Pengaturan::int('aturan.ulang_teguran'))->sortByDesc(fn ($r) => $this->ulang[$r->user_id]); @endphp
                @forelse ($rows as $r)
                    <a href="{{ route('pegawai.profil', $r->user_id) }}" wire:navigate class="flex items-center justify-between border-b border-line py-1.5 text-[13px] last:border-0 hover:underline">
                        <span>{{ $r->user->name }}</span><span class="b-chip bg-red-50 text-red-700">{{ $this->ulang[$r->user_id] }}× · {{ ($this->ulang[$r->user_id] ?? 0) >= \App\Models\Pengaturan::int('aturan.ulang_dialog') ? 'dialog kinerja' : 'teguran' }}</span>
                    </a>
                @empty
                    <span class="text-xs text-muted">Tidak ada yang berulang.</span>
                @endforelse
            </section>

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Riwayat kelompok & kehadiran</h2>
                @foreach ($this->riwayat as $k)
                    <details class="rounded-xl border border-line px-3 py-2">
                        <summary class="cursor-pointer text-[13px] font-semibold">{{ $k->nama }} · {{ $k->anggota->count() }} orang · hadir {{ $k->anggota->where('hadir', true)->count() }}</summary>
                        <div class="mt-2 flex flex-col gap-1">
                            @foreach ($k->anggota as $a)
                                <div class="flex items-center justify-between text-xs"><span>{{ $a->user->name }}</span>
                                    <span class="flex gap-1">
                                        <button wire:click="hadir({{ $a->id }}, true)" @class(['rounded px-2 py-0.5', 'bg-green-600 text-white' => $a->hadir === true, 'bg-surface' => $a->hadir !== true])>Hadir</button>
                                        <button wire:click="hadir({{ $a->id }}, false)" @class(['rounded px-2 py-0.5', 'bg-red-700 text-white' => $a->hadir === false, 'bg-surface' => $a->hadir !== false])>Tidak</button>
                                    </span></div>
                            @endforeach
                        </div>
                    </details>
                @endforeach
            </section>
        </div>
    </x-brief.page>
</div>
