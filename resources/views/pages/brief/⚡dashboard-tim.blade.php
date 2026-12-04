<?php

use App\Models\Arahan;
use App\Models\BebasTugas;
use App\Models\KelompokPembinaan;
use App\Models\Laporan;
use App\Models\RekapHarian;
use App\Models\Siap;
use App\Models\Tugas;
use App\Services\EvaluasiService;
use App\Support\Akses;
use App\Support\Jam;
use Carbon\CarbonInterface;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Dashboard tim untuk Eselon IV / Ketua Tim: kewajiban jabatan hari ini,
 * kondisi tiap anggota, tugas yang perlu tindakan, dan evaluasi periodik tim.
 * Lingkup = jabatan aktif beserta seluruh bawahannya (melekat pada jabatan).
 */
new #[Title('Dashboard Tim')] class extends Component {
    #[Url]
    public string $tab = 'harian';

    public function mount(): void
    {
        $this->svc()->segarkanHariIni();
    }

    protected function svc(): EvaluasiService
    {
        return app(EvaluasiService::class);
    }

    #[Computed]
    public function jabatan()
    {
        return Akses::jabatan();
    }

    #[Computed]
    public function lingkup(): array
    {
        return $this->jabatan->subtreeIds();
    }

    /** Anggota tim: pegawai aktif di bawah jabatan saya (tanpa saya sendiri). */
    #[Computed]
    public function anggota()
    {
        return $this->svc()->penerima($this->lingkup)->where('jabatan_id', '!=', $this->jabatan->id)->sortBy('name')->values();
    }

    #[Computed]
    public function ids(): array
    {
        return $this->anggota->pluck('id')->all();
    }

    /** Hari kerja terakhir (hari ini bila hari kerja). */
    #[Computed]
    public function hari(): CarbonInterface
    {
        $d = today();
        while (! Jam::hariKerja($d)) {
            $d = $d->subDay();
        }

        return $d;
    }

    #[Computed]
    public function rekap()
    {
        return RekapHarian::where('tanggal', $this->hari->toDateString())->whereIn('user_id', $this->ids)->get()->keyBy('user_id');
    }

    /** Anggota yang bebas tugas (cuti/izin/sakit disetujui) pada hari yang ditampilkan. */
    #[Computed]
    public function bebas()
    {
        return BebasTugas::disetujui()->pada($this->hari)->whereIn('user_id', $this->ids)->get()->keyBy('user_id');
    }

    #[Computed]
    public function siaps()
    {
        return Siap::where('tanggal', $this->hari->toDateString())->whereIn('user_id', $this->ids)->with('lokasiKerja')->get()->keyBy('user_id');
    }

    #[Computed]
    public function tugasHari()
    {
        return Tugas::where('tanggal', $this->hari->toDateString())->whereIn('pic_user_id', $this->ids)->aktif()->with('picUser')->orderBy('tenggat')->get();
    }

    /** Tugas belum selesai yang lewat tenggat atau dikembalikan verifikator. */
    #[Computed]
    public function perluTindakan()
    {
        $jam = $this->hari->isToday() ? now()->format('H.i') : '99.99';

        return $this->tugasHari->filter(fn ($t) => $t->status === 'dikembalikan' || ($t->status === 'baru' && $t->tenggat < $jam))->values();
    }

    #[Computed]
    public function menunggu()
    {
        return Laporan::whereIn('user_id', $this->ids)->where('verifikasi', 'menunggu')
            ->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');
    }

    #[Computed]
    public function ulang()
    {
        return $this->svc()->hitungUlang($this->ids, $this->hari);
    }

    /** Kewajiban jabatan saya hari ini menurut jadwal berjenjang. */
    #[Computed]
    public function kewajiban(): array
    {
        $jab = $this->jabatan;
        $tgl = $this->hari;
        $out = [];

        $siap = Siap::where('tanggal', $tgl->toDateString())->where('user_id', auth()->id())->first();
        $pemicu = Siap::perluTugas($jab) ? Siap::tugasPemicu(auth()->user(), $jab, $tgl) : null;
        $bSiap = Siap::batasUntuk($pemicu?->created_at, $tgl);
        if (! $siap && Siap::perluTugas($jab) && ! $pemicu) {
            // SIAP baru muncul setelah atasan menginstruksikan / meneruskan tugas pertama
            $out[] = ['SIAP saya', 'Menunggu tugas pertama dari '.($jab->atasan?->nama ?? 'atasan'), 'tunggu', route('hari-ini'), 'sun'];
        } else {
            $out[] = ['SIAP saya', $siap ? 'Terkonfirmasi '.$siap->waktu->format('H.i') : (now()->gt($bSiap) ? 'Belum SIAP · '.Jam::sisa($bSiap) : 'Batas '.$bSiap->format('H.i').' · '.Jam::sisa($bSiap)),
                $siap ? ($siap->waktu->lte($bSiap) ? 'ok' : 'telat') : (now()->gt($bSiap) ? 'telat' : 'tunggu'), route('hari-ini'), 'sun'];
        }

        $ar = Arahan::where('tanggal', $tgl->toDateString())->where('pengirim_jabatan_id', $jab->id)->first();
        $bAr = Jam::batas('batas_eselon4', $tgl);
        $out[] = ['Arahan & bagi tugas tim', $ar ? 'Terkirim '.$ar->dikirim_at->format('H.i').($ar->terlambat ? ' · lewat batas '.$bAr->format('H.i') : '') : (now()->gt($bAr) ? 'Belum dikirim · '.Jam::sisa($bAr) : 'Batas '.$bAr->format('H.i').' · '.Jam::sisa($bAr)),
            $ar ? ($ar->terlambat ? 'telat' : 'ok') : (now()->gt($bAr) ? 'telat' : 'tunggu'), route('tim.bagi'), 'user-group'];

        $masuk = Tugas::where('tanggal', $tgl->toDateString())->where('pic_jabatan_id', $jab->id)->whereNull('pic_user_id')
            ->whereIn('sumber', ['atasan', 'prioritas'])->where('status', 'baru')->aktif()->count();
        $out[] = ['Tugas dari atasan', $masuk ? $masuk.' belum diturunkan atau dilaporkan' : 'Semua sudah ditindaklanjuti', $masuk ? 'tunggu' : 'ok', route('tim.bagi'), 'inbox-arrow-down'];

        $nTunggu = (int) $this->menunggu->sum();
        $bVer = Jam::batas('batas_verifikasi', $tgl);
        $out[] = ['Verifikasi laporan', $nTunggu ? $nTunggu.' laporan menunggu · batas '.$bVer->format('H.i') : 'Tidak ada yang menunggu', $nTunggu ? (now()->gt($bVer) ? 'telat' : 'tunggu') : 'ok', route('tim.verifikasi'), 'check-badge'];

        $inis = Tugas::whereIn('pic_user_id', $this->ids)->where('status_inisiatif', 'menunggu')->count();
        $out[] = ['Usulan inisiatif', $inis ? $inis.' menunggu persetujuan Anda' : 'Tidak ada usulan baru', $inis ? 'tunggu' : 'ok', route('tim.verifikasi'), 'light-bulb'];

        return $out;
    }

    #[Computed]
    public function indikatorHari(): array
    {
        return $this->svc()->indikator($this->hari, $this->hari, $this->lingkup);
    }

    protected function periode(): array
    {
        if ($this->tab === 'mingguan') {
            $a = today()->startOfWeek();

            return [$a, $a->endOfWeek()->min(today()), $a->subWeek(), $a->subDay(), 'Minggu ini', 'Minggu lalu'];
        }
        $a = today()->startOfMonth();

        return [$a, today(), $a->subMonth(), $a->subDay(), today()->translatedFormat('F'), $a->subMonth()->translatedFormat('F')];
    }

    #[Computed]
    public function periodeData(): array
    {
        [$a, $b, $pa, $pb, $la, $lb] = $this->periode();
        $rentang = [];
        if ($this->tab === 'mingguan') {
            for ($i = 0; $i < 5; $i++) {
                $d = $a->addDays($i);
                $rentang[] = [$d, $d, $d->translatedFormat('D')];
            }
        } else {
            for ($w = 3; $w >= 0; $w--) {
                $s = today()->startOfWeek()->subWeeks($w);
                $rentang[] = [$s, $s->endOfWeek(), 'M'.(4 - $w)];
            }
        }
        $tren = [];
        foreach (['siap', 'lapor', 'tuntas', 'bukti'] as $k) {
            $tren[$k] = $this->svc()->tren($k, $rentang, $this->lingkup);
        }

        $per = RekapHarian::whereBetween('tanggal', [$a->toDateString(), $b->toDateString()])->whereIn('user_id', $this->ids)->get()->groupBy('user_id');
        $anggota = $this->anggota->map(function ($u) use ($per) {
            $r = $per[$u->id] ?? collect();

            return [
                'u' => $u, 'hari' => $r->count(), 'siap' => $r->where('siap', true)->count(), 'tepat' => $r->where('siap_tepat', true)->count(),
                'lapor' => $r->where('laporan', '>', 0)->count(), 'tugas' => (int) $r->sum('tugas_total'), 'tuntas' => (int) $r->sum('tugas_tuntas'),
                'ontime' => (int) $r->sum('tugas_tepat'), 'bukti' => (int) $r->sum('laporan_bukti'), 'laporan' => (int) $r->sum('laporan'),
                'tp' => $r->where('patuh', false)->count(), 'skor' => $r->count() ? (int) round($r->avg('skor')) : null,
            ];
        })->sortBy(fn ($x) => $x['skor'] ?? 101)->values();

        return [
            'la' => $la, 'lb' => $lb, 'tren' => $tren,
            // bentuk di tengah kalimat: "minggu ini" kecil, nama bulan tetap kapital
            'lak' => $this->tab === 'mingguan' ? mb_strtolower($la) : $la, 'lbk' => $this->tab === 'mingguan' ? mb_strtolower($lb) : $lb, 'anggota' => $anggota,
            'now' => $this->svc()->indikator($a, $b, $this->lingkup),
            'prev' => $this->svc()->indikator($pa, $pb, $this->lingkup),
            'nilai' => $this->svc()->nilaiBrief($a, $b, $this->lingkup),
            'hari' => RekapHarian::whereBetween('tanggal', [$a->toDateString(), $b->toDateString()])->whereIn('user_id', $this->ids)->distinct('tanggal')->count('tanggal'),
        ];
    }

    public function ekspor()
    {
        [$a, $b] = array_slice($this->periode(), 0, 2);

        return $this->svc()->eksporRekap($a, $b, $this->lingkup);
    }
}; ?>

