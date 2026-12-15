<?php

use App\Models\Arahan;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\PesanLangsung;
use App\Support\Akses;
use App\Support\Jam;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Kepatuhan Berjenjang')] class extends Component {
    #[Url]
    public string $tab = 'e3';
    public bool $sheet = false;
    public ?int $target = null;
    public string $jenis = 'teguran';
    public string $pesan = '';
    public string $konteks = '';

    #[Computed]
    public function baris(): array
    {
        $tgl = today()->toDateString();
        $mingguIni = [today()->startOfWeek()->toDateString(), $tgl];
        if ($this->tab === 'pr') {
            return InstruksiPrioritas::whereHas('arahan', fn ($q) => $q->where('tanggal', $tgl))->with('tujuan')->get()->map(function ($i) {
                $late = $i->tanggapTerlambat();
                $status = $i->ditanggapi_at ? 'Ditanggapi '.$i->ditanggapi_at->format('H.i').($late ? ' · terlambat '.(int) $i->batas_tanggap_at->diffInMinutes($i->ditanggapi_at).' menit' : ' · tepat waktu') : 'Belum ditanggapi · batas '.$i->batas_tanggap_at->format('H.i');
                if ($i->status === 'tuntas') {
                    $status .= ' · tuntas '.$i->tuntas_at->format('H.i');
                }

                return ['jab' => $i->tujuan, 'status' => $status, 'note' => $i->isi.' · tenggat '.$i->tenggat, 'late' => $late || ! $i->ditanggapi_at, 'waktu' => $i->ditanggapi_at];
            })->all();
        }
        $jenjang = $this->tab === 'e3' ? ['eselon3', 'jf_madya'] : ['eselon4', 'jf_muda'];
        $batas = Jam::batas($this->tab === 'e3' ? 'batas_eselon3' : 'batas_eselon4');
        $jabs = Jabatan::whereIn('jenjang', $jenjang)->where('aktif', true)->with('pegawai', 'atasan')->orderBy('urutan')->get();
        $arahan = Arahan::where('tanggal', $tgl)->whereIn('pengirim_jabatan_id', $jabs->pluck('id')->merge($jabs->pluck('atasan_id')))->get()->keyBy('pengirim_jabatan_id');
        $telatMinggu = Arahan::whereBetween('tanggal', $mingguIni)->whereIn('pengirim_jabatan_id', $jabs->pluck('id'))->where('terlambat', true)
            ->selectRaw('pengirim_jabatan_id, count(*) as n')->groupBy('pengirim_jabatan_id')->pluck('n', 'pengirim_jabatan_id');

        return $jabs->map(function ($j) use ($arahan, $batas, $telatMinggu) {
            $a = $arahan[$j->id] ?? null;
            $late = ! $a ? now()->gt($batas) : $a->terlambat;
            $status = match (true) {
                ! $a => now()->gt($batas) ? 'Belum mengirim' : 'Belum mengirim · batas '.$batas->format('H.i'),
                $a->otomatis => 'Tidak memberi tugas · arahan atasan diteruskan otomatis '.$a->dikirim_at->format('H.i').($a->terlambat ? ' · tidak tepat waktu' : ' · tidak dinilai (bebas tugas / jabatan kosong)'),
                default => 'Terkirim '.$a->dikirim_at->format('H.i').($a->terlambat ? ' · terlambat '.(int) $a->batas_at->diffInMinutes($a->dikirim_at).' menit' : ' · tepat waktu'),
            };
            $n = $telatMinggu[$j->id] ?? 0;
            $note = [];
            if ($n) {
                $note[] = 'Terlambat '.$n.'× minggu ini';
            }
            if ($this->tab === 'e4') {
                $aa = $arahan[$j->atasan_id] ?? null;
                if (! $aa) {
                    $note[] = 'Arahan atasan belum diterima';
                } elseif ($aa->terlambat) {
                    $note[] = 'Arahan atasan terlambat '.$aa->dikirim_at->format('H.i');
                }
            }
            $note[] = $j->stafLangsung()->count().' staf · '.$j->pejabatBawahan()->count().' pejabat bawahan';

            return ['jab' => $j, 'status' => $status, 'note' => implode(' · ', $note), 'late' => $late, 'waktu' => $a?->dikirim_at];
        })->all();
    }

    #[Computed]
    public function terkirim()
    {
        return PesanLangsung::where('pengirim_jabatan_id', Akses::jabatan()?->id)->whereDate('created_at', today())->pluck('jenis', 'penerima_jabatan_id');
    }

    public function buka(int $jabatanId): void
    {
        $row = collect($this->baris)->first(fn ($r) => $r['jab']->id === $jabatanId);
        abort_unless($row, 404);
        $this->target = $jabatanId;
        $this->konteks = $row['status'];
        $this->isiTemplate();
        $this->sheet = true;
    }

    public function updatedJenis(): void
    {
        $this->isiTemplate();
    }

    protected function isiTemplate(): void
    {
        $j = Jabatan::find($this->target);
        $s = mb_strtolower($this->konteks);
        $this->pesan = $this->jenis === 'teguran'
            ? "Bapak/Ibu {$j->nama}, {$s}. Ini berdampak pada tugas tim di bawah Bapak/Ibu. Mohon diperbaiki mulai besok dan disampaikan kendalanya bila ada."
            : "Bapak/Ibu {$j->nama}, mohon segera dikirim hari ini, lalu pastikan seluruh tim menerima tugas dengan output dan tenggat yang jelas. Laporkan kepada saya bila ada hambatan.";
    }

    public function kirim(): void
    {
        $this->validate(['pesan' => 'required|min:10|max:1000', 'jenis' => 'in:teguran,arahan']);
        $j = Jabatan::with('atasan')->findOrFail($this->target);
        $tembusan = $j->atasan && $j->atasan->jenjang->value !== 'kadis' ? $j->atasan : null;
        PesanLangsung::create([
            'jenis' => $this->jenis, 'pengirim_jabatan_id' => Akses::jabatan()?->id, 'pengirim_user_id' => auth()->id(),
            'penerima_jabatan_id' => $j->id, 'tembusan_jabatan_id' => $tembusan?->id, 'isi' => $this->pesan,
            'kanal' => 'brief+wa', 'konteks' => $this->tab === 'pr' ? 'Instruksi prioritas' : 'Arahan berjenjang: '.$this->konteks,
        ]);
        // WA dikirim dari pesan langsung (isi lengkap + tembusan); notifikasi pendamping tidak dicerminkan
        Notifikasi::tanpaWa(function () use ($j, $tembusan) {
            Notifikasi::kirim($j, null, ($this->jenis === 'teguran' ? 'Teguran' : 'Arahan').' dari Kepala Dinas', str($this->pesan)->limit(140), route('pesan'), $this->jenis);
            if ($tembusan) {
                Notifikasi::kirim($tembusan, null, 'Tembusan: '.$this->jenis.' kepada '.$j->nama, str($this->pesan)->limit(140), route('pesan'), 'tembusan');
            }
        });
        $this->sheet = false;
        unset($this->terkirim);
        Flux::toast(variant: 'success', text: ucfirst($this->jenis).' terkirim ke '.$j->nama.($tembusan ? ' · tembusan '.$tembusan->nama : '').'.');
    }
}; ?>

