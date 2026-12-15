<?php

use App\Models\Arahan;
use App\Models\BebasTugas;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\Tugas;
use App\Models\User;
use App\Services\ArahanService;
use App\Services\TugasService;
use App\Support\Akses;
use App\Support\Jam;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Bagi tugas pagi untuk Eselon III / JF Madya dan Eselon IV / Ketua Tim (fitur sama).
 * Anggota = jabatan pejabat bawahan langsung (tugas melekat pada jabatan, kunci "j{id}")
 * + staf bawahan langsung (tugas melekat pada user, kunci "u{id}").
 * Pegawai yang bebas tugas hari ini tidak muncul sebagai penerima.
 */
new #[Title('Bagi Tugas')] class extends Component {
    use WithFileUploads;

    public const BARIS = ['judul' => '', 'pic' => '', 'tenggat' => '13.00', 'output' => ''];

    public const MIMES = 'pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,ppt,pptx';

    public string $arahanTim = '';
    public array $baris = [];
    /** Lampiran tugas khusus per baris (indeks sama dengan $baris). */
    public array $lampiran = [];
    public array $alihKe = [];

    public function mount(): void
    {
        $this->arahanTim = $this->arahan?->isi ?? '';
        $this->baris = [self::BARIS];
    }

    #[Computed]
    public function jabatan(): Jabatan
    {
        return Akses::jabatan();
    }

    /** Pegawai bawahan langsung yang bebas tugas hari ini (cuti / izin / sakit disetujui). */
    #[Computed]
    public function bebasHariIni(): Collection
    {
        $ids = $this->jabatan->stafLangsung()->pluck('id')
            ->merge($this->jabatan->pejabatBawahan()->map(fn ($j) => $j->pemegang()?->id)->filter());

        return BebasTugas::disetujui()->pada(today())->whereIn('user_id', $ids)->with('user.jabatan')->get();
    }

    /** @return Collection<string, array{key:string, nama:string, ket:string, user:?User, jabatan:?Jabatan, profil:?User}> */
    #[Computed]
    public function anggota(): Collection
    {
        $bebas = $this->bebasHariIni->pluck('user_id');
        $pejabat = $this->jabatan->pejabatBawahan()->load('pegawai', 'plh')
            ->map(function (Jabatan $j) use ($bebas) {
                $p = $j->pelaksana();
                if (! $p || ($bebas->contains($p->id) && ! $j->plhAktif())) {
                    return null; // jabatan kosong / pemegang bebas tugas tanpa Plh
                }

                return ['key' => 'j'.$j->id, 'nama' => $p->name.($j->plhAktif() ? ' (Plh)' : ''), 'ket' => $j->nama_tim ?: $j->nama, 'user' => null, 'jabatan' => $j, 'profil' => $p];
            })->filter();
        $staf = $this->jabatan->stafLangsung()->whereNotIn('id', $bebas)
            ->map(fn (User $u) => ['key' => 'u'.$u->id, 'nama' => $u->name, 'ket' => $u->jabatan?->nama ?? '', 'user' => $u, 'jabatan' => null, 'profil' => $u]);

        return $pejabat->concat($staf)->keyBy('key');
    }

    protected function target(?string $key): User|Jabatan|null
    {
        $a = $this->anggota[(string) $key] ?? null;

        return $a ? ($a['user'] ?? $a['jabatan']) : null;
    }

    /** Query tugas aktif hari ini milik seorang anggota (staf via user, pejabat via jabatan). */
    protected function tugasAnggota(string $key)
    {
        $id = (int) substr($key, 1);
        $q = Tugas::where('tanggal', today()->toDateString())->aktif();

        return $key[0] === 'u' ? $q->where('pic_user_id', $id) : $q->where('pic_jabatan_id', $id)->whereNull('pic_user_id');
    }

    /** @return array<string, int> jumlah tugas aktif hari ini per anggota */
    protected function hitungBeban(): array
    {
        $hari = today()->toDateString();
        $u = Tugas::where('tanggal', $hari)->aktif()->whereIn('pic_user_id', $this->anggota->pluck('user.id')->filter())
            ->selectRaw('pic_user_id, count(*) as n')->groupBy('pic_user_id')->pluck('n', 'pic_user_id');
        $j = Tugas::where('tanggal', $hari)->aktif()->whereNull('pic_user_id')->whereIn('pic_jabatan_id', $this->anggota->pluck('jabatan.id')->filter())
            ->selectRaw('pic_jabatan_id, count(*) as n')->groupBy('pic_jabatan_id')->pluck('n', 'pic_jabatan_id');

        return $this->anggota->mapWithKeys(fn ($a) => [$a['key'] => (int) ($a['user'] ? ($u[$a['user']->id] ?? 0) : ($j[$a['jabatan']->id] ?? 0))])->all();
    }

    #[Computed]
    public function beban(): array
    {
        return $this->hitungBeban();
    }

    #[Computed]
    public function arahan(): ?Arahan
    {
        return Arahan::where('tanggal', today()->toDateString())->where('pengirim_jabatan_id', $this->jabatan->id)->first();
    }

    #[Computed]
    public function arahanAtasan(): ?Arahan
    {
        return $this->jabatan->atasan_id ? Arahan::where('tanggal', today()->toDateString())->where('pengirim_jabatan_id', $this->jabatan->atasan_id)->with('pengirimJabatan')->first() : null;
    }

    /**
     * Instruksi prioritas Kadis untuk jabatan saya hari ini (ditampilkan sebagai informasi). Instruksi adalah
     * tugas dari atasan yang sudah ada di Hari Ini: dilaporkan dari sana atau diturunkan ke anggota lewat
     * "Tugas masuk"; tanggapan tercatat otomatis saat melapor atau meneruskan, lalu diverifikasi Kadis.
     */
    #[Computed]
    public function instruksi()
    {
        return InstruksiPrioritas::where('tujuan_jabatan_id', $this->jabatan->id)
            ->whereHas('arahan', fn ($q) => $q->where('tanggal', today()->toDateString()))->get();
    }

    /** Tugas akar tiap instruksi (milik jabatan saya), dengan rantai penerusannya. */
    #[Computed]
    public function tugasInstruksi()
    {
        return Tugas::whereIn('instruksi_id', $this->instruksi->pluck('id'))->where('pic_jabatan_id', $this->jabatan->id)->whereNull('pic_user_id')
            ->with(['picJabatan.pegawai', 'laporanTerakhir', 'anak.picUser', 'anak.picJabatan.pegawai', 'anak.laporanTerakhir', 'anak.anak.picUser', 'anak.anak.laporanTerakhir'])
            ->get()->keyBy('instruksi_id');
    }

    /** Tugas yang masuk ke jabatan saya (dari atasan/rutin) dan bisa diturunkan ke anggota. */
    #[Computed]
    public function masuk()
    {
        return Tugas::where('tanggal', today()->toDateString())->where('pic_jabatan_id', $this->jabatan->id)->whereNull('pic_user_id')
            ->whereIn('status', ['baru', 'dikembalikan'])->aktif()->with('pemberiJabatan')->orderBy('tenggat')->get();
    }

    #[Computed]
    public function khususHariIni()
    {
        $pejabatIds = $this->jabatan->pejabatBawahan()->pluck('id');

        return Tugas::where('tanggal', today()->toDateString())->where('pemberi_jabatan_id', $this->jabatan->id)
            ->where(fn ($q) => $q->whereNotNull('pic_user_id')->orWhere(fn ($w) => $w->whereNull('pic_user_id')->whereIn('pic_jabatan_id', $pejabatIds)))
            ->where('sumber', '!=', 'inisiatif')->whereNotNull('pemberi_user_id')->where('status', '!=', 'batal')
            ->with(['picUser', 'picJabatan.pegawai', 'laporanTerakhir', 'anak.picUser', 'anak.picJabatan.pegawai', 'anak.laporanTerakhir', 'anak.anak.picUser', 'anak.anak.laporanTerakhir'])
            ->latest()->get();
    }

    #[Computed]
    public function riwayat()
    {
        return Arahan::where('pengirim_jabatan_id', $this->jabatan->id)->where('tanggal', '<', today()->toDateString())
            ->with('pengirimUser')->orderByDesc('tanggal')->limit(7)->get();
    }

    public function tambahBaris(): void
    {
        $this->baris[] = self::BARIS;
    }

    public function hapusBaris(int $i): void
    {
        $lampiran = [];
        $j = 0;
        foreach (array_keys($this->baris) as $k) {
            if ($k === $i) {
                continue;
            }
            if (isset($this->lampiran[$k])) {
                $lampiran[$j] = $this->lampiran[$k];
            }
            $j++;
        }
        unset($this->baris[$i]);
        $this->baris = array_values($this->baris) ?: [self::BARIS];
        $this->lampiran = $lampiran;
        $this->resetValidation();
    }

    public function hapusLampiran(int $i): void
    {
        unset($this->lampiran[$i]);
    }

    public function alihkan(int $tugasId): void
    {
        $t = $this->masuk->firstWhere('id', $tugasId);
        $ke = $this->target($this->alihKe[$tugasId] ?? null);
        if (! $t || ! $ke) {
            Flux::toast(variant: 'warning', text: 'Pilih anggota tujuan terlebih dahulu.');

            return;
        }
        app(TugasService::class)->alihkan($t, $ke, $this->jabatan, auth()->user());
        unset($this->masuk, $this->beban, $this->khususHariIni);
        Flux::toast(variant: 'success', text: 'Tugas diturunkan ke '.($ke instanceof User ? $ke->name : $ke->nama).'.');
    }

    /** Ratakan: pindahkan tugas atasan yang belum dikerjakan dari anggota terberat ke anggota yang kosong. */
    public function ratakan(): void
    {
        $svc = app(TugasService::class);
        $n = 0;
        for ($loop = 0; $loop < 10; $loop++) {
            $beban = collect($this->hitungBeban());
            $kosong = $beban->filter(fn ($c) => $c === 0)->keys()->first();
            $berat = $beban->sortDesc()->keys()->first();
            if (! $kosong || ($beban[$berat] ?? 0) < 3) {
                break;
            }
            $t = $this->tugasAnggota($berat)->whereIn('sumber', ['atasan', 'prioritas'])->where('status', 'baru')->latest()->first();
            if (! $t) {
                break;
            }
            $svc->alihkan($t, $this->target($kosong), $this->jabatan, auth()->user());
            $n++;
        }
        unset($this->beban, $this->khususHariIni);
        Flux::toast(variant: $n ? 'success' : 'warning', text: $n ? "$n tugas dialihkan ke anggota yang kosong." : 'Tidak ada tugas atasan yang bisa dialihkan. Tambahkan tugas khusus untuk anggota yang kosong.');
    }

    public function bagikan(): void
    {
        $this->resetErrorBag();
        $this->validate([
            'arahanTim' => 'required|min:5|max:1000',
            'baris.*.judul' => 'nullable|max:250',
            'baris.*.pic' => 'required_with:baris.*.judul',
            'baris.*.tenggat' => ['nullable', 'regex:/^\d{2}[.:]\d{2}$/'],
            'baris.*.output' => 'nullable|max:250',
            'lampiran.*' => 'nullable|file|max:10240|mimes:'.self::MIMES,
        ], [
            'baris.*.pic.required_with' => 'Pilih penerima untuk tugas ini.',
            'lampiran.*.max' => 'Lampiran maksimal 10 MB.',
            'lampiran.*.mimes' => 'Lampiran harus PDF, gambar, Word, Excel, atau PowerPoint.',
        ], ['arahanTim' => 'arahan untuk tim']);
        foreach ($this->baris as $i => $b) {
            if (! empty($this->lampiran[$i]) && blank($b['judul'])) {
                $this->addError("baris.$i.judul", 'Isi uraian tugas untuk lampiran ini.');
            }
            if (filled($b['judul']) && ! $this->target($b['pic'])) {
                $this->addError("baris.$i.pic", 'Penerima tidak tersedia hari ini (bebas tugas atau bukan bawahan langsung).');
            }
        }
        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        $arahan = app(ArahanService::class)->kirim($this->jabatan, auth()->user(), $this->arahanTim, $this->arahanAtasan);
        $svc = app(TugasService::class);
        $n = 0;
        foreach ($this->baris as $i => $b) {
            if (blank($b['judul'])) {
                continue;
            }
            $ke = $this->target($b['pic']);
            $file = $this->lampiran[$i] ?? null;
            $tenggat = $b['tenggat'] ?: Jam::teks(Jam::kunciLaporan($ke instanceof User ? $ke->jabatan : $ke));
            $data = ['judul' => $b['judul'], 'tenggat' => str_replace(':', '.', $tenggat), 'output' => $b['output'] ?: null, 'arahan_id' => $arahan->id];
            if ($file) {
                $data['lampiran_path'] = $file->store('tugas-lampiran/'.now()->format('Y/m'), 'local');
                $data['lampiran_nama'] = mb_substr($file->getClientOriginalName(), 0, 250);
            }
            $ke instanceof User ? $svc->beriTugas($data, $this->jabatan, auth()->user(), $ke) : $svc->beriTugas($data, $this->jabatan, auth()->user(), null, $ke);
            $n++;
        }
        // Pejabat bawahan sudah diberi tahu oleh ArahanService; staf diberi tahu di sini
        foreach ($this->anggota->whereNotNull('user') as $a) {
            Notifikasi::kirim(null, $a['user'], 'Arahan tim dari '.$this->jabatan->nama, str($this->arahanTim)->limit(140), route('hari-ini'), 'arahan');
        }
        $this->baris = [self::BARIS];
        $this->lampiran = [];
        unset($this->arahan, $this->beban, $this->khususHariIni);
        Flux::toast(variant: 'success', text: 'Dibagikan ke '.$this->anggota->count().' anggota'.($n ? " · $n tugas khusus" : '').($arahan->terlambat ? ' (terlambat)' : ' · tepat waktu').'.');
    }
}; ?>

