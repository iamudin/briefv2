<?php

use App\Models\AuditLog;
use App\Models\KelompokAnggota;
use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\PesanLangsung;
use App\Models\RekapHarian;
use App\Models\Siap;
use App\Models\Tugas;
use App\Models\User;
use App\Services\EvaluasiService;
use App\Support\Akses;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Profil Pegawai')] class extends Component {
    public User $user;
    public bool $sheet = false;
    public string $aksi = 'teguran';
    public string $pesan = '';

    public function mount(User $user): void
    {
        $lingkup = Akses::lingkupJabatanIds();
        abort_unless($lingkup === null || in_array($user->jabatan_id, $lingkup), 403, 'Pegawai ini di luar lingkup pemantauan Anda.');
        $this->user = $user->load('jabatan.unit', 'jabatan.atasan', 'riwayatJabatan.jabatan');
        if ($this->bolehLokasi()) {
            AuditLog::catat('lihat_lokasi_pegawai', $user);
        }
    }

    /** Posisi per orang hanya untuk atasan langsung dan Kadis (aturan pelindungan data). */
    public function bolehLokasi(): bool
    {
        return Akses::isKadis() || Akses::jabatan()?->id === $this->user->jabatan?->atasan_id;
    }

    public function bolehBina(): bool
    {
        return Akses::isPejabat() && Akses::jabatan()?->id !== $this->user->jabatan_id;
    }

    #[Computed]
    public function profil(): array
    {
        return app(EvaluasiService::class)->profil($this->user);
    }

    #[Computed]
    public function hariIni(): ?RekapHarian
    {
        return RekapHarian::where('user_id', $this->user->id)->where('tanggal', today()->toDateString())->first();
    }

    #[Computed]
    public function riwayatBina()
    {
        $pejabat = $this->user->jabatan?->isPejabat();
        $pesan = PesanLangsung::where(function ($q) use ($pejabat) {
            $q->where('penerima_user_id', $this->user->id);
            if ($pejabat) {
                $q->orWhere('penerima_jabatan_id', $this->user->jabatan_id);
            }
        })->orWhere(fn ($q) => $q->where('jenis', 'dialog')->where('konteks', 'like', '%'.$this->user->name.'%'))
            ->with('pengirimJabatan')->latest()->limit(15)->get()
            ->map(fn ($p) => ['t' => $p->created_at, 'isi' => \App\Models\PesanLangsung::JENIS[$p->jenis].' · '.($p->pengirimJabatan?->nama ?? '-').($p->konteks ? ' — '.$p->konteks : '')]);
        $kel = KelompokAnggota::where('user_id', $this->user->id)->with('kelompok')->latest()->limit(10)->get()
            ->map(fn ($k) => ['t' => $k->kelompok->jadwal_at, 'isi' => 'Kelompok pembinaan ('.(\App\Models\KelompokPembinaan::KATEGORI[$k->kategori] ?? $k->kategori).')'.($k->hadir === false ? ' · tidak hadir' : '')]);

        return $pesan->concat($kel)->sortByDesc('t')->values();
    }

    #[Computed]
    public function tugas()
    {
        $q = Tugas::where('tanggal', '>=', now()->subDays(7)->toDateString())->aktif()->with('laporanTerakhir');
        $this->user->jabatan?->isPejabat() ? $q->where('pic_jabatan_id', $this->user->jabatan_id)->whereNull('pic_user_id') : $q->where('pic_user_id', $this->user->id);

        return $q->orderByDesc('tanggal')->orderBy('tenggat')->limit(20)->get();
    }

    #[Computed]
    public function siap(): ?Siap
    {
        return $this->bolehLokasi() ? Siap::where('user_id', $this->user->id)->where('tanggal', today()->toDateString())->with('lokasiKerja')->first() : null;
    }

    public function buka(string $aksi): void
    {
        abort_unless($this->bolehBina(), 403);
        $this->aksi = $aksi;
        $n = $this->user->name;
        $this->pesan = match ($aksi) {
            'teguran' => "Bapak/Ibu $n, dalam 30 hari terakhir tercatat {$this->profil['tidak_patuh']} hari tidak patuh di BRIEF. Mohon diperbaiki mulai besok dan sampaikan kendalanya kepada atasan langsung bila ada.",
            'arahan' => "Bapak/Ibu $n, mohon pastikan menekan SIAP sebelum ".\App\Support\Jam::teks('batas_siap').' dan melaporkan setiap tugas dengan bukti sebelum '.\App\Support\Jam::teks('batas_laporan').'.',
            'dialog' => 'Mohon lakukan dialog kinerja dengan '.$n.' ('.$this->user->jabatan->nama.') paling lambat 7 hari. Catat penyebab dan rencana perbaikan.',
        };
        $this->sheet = true;
    }

    public function kirim(): void
    {
        abort_unless($this->bolehBina(), 403);
        $this->validate(['pesan' => 'required|min:10|max:1000']);
        $jab = $this->user->jabatan;
        $atasan = $jab->atasan;
        $pejabat = $jab->isPejabat();
        if ($this->aksi === 'dialog') {
            PesanLangsung::create(['jenis' => 'dialog', 'pengirim_jabatan_id' => Akses::jabatan()->id, 'pengirim_user_id' => auth()->id(),
                'penerima_jabatan_id' => $atasan?->id, 'isi' => $this->pesan, 'kanal' => 'brief', 'konteks' => 'Dialog kinerja: '.$this->user->name, 'tenggat' => now()->addDays(7)->toDateString()]);
            Notifikasi::tanpaWa(fn () => Notifikasi::kirim($atasan, null, 'Permintaan dialog kinerja', $this->user->name.' · tenggat 7 hari', route('pesan'), 'dialog')); // WA dari pesan langsung
            $teks = 'Permintaan dialog kinerja dikirim ke '.($atasan?->nama ?? 'atasan').' · tenggat 7 hari.';
        } else {
            PesanLangsung::create(['jenis' => $this->aksi, 'pengirim_jabatan_id' => Akses::jabatan()->id, 'pengirim_user_id' => auth()->id(),
                'penerima_user_id' => $pejabat ? null : $this->user->id, 'penerima_jabatan_id' => $pejabat ? $jab->id : null,
                'tembusan_jabatan_id' => $atasan && $atasan->id !== Akses::jabatan()->id ? $atasan->id : null,
                'isi' => $this->pesan, 'kanal' => 'brief+wa', 'konteks' => 'Profil pegawai']);
            Notifikasi::tanpaWa(fn () => Notifikasi::kirim($jab, $this->user, ucfirst($this->aksi).' dari '.Akses::jabatan()->nama, str($this->pesan)->limit(140), route('pesan'), $this->aksi)); // WA dari pesan langsung
            $teks = ucfirst($this->aksi).' terkirim'.($atasan ? ' · tembusan ke '.$atasan->nama : '').'.';
        }
        $this->sheet = false;
        unset($this->riwayatBina);
        Flux::toast(variant: 'success', text: $teks);
    }
}; ?>