@php
    $rows = $this->baris;
    $ok = collect($rows)->where('late', false)->count();
    $batasJam = $tab === 'e3' ? \App\Support\Jam::teks('batas_eselon3') : \App\Support\Jam::teks('batas_eselon4');
    $X = fn ($t) => max(0, min(100, (($t->hour * 60 + $t->minute) - 420) / 120 * 100));
    $dlX = $tab !== 'pr' ? $X(\App\Support\Jam::pada($batasJam)) : 0;
@endphp
<div>
    <x-brief.hero :kicker="\App\Support\Jam::tanggal().' · '.now()->format('H.i')" title="Kepatuhan Berjenjang" :back="route('dashboard')">
        <x-brief.tabs :tabs="['e3' => 'Eselon III · '.\App\Support\Jam::teks('batas_eselon3'), 'e4' => 'Eselon IV · '.\App\Support\Jam::teks('batas_eselon4'), 'pr' => 'Prioritas']" :active="$tab" />
    </x-brief.hero>

    <x-brief.page>
        <section class="b-card flex flex-col gap-3">
            <div>
                <h2 class="text-lg font-bold">{{ $ok }} dari {{ count($rows) }} {{ $tab === 'pr' ? 'ditanggapi tepat waktu' : 'tepat waktu' }}</h2>
                <span class="b-sub">{{ $tab === 'e3' ? 'Sekretaris, Kabid, dan JF Ahli Madya · arahan ke Eselon IV dan Ketua Tim' : ($tab === 'e4' ? 'Kasubbag dan Ketua Tim (JF Ahli Muda) · tugas ke staf' : 'Tanggapan wajib ≤ '.\App\Models\Pengaturan::int('menit.tanggap_prioritas').' menit, lalu laporan tindak lanjut sesuai tenggat') }}</span>
            </div>
            @if ($tab !== 'pr')
                <div class="relative mt-2 h-12" role="img" aria-label="Garis waktu jam kirim 07.00 sampai 09.00">
                    <div class="absolute top-5 right-0 left-0 h-2 rounded-full bg-red-50"></div>
                    <div class="absolute top-5 left-0 h-2 rounded-full bg-green-100" style="width: {{ $dlX }}%"></div>
                    <div class="absolute top-2 h-8 w-0.5 bg-navy-900" style="left: {{ $dlX }}%"></div>
                    @foreach ($rows as $r)
                        <span class="absolute top-[14px] size-3.5 -translate-x-1/2 rounded-full border-2 {{ $r['late'] ? 'border-red-700' : 'border-green-600' }} {{ $r['waktu'] ? ($r['late'] ? 'bg-red-700' : 'bg-green-600') : 'bg-white' }}"
                              style="left: {{ $r['waktu'] ? $X($r['waktu']) : 98 }}%" title="{{ $r['jab']->nama }}"></span>
                    @endforeach
                    <span class="absolute -bottom-1 left-0 text-[10px] text-muted">07.00</span>
                    <span class="absolute -bottom-1 -translate-x-1/2 text-[10px] font-bold" style="left: {{ $dlX }}%">{{ $batasJam }}</span>
                    <span class="absolute right-0 -bottom-1 text-[10px] text-muted">09.00</span>
                </div>
            @endif
        </section>

        <div class="grid gap-2.5 lg:grid-cols-2 lg:gap-4">
            @forelse ($rows as $r)
                @php $sent = $this->terkirim[$r['jab']->id] ?? null; @endphp
                <section @class(['b-card flex flex-col gap-1.5', 'border-red-200' => $r['late']])>
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex min-w-0 flex-col">
                            <span class="text-sm font-bold">{{ $r['jab']->nama }}</span>
                            <span class="text-xs text-muted">{{ $r['jab']->pemegang()?->name ?? 'kosong' }}</span>
                        </div>
                        <span class="b-chip {{ $r['late'] ? 'bg-red-50 text-red-700' : 'bg-green-100 text-green-800' }}">{{ $r['late'] ? 'Perlu tindakan' : 'Tepat' }}</span>
                    </div>
                    <span @class(['text-[13px] font-semibold', 'text-red-700' => $r['late'], 'text-green-800' => ! $r['late']])>{{ $r['status'] }}</span>
                    <span class="text-xs text-muted">{{ $r['note'] }}</span>
                    @if ($r['late'])
                        <button wire:click="buka({{ $r['jab']->id }})" @class(['mt-1 w-fit rounded-[10px] px-3 py-1.5 text-xs font-bold', 'bg-green-100 text-green-800' => $sent, 'border border-red-200 text-red-700' => ! $sent])>
                            {{ $sent ? ($sent === 'teguran' ? 'Ditegur ✓' : 'Diarahkan ✓') : 'Tegur / arahkan' }}
                        </button>
                    @endif
                </section>
            @empty
                <x-brief.kosong judul="Tidak ada data hari ini" class="lg:col-span-2">Belum ada instruksi prioritas hari ini.</x-brief.kosong>
            @endforelse
        </div>
        <p class="text-[11px] text-muted">Teguran dan arahan dikirim sebagai pesan langsung di BRIEF (dan diteruskan ke WhatsApp dinas bila gateway aktif). Atasan langsung mendapat tembusan. Teguran di BRIEF adalah pembinaan kedinasan, bukan hukuman disiplin PP 94/2021.</p>
        <a href="{{ route('pegawai') }}" wire:navigate class="b-btn-outline w-fit">Pantau semua pegawai</a>
    </x-brief.page>

    <x-brief.sheet show="sheet" judul="Pesan langsung Kepala Dinas">
        @if ($target)
            <div class="mb-3 text-sm font-bold">{{ \App\Models\Jabatan::find($target)?->nama }}</div>
            <div class="mb-3 flex gap-2">
                @foreach (['teguran' => 'Teguran', 'arahan' => 'Arahan'] as $k => $v)
                    <button type="button" wire:click="$set('jenis', '{{ $k }}')" @class(['b-pill', 'b-pill-on' => $jenis === $k, 'b-pill-off' => $jenis !== $k])>{{ $v }}</button>
                @endforeach
            </div>
            <label class="b-label" for="pesan">Isi pesan (dapat diedit)</label>
            <textarea id="pesan" wire:model="pesan" rows="6" class="b-input"></textarea>
            @error('pesan')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
            <div class="mt-3 grid grid-cols-2 gap-2">
                <button type="button" @click="open = false" class="b-btn-outline">Batal</button>
                <button type="button" wire:click="kirim" class="b-btn-danger">Kirim</button>
            </div>
        @endif
    </x-brief.sheet>
</div>