@php
    $jab = $this->jabatan;
    $a = $this->arahan;
    $tingkat = $jab->jenjang->tingkatArahan() ?? 'eselon4';
    $batas = \App\Support\Jam::batasArahan($tingkat);
    $teksBatas = \App\Support\Jam::teks('batas_'.$tingkat);
    $mulai = \App\Support\Jam::teks('batas_kadis');
    $anggota = $this->anggota;
    $beban = $this->beban;
    $maks = max(6, collect($beban)->max() ?? 0);
    $kosong = collect($beban)->filter(fn ($n) => $n === 0)->count();
    $grupPejabat = $anggota->whereNotNull('jabatan');
    $grupStaf = $anggota->whereNotNull('user');
    $opsi = function () use ($grupPejabat, $grupStaf, $beban) {
        $render = fn ($list) => $list->map(fn ($x) => '<option value="'.e($x['key']).'">'.e($x['nama']).' — '.e(\Illuminate\Support\Str::limit($x['ket'], 40)).' ('.($beban[$x['key']] ?? 0).' tugas)</option>')->implode('');
        if ($grupPejabat->isNotEmpty() && $grupStaf->isNotEmpty()) {
            return '<optgroup label="Eselon IV / Ketua Tim">'.$render($grupPejabat).'</optgroup><optgroup label="Staf">'.$render($grupStaf).'</optgroup>';
        }

        return $render($grupPejabat->concat($grupStaf));
    };