@php
    $jab = $this->jabatan;
    $n = $this->anggota->count();
    $warna = ['ok' => 'text-green-800', 'dekat' => 'text-gold-800', 'jauh' => 'text-red-700'];
@endphp
<div>
    <x-brief.hero :kicker="\App\Support\Jam::tanggal($this->hari).' · '.now()->format('H.i').' · '.$n.' anggota'" :title="'Dashboard '.($jab->nama_tim ?: $jab->unit->nama)">
        <span class="text-xs text-navy-200">{{ $jab->nama }}{{ \App\Support\Akses::sebagaiPlh() ? ' (Plh)' : '' }} · lingkup tim dan seluruh bawahannya</span>
        <x-brief.tabs :tabs="['harian' => 'Hari ini', 'mingguan' => 'Minggu ini', 'bulanan' => 'Bulan ini']" :active="$tab" />
    </x-brief.hero>

    <x-brief.page>
    @if ($n === 0)
        <x-brief.kosong icon="user-group" judul="Belum ada anggota tim">
            Jabatan {{ $jab->nama }} belum memiliki pegawai bawahan yang aktif. Hubungi Admin untuk menempatkan pegawai lewat Master Pegawai.
        </x-brief.kosong>
    @elseif ($tab === 'harian')
        @php
            $rek = $this->rekap;
            $siaps = $this->siaps;
            $tugas = $this->tugasHari;
            $ind = $this->indikatorHari;
            $selesai = $tugas->whereIn('status', ['dilaporkan', 'tuntas'])->count();
            $tp = $rek->where('patuh', false);
            $lewatLapor = ! $this->hari->isToday() || now()->gte(\App\Support\Jam::batas('batas_laporan'));
            $ikonStatus = ['ok' => ['check-circle', 'text-green-600'], 'tunggu' => ['clock', 'text-gold-700'], 'telat' => ['exclamation-circle', 'text-red-700']];
        @endphp

        @if (! $this->hari->isToday())
            <div class="rounded-2xl border border-line bg-white p-3 text-[13px] text-muted">Hari ini bukan hari kerja. Data yang tampil adalah hari kerja terakhir, {{ \App\Support\Jam::tanggal($this->hari) }}.</div>
        @else
            <section class="b-card flex flex-col gap-2.5">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="b-h2">Kewajiban jabatan hari ini</h2>
                    <span class="text-xs text-muted"><b class="text-ink">{{ collect($this->kewajiban)->where(2, 'ok')->count() }} dari {{ count($this->kewajiban) }}</b> beres</span>
                </div>
                <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-5">
                    @foreach ($this->kewajiban as [$judul, $ket, $st, $url, $ikon])
                        <a href="{{ $url }}" wire:navigate @class(['flex items-start gap-2.5 rounded-xl border p-3 hover:border-navy-300', 'border-line' => $st === 'ok', 'border-gold-300 bg-gold-50' => $st === 'tunggu', 'border-red-200 bg-red-50' => $st === 'telat'])>
                            <flux:icon :name="$ikonStatus[$st][0]" class="mt-0.5 size-5 shrink-0 {{ $ikonStatus[$st][1] }}" />
                            <div class="flex min-w-0 flex-col gap-0.5"><span class="text-[13px] font-bold leading-tight">{{ $judul }}</span><span class="text-xs leading-snug text-muted">{{ $ket }}</span></div>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif

        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-5">
            <div class="b-card flex flex-col gap-1">
                <span class="text-xs font-semibold text-muted">Konfirmasi SIAP</span>
                <span class="text-2xl font-extrabold">{{ $siaps->count() }}<span class="text-sm font-semibold text-muted"> / {{ $rek->filter(fn ($x) => $x->siap || $x->siap_wajib)->count() }}</span></span>
                <span class="text-xs font-semibold {{ $warna[$ind['siap']['status']] }}">{{ $rek->where('siap_tepat', true)->count() }} tepat waktu · {{ $siaps->filter(fn ($s) => $s->statusLokasi() === 'luar' && $s->lat !== null)->count() }} luar area</span>
                @if ($this->bebas->isNotEmpty() || $rek->where('siap', false)->where('siap_wajib', false)->isNotEmpty())
                    <span class="text-[11px] text-muted">{{ $rek->where('siap', false)->where('siap_wajib', false)->count() }} menunggu tugas atasan · {{ $this->bebas->count() }} bebas tugas</span>
                @endif
            </div>
            <div class="b-card flex flex-col gap-1">
                <span class="text-xs font-semibold text-muted">Sudah melapor</span>
                <span class="text-2xl font-extrabold">{{ $rek->where('laporan', '>', 0)->count() }}<span class="text-sm font-semibold text-muted"> / {{ $n }}</span></span>
                <span class="text-xs font-semibold text-muted">{{ $rek->sum('laporan') }} laporan · {{ $rek->sum('laporan_bukti') }} berbukti</span>
            </div>
            <div class="b-card flex flex-col gap-1">
                <span class="text-xs font-semibold text-muted">Tugas selesai</span>
                <span class="text-2xl font-extrabold">{{ $selesai }}<span class="text-sm font-semibold text-muted"> / {{ $tugas->count() }}</span></span>
                <span class="text-xs font-semibold {{ $this->perluTindakan->isEmpty() ? 'text-green-800' : 'text-red-700' }}">{{ $this->perluTindakan->count() }} lewat tenggat / dikembalikan</span>
            </div>
            <a href="{{ route('tim.verifikasi') }}" wire:navigate @class(['b-card flex flex-col gap-1', 'border-red-200' => $tp->isNotEmpty()])>
                <span class="text-xs font-semibold text-muted">Tidak patuh</span>
                <span @class(['text-2xl font-extrabold', 'text-red-700' => $tp->isNotEmpty()])>{{ $tp->count() }}<span class="text-sm font-semibold text-muted"> orang</span></span>
                <span class="text-xs font-semibold text-muted">{{ $lewatLapor ? 'Hasil sampai batas laporan' : 'Sementara s.d. '.now()->format('H.i') }}</span>
            </a>
        </div>

        <div class="grid gap-3 lg:grid-cols-3 lg:items-start lg:gap-5">
            <section class="b-card flex flex-col gap-1 lg:col-span-2">
                <div class="mb-1 flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="b-h2">Anggota tim hari ini</h2>
                    <span class="text-xs text-muted">Ketuk nama untuk profil & dialog kinerja</span>
                </div>
                <div class="hidden grid-cols-[minmax(0,1.5fr)_minmax(0,1.5fr)_minmax(0,1fr)_3rem_2.5rem_minmax(0,1.1fr)] gap-3 border-b border-line pb-1.5 text-[11px] font-bold text-muted lg:grid">
                    <span>Pegawai</span><span>SIAP</span><span>Tugas</span><span class="text-right">Lapor</span><span class="text-right">Skor</span><span>Status</span>
                </div>
                @php
                    $baris = $this->anggota->map(function ($u) use ($rek, $siaps, $tugas) {
                        $t = $tugas->where('pic_user_id', $u->id);
                        $r = $rek[$u->id] ?? null;

                        return ['u' => $u, 'r' => $r, 's' => $siaps[$u->id] ?? null, 'total' => $t->count(), 'selesai' => $t->whereIn('status', ['dilaporkan', 'tuntas'])->count(),
                            'telat' => $this->perluTindakan->where('pic_user_id', $u->id)->count(), 'menunggu' => (int) ($this->menunggu[$u->id] ?? 0), 'ulang' => (int) ($this->ulang[$u->id] ?? 0)];
                    })->sortBy(fn ($b) => [($b['r'] && ! $b['r']->patuh) ? 0 : 1, -$b['telat'], $b['u']->name])->values();
                @endphp
                @foreach ($baris as $b)
                    @php
                        $u = $b['u']; $r = $b['r']; $s = $b['s'];
                        $pct = $b['total'] ? round($b['selesai'] * 100 / $b['total']) : 0;
                        $lok = $s?->statusLokasi();
                    @endphp
                    <a href="{{ route('pegawai.profil', $u) }}" wire:navigate class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1.5 border-b border-line py-2.5 last:border-0 hover:bg-surface lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1.5fr)_minmax(0,1fr)_3rem_2.5rem_minmax(0,1.1fr)] lg:rounded-lg lg:px-1">
                        <div class="flex min-w-0 items-center gap-2.5">
                            <flux:avatar :name="$u->name" size="xs" />
                            <div class="flex min-w-0 flex-col"><span class="truncate text-[13px] font-semibold">{{ $u->name }}</span><span class="truncate text-[11px] text-muted">{{ $u->jabatan->nama }}</span></div>
                        </div>
                        {{-- Status (HP: kanan atas; desktop: kolom terakhir) --}}
                        <div class="flex justify-end lg:order-last lg:justify-start">
                            @if ($bt = $this->bebas[$u->id] ?? null)
                                <span class="b-chip bg-navy-50 text-navy-900">Bebas tugas · {{ $bt->jenisLabel() }}</span>
                            @elseif ($r && ! $r->patuh)
                                <span class="b-chip bg-red-50 text-red-700">{{ \App\Models\KelompokPembinaan::KATEGORI[$r->kategori] ?? 'Tidak patuh' }}{{ $b['ulang'] > 1 ? ' · '.$b['ulang'].'×' : '' }}</span>
                            @elseif ($b['telat'])
                                <span class="b-chip bg-gold-50 text-gold-800">{{ $b['telat'] }} lewat tenggat</span>
                            @elseif (! $s && $r && ! $r->siap_wajib)
                                <span class="b-chip bg-surface text-muted">Menunggu tugas</span>
                            @elseif (! $s)
                                <span class="b-chip bg-surface text-muted">Belum SIAP</span>
                            @else
                                <span class="b-chip bg-green-50 text-green-800">Sesuai jadwal</span>
                            @endif
                        </div>
                        <div class="col-span-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs lg:contents">
                            <span class="flex min-w-0 items-center gap-1.5">
                                <span @class(['size-2 shrink-0 rounded-full', 'bg-green-600' => $lok === 'radius', 'bg-navy-700' => $lok === 'dinas', 'bg-red-700' => $lok === 'luar', 'bg-line' => ! $s])></span>
                                <span class="truncate" title="{{ $s?->lokasiTeks() }}">{{ $s ? $s->waktu->format('H.i').' · '.match ($lok) { 'radius' => $s->lokasiKerja?->nama ?? 'Kantor', 'dinas' => 'Dinas luar', default => $s->lat === null ? 'Tanpa lokasi' : 'Luar area' } : '—' }}</span>
                            </span>
                            <span class="flex min-w-24 flex-1 items-center gap-2 lg:flex-none">
                                <x-brief.bar :pct="$pct" :color="$pct >= 80 ? 'bg-green-600' : ($b['telat'] ? 'bg-red-700' : 'bg-gold-500')" class="flex-1" />
                                <b class="shrink-0">{{ $b['selesai'] }}/{{ $b['total'] }}</b>
                            </span>
                            <span class="lg:text-right" title="Laporan hari ini (menunggu verifikasi)">{{ $r?->laporan ?? 0 }}{{ $b['menunggu'] ? ' ('.$b['menunggu'].')' : '' }}<span class="lg:hidden"> laporan</span></span>
                            <b class="lg:text-right">{{ $r?->skor ?? '—' }}<span class="font-normal text-muted lg:hidden"> skor</span></b>
                        </div>
                    </a>
                @endforeach
                <span class="pt-1 text-[11px] text-muted">Titik: hijau di kantor/MPP · biru dinas luar · merah luar area. Angka dalam kurung = laporan menunggu verifikasi Anda.</span>
            </section>

            <div class="flex flex-col gap-3 lg:gap-5">
                <section class="b-card flex flex-col gap-2.5">
                    <div class="flex items-baseline justify-between"><h2 class="b-h2">Perlu tindakan</h2><span class="text-xs font-bold {{ $this->perluTindakan->isEmpty() ? 'text-green-800' : 'text-red-700' }}">{{ $this->perluTindakan->count() }} tugas</span></div>
                    @forelse ($this->perluTindakan->take(6) as $t)
                        <div class="flex items-start gap-2.5 border-b border-line pb-2 last:border-0 last:pb-0">
                            <span class="b-chip mt-0.5 shrink-0 {{ $t->status === 'dikembalikan' ? 'bg-gold-50 text-gold-800' : 'bg-red-50 text-red-700' }}">{{ $t->status === 'dikembalikan' ? 'Kembali' : $t->tenggat }}</span>
                            <div class="flex min-w-0 flex-col"><span class="text-[13px] font-semibold leading-snug">{{ $t->judul }}</span>
                                <span class="text-[11px] text-muted">{{ $t->picUser?->name }} · {{ $t->sumberLabel() }}{{ $t->status === 'baru' && $this->hari->isToday() ? ' · '.\App\Support\Jam::sisa(\App\Support\Jam::pada($t->tenggat)) : '' }}</span></div>
                        </div>
                    @empty
                        <span class="text-[13px] text-green-800">Tidak ada tugas yang lewat tenggat.</span>
                    @endforelse
                    @if ($this->perluTindakan->count() > 6)<span class="text-xs text-muted">+ {{ $this->perluTindakan->count() - 6 }} tugas lainnya</span>@endif
                    <a href="{{ route('tim.bagi') }}" wire:navigate class="b-btn-outline">Alihkan atau bagi ulang</a>
                </section>

                @php
                    $beban = $baris->map(fn ($b) => [$b['u']->name, $b['total']])->sortByDesc(1)->values();
                    $rata = $n ? $beban->avg(1) : 0;
                    $bmax = max(1, $beban->max(1));
                    $berat = $beban->filter(fn ($x) => $x[1] >= max(3, $rata * 1.5))->count();
                    $kosong = $beban->where(1, 0)->count();
                @endphp
                <section class="b-card flex flex-col gap-2">
                    <div class="flex items-baseline justify-between"><h2 class="b-h2">Sebaran beban</h2><span class="text-xs text-muted">rata-rata {{ number_format($rata, 1, ',', '.') }} tugas</span></div>
                    <span class="text-[13px]">
                        @if ($berat || $kosong)
                            <b>{{ $berat }} anggota</b> memegang beban jauh di atas rata-rata{{ $kosong ? ', '.$kosong.' anggota belum punya tugas' : '' }}. Ratakan agar tidak bergantung pada satu orang.
                        @else
                            Beban tugas hari ini cukup merata.
                        @endif
                    </span>
                    @foreach ($beban->take(8) as [$nama, $jml])
                        <div class="grid grid-cols-[minmax(0,7rem)_1fr_1.5rem] items-center gap-2 text-xs">
                            <span class="truncate text-muted">{{ \Illuminate\Support\Str::of($nama)->before(',')->limit(18) }}</span>
                            <x-brief.bar :pct="$jml * 100 / $bmax" :color="$jml === 0 ? 'bg-gold-500' : ($jml >= max(3, $rata * 1.5) ? 'bg-navy-700' : 'bg-green-600')" h="h-2.5" />
                            <b class="text-right">{{ $jml }}</b>
                        </div>
                    @endforeach
                    @if ($beban->count() > 8)<span class="text-[11px] text-muted">+ {{ $beban->count() - 8 }} anggota lainnya</span>@endif
                </section>
            </div>
        </div>

        <section class="b-card flex flex-col gap-3">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="b-h2">Indikator tim hari ini</h2>
                <span class="text-xs text-muted"><b class="text-ink">{{ collect($ind)->where('status', 'ok')->count() }} dari 8</b> mencapai target · termasuk arahan Anda</span>
            </div>
            <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-4 xl:grid-cols-8">
                @foreach ($ind as $k => $d)
                    <div class="flex flex-col items-center gap-1.5 rounded-xl border border-line p-2.5 text-center" title="{{ $d['rumus'] }} · sumber: {{ $d['sumber'] }}">
                        <x-brief.donut :pct="$d['pct']" :status="$d['status']" size="64" />
                        <span class="text-[11px] font-bold leading-tight">{{ $d['label'] }}</span>
                        <span class="text-[10px] text-muted">{{ $d['a'] }}/{{ $d['b'] }} · target {{ $d['target'] }}%</span>
                    </div>
                @endforeach
            </div>
        </section>
    @else
        @php
            $p = $this->periodeData;
            $komp = collect($p['now'])->map(fn ($v, $k) => ['k' => $k, 'nama' => $v['label'], 'now' => $v['pct'], 'prev' => $p['prev'][$k]['pct'], 'd' => $v['pct'] - $p['prev'][$k]['pct'], 'ok' => $v['status'] === 'ok', 'target' => $v['target']]);
            $label = ['siap' => 'Konfirmasi SIAP', 'lapor' => 'Pegawai melapor', 'tuntas' => 'Tuntas tepat waktu', 'bukti' => 'Laporan berbukti'];
            $perhatian = $p['anggota']->filter(fn ($a) => $a['tp'] >= \App\Models\Pengaturan::int('aturan.ulang_teguran'));
            $rec = $komp->where('ok', false)->sortBy(fn ($c) => $c['now'] - $c['target'])->take(3)->values();
        @endphp
        <section class="flex flex-col gap-1 rounded-2xl bg-navy-900 p-4 text-white lg:p-6">
            <span class="b-kicker text-gold-500">{{ $tab === 'mingguan' ? 'Bahan evaluasi tim hari Jumat' : 'Bahan penilaian SKP & dialog kinerja' }}</span>
            <span class="text-lg font-bold">{{ $komp->where('ok', true)->count() }} dari 8 indikator tim tercapai {{ $p['lak'] }}</span>
            <span class="text-xs text-navy-200">Dihitung dari {{ $n }} anggota dan {{ $p['hari'] }} hari kerja, dibandingkan dengan {{ $p['lbk'] }}. {{ $perhatian->count() ? $perhatian->count().' anggota perlu pembinaan.' : 'Tidak ada anggota yang berulang tidak patuh.' }}</span>
        </section>

        <div class="grid gap-3 lg:grid-cols-2 lg:gap-5">
            <section class="b-card flex flex-col gap-1">
                <h2 class="b-h2 mb-1">Perbandingan dengan {{ $p['lbk'] }}</h2>
                <div class="grid grid-cols-[1fr_3.5rem_3.5rem_3.5rem] gap-2 border-b border-line pb-1.5 text-[11px] font-bold text-muted"><span>Indikator</span><span class="text-right">{{ $p['la'] }}</span><span class="text-right">{{ $p['lb'] }}</span><span class="text-right">Selisih</span></div>
                @foreach ($komp as $c)
                    <div class="grid grid-cols-[1fr_3.5rem_3.5rem_3.5rem] items-center gap-2 border-b border-line py-2 text-[13px] last:border-0" title="Target {{ $c['target'] }}%">
                        <span>{{ $c['nama'] }}</span>
                        <b class="text-right {{ $c['ok'] ? 'text-green-800' : 'text-gold-800' }}">{{ $c['now'] }}%</b>
                        <span class="text-right text-muted">{{ $c['prev'] }}%</span>
                        <b class="text-right {{ $c['d'] >= 0 ? 'text-green-800' : 'text-red-700' }}">{{ $c['d'] > 0 ? '+' : '' }}{{ $c['d'] }}</b>
                    </div>
                @endforeach
            </section>

            <section class="b-card flex flex-col gap-3">
                <h2 class="b-h2">{{ $tab === 'mingguan' ? 'Tren per hari' : 'Tren per minggu' }}</h2>
                <div class="grid grid-cols-2 gap-3">
                    @foreach ($p['tren'] as $k => $bars)
                        <div class="flex flex-col gap-1.5 rounded-xl border border-line p-3">
                            <div class="flex justify-between text-[11px]"><b>{{ $label[$k] }}</b><span class="text-muted">target {{ $p['now'][$k]['target'] }}%</span></div>
                            <div class="flex h-24 items-end gap-1.5" role="img" aria-label="Tren {{ $label[$k] }}">
                                @foreach ($bars as $b)
                                    <div class="flex flex-1 flex-col items-center justify-end gap-0.5">
                                        <span class="text-[10px] font-bold">{{ $b['v'] ?? '—' }}</span>
                                        <div class="w-full rounded-t {{ $b['v'] === null ? 'bg-line' : ($b['v'] >= $p['now'][$k]['target'] ? 'bg-green-600' : 'bg-gold-500') }}" style="height: {{ max(3, ($b['v'] ?? 3) * 0.7) }}px"></div>
                                        <span class="text-[10px] text-muted">{{ $b['label'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        </div>

        <section class="b-card flex flex-col gap-1">
            <div class="mb-1 flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="b-h2">Rekap anggota {{ $p['lak'] }}</h2>
                <span class="text-xs text-muted">Diurutkan dari skor terendah</span>
            </div>
            <div class="hidden grid-cols-[minmax(0,2fr)_repeat(5,minmax(0,1fr))_3rem] gap-3 border-b border-line pb-1.5 text-[11px] font-bold text-muted lg:grid">
                <span>Pegawai</span><span class="text-right">SIAP</span><span class="text-right">Melapor</span><span class="text-right">Tugas tuntas</span><span class="text-right">Tepat waktu</span><span class="text-right">Tidak patuh</span><span class="text-right">Skor</span>
            </div>
            @foreach ($p['anggota'] as $a)
                @php $tepatPct = $a['tugas'] ? round($a['ontime'] * 100 / $a['tugas']) : null; @endphp
                <a href="{{ route('pegawai.profil', $a['u']) }}" wire:navigate class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 border-b border-line py-2.5 last:border-0 hover:bg-surface lg:grid-cols-[minmax(0,2fr)_repeat(5,minmax(0,1fr))_3rem] lg:rounded-lg lg:px-1">
                    <div class="flex min-w-0 items-center gap-2.5">
                        <flux:avatar :name="$a['u']->name" size="xs" />
                        <div class="flex min-w-0 flex-col"><span class="truncate text-[13px] font-semibold">{{ $a['u']->name }}</span><span class="truncate text-[11px] text-muted">{{ $a['u']->jabatan->nama }}</span></div>
                    </div>
                    <b @class(['text-right text-sm lg:order-last', 'text-red-700' => ($a['skor'] ?? 100) < 60, 'text-gold-800' => ($a['skor'] ?? 100) >= 60 && $a['skor'] < 80, 'text-green-800' => ($a['skor'] ?? 0) >= 80])>{{ $a['skor'] ?? '—' }}</b>
                    <div class="col-span-2 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-muted lg:contents lg:text-ink">
                        <span class="lg:text-right">{{ $a['siap'] }}/{{ $a['hari'] }}<span class="lg:hidden"> SIAP</span></span>
                        <span class="lg:text-right">{{ $a['lapor'] }}/{{ $a['hari'] }}<span class="lg:hidden"> melapor</span></span>
                        <span class="lg:text-right">{{ $a['tuntas'] }}/{{ $a['tugas'] }}<span class="lg:hidden"> tuntas</span></span>
                        <span class="lg:text-right">{{ $tepatPct === null ? '—' : $tepatPct.'%' }}<span class="lg:hidden"> tepat waktu</span></span>
                        <span @class(['lg:text-right', 'font-bold text-red-700' => $a['tp'] >= \App\Models\Pengaturan::int('aturan.ulang_teguran')])>{{ $a['tp'] }}×<span class="lg:hidden"> tidak patuh</span></span>
                    </div>
                </a>
            @endforeach
        </section>

        <div class="grid gap-3 lg:grid-cols-2 lg:gap-5">
            <section class="b-card flex flex-col gap-3">
                <div class="flex justify-between"><h2 class="b-h2">Nilai BRIEF tim</h2><span class="text-xs text-muted">skor 0–100</span></div>
                <div class="grid grid-cols-5 gap-2">
                    @foreach ($p['nilai'] as $h => [$nama, $skor, $kompNilai])
                        <div class="flex flex-col items-center gap-0.5 rounded-xl bg-navy-900 py-2.5 text-white" title="{{ $kompNilai }}">
                            <span class="text-lg font-extrabold text-gold-500">{{ $h }}</span><span class="text-base font-bold">{{ $skor }}</span><span class="text-[10px] text-navy-200">{{ $nama }}</span>
                        </div>
                    @endforeach
                </div>
                <span class="text-[11px] text-muted">Arahkan kursor ke kotak untuk melihat komponen penilaiannya.</span>
            </section>

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">{{ $tab === 'mingguan' ? 'Agenda tim minggu depan' : 'Agenda tim bulan depan' }}</h2>
                @forelse ($rec as $i => $c)
                    <div class="flex gap-2 text-[13px]"><span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-gold-500 text-[11px] font-bold text-navy-900">{{ $i + 1 }}</span>Naikkan {{ strtolower($c['nama']) }} dari {{ $c['now'] }}% ke target {{ $c['target'] }}%.</div>
                @empty
                    <span class="text-[13px] text-green-800">Seluruh indikator tim tercapai. Pertahankan dan beri apresiasi anggota.</span>
                @endforelse
                @foreach ($perhatian->take(3) as $a)
                    <div class="flex gap-2 text-[13px]"><flux:icon name="chat-bubble-left-right" class="size-5 shrink-0 text-red-700" />Bina {{ $a['u']->name }}: tidak patuh {{ $a['tp'] }}× {{ $p['lak'] }}.</div>
                @endforeach
                <button wire:click="ekspor" class="b-btn-outline mt-2 w-fit"><flux:icon name="arrow-down-tray" class="size-4" /> Ekspor rekap tim (CSV)</button>
            </section>
        </div>
    @endif
    </x-brief.page>
</div>