@php
    $p = $this->profil;
    $h = $this->hariIni;
    $st = ! $h ? ['—', 'text-muted'] : ($h->patuh ? ['Patuh', 'text-green-800'] : ['Tidak patuh', 'text-red-700']);
    $binaBulan = $this->riwayatBina->filter(fn ($r) => $r['t'] && $r['t']->gte(now()->startOfMonth()))->count();
@endphp
<div>
    <x-brief.hero :kicker="$user->jabatan?->nama.' · '.$user->jabatan?->unit?->nama" :title="$user->name" :back="route('pegawai')" />

    <x-brief.page class="lg:grid lg:grid-cols-3 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <div class="grid grid-cols-3 gap-2.5">
                <div class="b-card flex flex-col gap-0.5"><span class="text-xs text-muted">Hari ini</span><span class="font-bold {{ $st[1] }}">{{ $st[0] }}</span></div>
                <div class="b-card flex flex-col gap-0.5"><span class="text-xs text-muted">Skor 30 hari</span><span class="text-xl font-extrabold">{{ $p['skor'] }}</span></div>
                <div class="b-card flex flex-col gap-0.5"><span class="text-xs text-muted">Dibina bulan ini</span><span class="text-xl font-extrabold">{{ $binaBulan }}×</span></div>
            </div>

            <section class="b-card flex flex-col gap-3">
                <h2 class="b-h2">Tren 4 minggu</h2>
                <div class="flex h-36 items-end gap-4 px-2" role="img" aria-label="Skor mingguan">
                    @foreach ($p['minggu'] as $w)
                        @php $c = $w['v'] === null ? 'bg-line' : ($w['v'] >= 80 ? 'bg-green-600' : ($w['v'] >= 70 ? 'bg-gold-500' : 'bg-red-700')); @endphp
                        <div class="flex flex-1 flex-col items-center justify-end gap-1">
                            <span class="text-xs font-bold">{{ $w['v'] ?? '—' }}</span>
                            <div class="w-full max-w-16 rounded-t-lg {{ $c }}" style="height: {{ max(4, ($w['v'] ?? 4) * 0.95) }}px"></div>
                            <span class="text-[11px] text-muted">{{ $w['l'] }}</span>
                        </div>
                    @endforeach
                </div>
                <p class="rounded-xl bg-surface p-3 text-[13px] leading-relaxed"><b>Analisis:</b> {{ app(\App\Services\EvaluasiService::class)->analisisPegawai($p) }}</p>
            </section>

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Tugas 7 hari terakhir</h2>
                @forelse ($this->tugas as $t)
                    <div class="flex items-start justify-between gap-2 border-b border-line py-1.5 text-[13px] last:border-0">
                        <div class="min-w-0"><div class="truncate font-semibold">{{ $t->judul }}</div><div class="text-xs text-muted">{{ $t->tanggal->translatedFormat('D j M') }} · tenggat {{ $t->tenggat }} · {{ $t->sumberLabel() }}</div></div>
                        <x-brief.status :tone="$t->status === 'tuntas' ? 'green' : ($t->status === 'dilaporkan' ? 'navy' : ($t->status === 'dikembalikan' ? 'red' : 'gray'))">{{ \App\Models\Tugas::STATUS[$t->status] }}</x-brief.status>
                    </div>
                @empty
                    <span class="text-xs text-muted">Belum ada tugas.</span>
                @endforelse
            </section>
        </div>

        <div class="flex flex-col gap-3 lg:gap-5">
            <section class="b-card flex flex-col gap-1.5 text-[13px]">
                <div><span class="text-muted">NIP:</span> {{ $user->nip ?? '—' }} · {{ $user->status_kepegawaian }}</div>
                <div><span class="text-muted">Atasan langsung:</span> {{ $user->jabatan?->atasan?->nama ?? '—' }}</div>
                <div><span class="text-muted">Pemegang atasan:</span> {{ $user->atasanUser()?->name ?? '—' }}</div>
                @if ($this->siap)
                    <div class="mt-1 rounded-lg bg-surface px-2.5 py-1.5 text-xs"><b>SIAP {{ $this->siap->waktu->format('H.i') }}:</b> {{ $this->siap->lokasiTeks() }}</div>
                    <span class="text-[10px] text-muted">Lokasi per orang hanya terlihat oleh atasan langsung dan Kadis; akses ini tercatat di log audit.</span>
                @endif
            </section>

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Riwayat pembinaan</h2>
                @forelse ($this->riwayatBina as $r)
                    <div class="flex gap-3 border-b border-line pb-1.5 text-xs last:border-0"><span class="w-12 shrink-0 font-bold text-muted">{{ $r['t']?->translatedFormat('j M') }}</span><span>{{ $r['isi'] }}</span></div>
                @empty
                    <span class="text-xs text-muted">Belum pernah masuk kelompok pembinaan.</span>
                @endforelse
            </section>

            @if ($user->riwayatJabatan->count())
                <section class="b-card flex flex-col gap-1.5">
                    <h2 class="b-h2">Riwayat jabatan</h2>
                    @foreach ($user->riwayatJabatan as $rj)
                        <div class="text-xs"><b>{{ $rj->jabatan->nama }}</b><br><span class="text-muted">{{ $rj->mulai->translatedFormat('j M Y') }} – {{ $rj->selesai?->translatedFormat('j M Y') ?? 'sekarang' }}</span></div>
                    @endforeach
                </section>
            @endif

            @if ($this->bolehBina())
                <div class="grid grid-cols-2 gap-2">
                    <button wire:click="buka('teguran')" class="b-btn border border-red-200 bg-white text-red-700">Tegur</button>
                    <button wire:click="buka('arahan')" class="b-btn-navy">Beri arahan</button>
                    <button wire:click="buka('dialog')" class="b-btn-outline col-span-2">Minta dialog kinerja</button>
                </div>
            @endif
        </div>
    </x-brief.page>

    <x-brief.sheet show="sheet" :judul="['teguran' => 'Teguran', 'arahan' => 'Arahan', 'dialog' => 'Permintaan dialog kinerja ke atasan langsung'][$aksi] ?? ''">
        <label class="b-label" for="pesan">Isi pesan (dapat diedit)</label>
        <textarea id="pesan" wire:model="pesan" rows="6" class="b-input"></textarea>
        @error('pesan')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
        <p class="mt-2 text-[11px] text-muted">Pembinaan kedinasan, bukan hukuman disiplin. Proses disiplin formal tetap mengikuti PP No. 94/2021.</p>
        <div class="mt-3 grid grid-cols-2 gap-2">
            <button type="button" @click="open = false" class="b-btn-outline">Batal</button>
            <button type="button" wire:click="kirim" class="b-btn-navy">Kirim</button>
        </div>
    </x-brief.sheet>
</div>