@endphp
<div>
    <x-brief.hero :kicker="\App\Support\Jam::tanggal().' · '.now()->format('H.i')" title="Bagi Tugas ke Anggota"
        :badge="$a ? ($a->otomatis ? 'Diteruskan otomatis '.$a->dikirim_at->format('H.i').($a->terlambat ? ' · tidak tepat waktu' : '') : ($a->terlambat ? 'Terkirim '.$a->dikirim_at->format('H.i').' · terlambat' : 'Tepat waktu ✓')) : 'Batas '.$teksBatas.' · '.\App\Support\Jam::sisa($batas)"
        :tone="$a ? ($a->terlambat ? 'red' : 'green') : (now()->gt($batas) ? 'red' : 'gold')">
        <div class="grid grid-cols-2 gap-1 rounded-xl bg-navy-700 p-1">
            <span class="rounded-lg bg-white px-2 py-2 text-center text-xs font-bold text-navy-900 lg:text-sm">Pagi · bagi tugas</span>
            <a href="{{ route('tim.verifikasi') }}" wire:navigate class="rounded-lg px-2 py-2 text-center text-xs font-bold text-navy-200 hover:text-white lg:text-sm">Sore · verifikasi</a>
        </div>
    </x-brief.hero>

    <x-brief.page class="lg:grid lg:grid-cols-2 lg:items-start">
        <div class="flex flex-col gap-3 lg:gap-5">
            @foreach ($this->instruksi as $ins)
                <section class="flex flex-col gap-2 rounded-2xl border-l-4 border-red-700 bg-white p-4 shadow-xs" wire:key="ins-{{ $ins->id }}">
                    <span class="b-kicker text-red-700">Instruksi prioritas Kadis · tindak lanjuti ≤ {{ $ins->batas_tanggap_at->format('H.i') }}</span>
                    <span class="text-[15px] font-semibold leading-snug">{{ $ins->isi }}</span>
                    @php $ti = $this->tugasInstruksi[$ins->id] ?? null; @endphp
                    <span class="text-xs text-muted">Tenggat {{ $ins->tenggat }}. Sudah ada di daftar tugas <a href="{{ route('hari-ini') }}" wire:navigate class="font-semibold text-navy-700 underline">Hari Ini</a>: laporkan dari sana atau turunkan ke anggota lewat Tugas masuk di bawah. Tanggapan tercatat saat Anda melapor atau meneruskan.</span>
                    @if ($ins->status === 'tuntas')
                        <div class="rounded-[10px] bg-green-100 px-3 py-2 text-xs font-bold text-green-800">Tuntas · diterima Kepala Dinas {{ $ins->tuntas_at->format('H.i') }}</div>
                    @elseif ($ins->ditanggapi_at)
                        <div class="rounded-[10px] bg-green-100 px-3 py-2 text-xs font-bold text-green-800">Ditindaklanjuti {{ $ins->ditanggapi_at->format('H.i') }}{{ $ins->tanggapTerlambat() ? ' · terlambat' : '' }} ✓</div>
                    @endif
                    @if ($ti)
                        <x-brief.jejak :tugas="$ti" />
                    @endif
                </section>
            @endforeach

            @if ($this->arahanAtasan)
                <section class="flex flex-col gap-1 rounded-2xl bg-navy-900 p-4 text-white">
                    <span class="b-kicker text-gold-500">Dari {{ $this->arahanAtasan->pengirimJabatan->nama }} · {{ $this->arahanAtasan->dikirim_at->format('H.i') }}{{ $this->arahanAtasan->otomatis ? ' · otomatis' : '' }}</span>
                    <span class="text-sm font-medium leading-relaxed">{{ $this->arahanAtasan->isi }}</span>
                </section>
            @else
                <section class="rounded-2xl border border-gold-200 bg-gold-50 p-3.5 text-xs text-gold-800">Arahan dari {{ $jab->atasan?->nama ?? 'atasan' }} belum diterima hari ini. Tugas rutin tetap berjalan.</section>
            @endif

            @if ($this->masuk->isNotEmpty())
                <section class="b-card flex flex-col gap-2.5">
                    <div><h2 class="b-h2">Tugas masuk untuk tim</h2><span class="b-sub">Dari atasan dan tupoksi jabatan. Turunkan ke anggota yang tepat.</span></div>
                    @foreach ($this->masuk as $t)
                        <div class="flex flex-col gap-2 rounded-xl border border-line p-3" wire:key="m-{{ $t->id }}">
                            <div class="flex flex-wrap items-center gap-1.5"><span class="text-sm font-semibold">{{ $t->judul }}</span><x-brief.tag :sumber="$t->sumber" /></div>
                            <span class="text-xs text-muted">Dari {{ $t->pemberiJabatan?->nama ?? '—' }} · tenggat {{ $t->tenggat }}
                                @if ($t->punyaLampiran()) · <a href="{{ route('tugas.lampiran', $t) }}" target="_blank" class="font-semibold text-navy-700 underline">lampiran</a>@endif</span>
                            <div class="flex gap-2">
                                <select wire:model="alihKe.{{ $t->id }}" class="b-input" aria-label="Anggota tujuan">
                                    <option value="">Pilih anggota…</option>
                                    {!! $opsi() !!}
                                </select>
                                <button type="button" wire:click="alihkan({{ $t->id }})" class="b-btn-navy shrink-0">Turunkan</button>
                            </div>
                        </div>
                    @endforeach
                </section>
            @endif

            <section class="b-card flex flex-col gap-2.5">
                <div class="flex items-baseline justify-between">
                    <h2 class="b-h2">Beban anggota hari ini</h2>
                    <span @class(['text-xs font-bold', 'text-red-700' => $kosong, 'text-green-800' => ! $kosong])>{{ $kosong ? $kosong.' anggota tanpa tugas' : 'Semua anggota punya tugas' }}</span>
                </div>
                @forelse ($anggota as $x)
                    @php $n = $beban[$x['key']] ?? 0; @endphp
                    <a href="{{ route('pegawai.profil', $x['profil']) }}" wire:navigate class="grid grid-cols-[minmax(0,11rem)_1fr_1.5rem] items-center gap-2.5 rounded-lg px-1 py-0.5 hover:bg-surface" data-anggota="{{ $x['key'] }}">
                        <span class="flex min-w-0 flex-col">
                            <span @class(['truncate text-[13px] font-semibold', 'text-red-700' => $n === 0])>{{ $x['nama'] }}</span>
                            @if ($x['jabatan'])<span class="truncate text-[11px] text-muted">{{ $x['ket'] }}</span>@endif
                        </span>
                        <x-brief.bar :pct="$n * 100 / $maks" :color="$n === 0 ? 'bg-red-700' : ($n >= 5 ? 'bg-navy-700' : 'bg-green-600')" />
                        <b class="text-right text-[13px]">{{ $n }}</b>
                    </a>
                @empty
                    <span class="text-xs text-muted">Belum ada bawahan langsung yang bertugas hari ini. Hubungi Admin Sekretariat bila struktur belum lengkap.</span>
                @endforelse
                @if ($kosong)
                    <button type="button" wire:click="ratakan" class="b-btn-outline border-navy-900 text-[13px]">Ratakan: alihkan tugas ke anggota yang kosong</button>
                @endif
            </section>

            @if ($this->bebasHariIni->isNotEmpty())
                <section class="b-card flex flex-col gap-2" data-bebas-hari-ini>
                    <div><h2 class="b-h2">Bebas tugas hari ini · {{ $this->bebasHariIni->count() }}</h2><span class="b-sub">Tidak menerima instruksi harian dan tidak dinilai.</span></div>
                    @foreach ($this->bebasHariIni as $b)
                        <div class="flex items-center justify-between gap-2 text-[13px]">
                            <span class="min-w-0 truncate"><b>{{ $b->user->name }}</b> <span class="text-xs text-muted">· {{ $b->user->jabatan?->nama }}</span></span>
                            <span class="b-chip shrink-0 bg-navy-50 text-navy-900">{{ $b->jenisLabel() }} s.d. {{ $b->sampai->translatedFormat('j M') }}</span>
                        </div>
                    @endforeach
                </section>
            @endif
        </div>

        <div class="flex flex-col gap-3 lg:gap-5">
            <section class="b-card flex flex-col gap-2.5">
                <label class="b-h2" for="arahanTim">Arahan untuk tim</label>
                <span class="b-sub">Wajib dikirim {{ $mulai }}–{{ $teksBatas }}, minimal arahan ini. Lewat batas, arahan atasan diteruskan otomatis ke bawahan dan tercatat tidak tepat waktu; bawahan tetap dapat mengerjakan tupoksinya.</span>
                <textarea id="arahanTim" wire:model="arahanTim" rows="2" class="b-input" placeholder="mis. Prioritaskan berkas mendekati SLA, lapor dengan bukti sebelum {{ \App\Support\Jam::teks('batas_laporan') }}."></textarea>
                @error('arahanTim')<p class="text-xs text-red-700">{{ $message }}</p>@enderror

                <h2 class="b-h2 mt-1">Tugas khusus hari ini</h2>
                @foreach ($baris as $i => $b)
                    <div class="flex flex-col gap-2 rounded-xl border border-line bg-surface/60 p-3" wire:key="r-{{ $i }}">
                        <input wire:model="baris.{{ $i }}.judul" class="b-input" placeholder="Uraian tugas">
                        @error("baris.$i.judul")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        <div class="grid grid-cols-5 gap-2">
                            <select wire:model="baris.{{ $i }}.pic" class="b-input col-span-3" aria-label="Penerima">
                                <option value="">Penerima…</option>
                                {!! $opsi() !!}
                            </select>
                            <input wire:model="baris.{{ $i }}.tenggat" class="b-input col-span-2" placeholder="Tenggat 13.00">
                        </div>
                        @error("baris.$i.pic")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        <input wire:model="baris.{{ $i }}.output" class="b-input" placeholder="Output (mis. izin terbit)">
                        {{-- Lampiran tugas (opsional): surat, format, contoh dokumen --}}
                        <div class="flex items-center gap-2">
                            @if (! empty($lampiran[$i]) && ! $errors->has("lampiran.$i"))
                                <span class="flex min-w-0 flex-1 items-center gap-1.5 rounded-lg border border-green-200 bg-green-50 px-2.5 py-2 text-xs font-semibold text-green-800">
                                    <flux:icon name="paper-clip" variant="micro" class="size-3.5 shrink-0" />
                                    <span class="truncate">{{ $lampiran[$i]->getClientOriginalName() }}</span>
                                    <button type="button" wire:click="hapusLampiran({{ $i }})" class="ms-auto shrink-0 text-red-700" aria-label="Hapus lampiran">✕</button>
                                </span>
                            @else
                                <label class="flex min-h-10 flex-1 cursor-pointer items-center gap-1.5 rounded-lg border border-dashed border-line-strong bg-white px-2.5 text-xs font-semibold text-navy-900 hover:border-navy-300">
                                    <flux:icon name="paper-clip" variant="micro" class="size-3.5" />
                                    <span wire:loading.remove wire:target="lampiran.{{ $i }}">Lampiran (opsional) · PDF/gambar/Office ≤ 10 MB</span>
                                    <span wire:loading wire:target="lampiran.{{ $i }}">Mengunggah…</span>
                                    <input type="file" wire:model="lampiran.{{ $i }}" class="sr-only" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.ppt,.pptx">
                                </label>
                            @endif
                            <button type="button" wire:click="hapusBaris({{ $i }})" class="shrink-0 px-2 text-xs font-bold text-red-700">Hapus</button>
                        </div>
                        @error("lampiran.$i")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                @endforeach
                <button type="button" wire:click="tambahBaris" class="min-h-10 rounded-xl border border-dashed border-line-strong text-[13px] font-bold text-navy-900">+ Tambah baris tugas</button>
                <button type="button" wire:click="bagikan" wire:loading.attr="disabled" class="b-btn-primary h-[50px] text-base">{{ $a ? 'Perbarui & bagikan' : 'Bagikan ke '.$anggota->count().' anggota' }}</button>
                @if ($a)<span class="text-xs font-semibold {{ $a->terlambat ? 'text-red-700' : 'text-green-800' }}">{{ $a->otomatis ? 'Arahan atasan diteruskan otomatis' : 'Arahan tim terkirim' }} {{ $a->dikirim_at->format('H.i') }}{{ $a->terlambat ? ' (tidak tepat waktu)' : '' }}{{ $a->diperbarui_at ? ' · diperbarui '.$a->diperbarui_at->format('H.i') : '' }}.</span>@endif
            </section>

            @if ($this->khususHariIni->isNotEmpty())
                <section class="b-card flex flex-col gap-2">
                    <h2 class="b-h2">Sudah dibagikan hari ini</h2>
                    @foreach ($this->khususHariIni as $t)
                        <div class="flex flex-col gap-1.5 border-b border-line pb-2 text-xs last:border-0 last:pb-0">
                            <div><div class="text-sm font-semibold">{{ $t->judul }}</div><div class="text-muted">tenggat {{ $t->tenggat }}{{ $t->output ? ' · output: '.$t->output : '' }}
                                @if ($t->punyaLampiran()) · <a href="{{ route('tugas.lampiran', $t) }}" target="_blank" class="font-semibold text-navy-700 underline" title="{{ $t->lampiran_nama }}">lampiran</a>@endif</div></div>
                            <x-brief.jejak :tugas="$t" ringkas />
                        </div>
                    @endforeach
                </section>
            @endif

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Riwayat arahan</h2>
                <span class="b-sub">Melekat pada jabatan — dapat dilihat pejabat berikutnya.</span>
                @forelse ($this->riwayat as $r)
                    <div class="border-b border-line py-2 text-xs last:border-0">
                        <div class="flex items-center justify-between font-semibold"><span>{{ $r->tanggal->translatedFormat('D, j M') }} · {{ $r->dikirim_at->format('H.i') }}{{ $r->otomatis ? ' · otomatis' : '' }}</span>
                            <x-brief.status :tone="$r->terlambat ? 'red' : 'green'">{{ $r->terlambat ? 'terlambat' : 'tepat' }}</x-brief.status></div>
                        <p class="mt-0.5 text-muted">{{ \Illuminate\Support\Str::limit($r->isi, 110) }}</p>
                        <p class="text-[11px] text-muted">oleh {{ $r->pengirimUser?->name ?? ($r->otomatis ? 'sistem (diteruskan otomatis)' : '—') }}</p>
                    </div>
                @empty
                    <span class="text-xs text-muted">Belum ada riwayat.</span>
                @endforelse
            </section>
        </div>
    </x-brief.page>
</div>
