<?php

use App\Models\AnalisaBrief;
use App\Models\Arahan;
use App\Models\Jabatan;
use App\Models\Pengaturan;
use App\Models\User;
use App\Services\ArahanService;
use App\Services\EvaluasiService;
use App\Support\Akses;
use App\Support\Jam;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Arahan Kepala Dinas')] class extends Component {
    public string $umum = '';
    public array $instruksi = [];

    public function mount(): void
    {
        $a = $this->arahan;
        if ($a) {
            $this->umum = $a->isi;
            $this->instruksi = $a->instruksi->map(fn ($i) => ['id' => $i->id, 'isi' => $i->isi, 'tujuan_jabatan_id' => $i->tujuan_jabatan_id, 'tenggat' => $i->tenggat])->all();
        }
    }

    #[Computed]
    public function arahan(): ?Arahan
    {
        return Arahan::where('tanggal', today()->toDateString())->where('pengirim_jabatan_id', Akses::jabatan()->id)->with('instruksi.tujuan')->first();
    }

    /** Tugas akar tiap instruksi hari ini beserta rantai penerusannya (dipantau Kadis). */
    #[Computed]
    public function tugasInstruksi()
    {
        $ids = $this->arahan?->instruksi->pluck('id') ?? collect();

        return \App\Models\Tugas::whereIn('instruksi_id', $ids)->whereNull('induk_id')
            ->with(['picJabatan.pegawai', 'picJabatan.plh', 'laporanTerakhir', 'anak.picUser', 'anak.picJabatan.pegawai', 'anak.laporanTerakhir',
                'anak.anak.picUser', 'anak.anak.picJabatan.pegawai', 'anak.anak.laporanTerakhir', 'anak.anak.anak.picUser', 'anak.anak.anak.laporanTerakhir'])
            ->get()->keyBy('instruksi_id');
    }

    /** Hasil analisa AI Nilai BRIEF yang dijadikan agenda arahan hari ini (dari Dashboard Akuntabilitas). */
    #[Computed]
    public function agendaBrief()
    {
        return AnalisaBrief::where('agenda_tanggal', today()->toDateString())->where('lingkup', 'kantor')->whereNotNull('kesimpulan')
            ->get()->sortBy(fn ($a) => strpos('BRIEF', $a->huruf))->values();
    }

    /** Sisipkan upaya teratas satu nilai BRIEF ke teks arahan umum (Kadis tetap dapat menyuntingnya). */
    public function sisipkanAgenda(int $id): void
    {
        $a = $this->agendaBrief->firstWhere('id', $id);
        if (! $a) {
            return;
        }
        $teks = 'Fokus '.EvaluasiService::NILAI[$a->huruf][0].': '.collect($a->upaya)->take(2)->implode(' ');
        $this->umum = trim($this->umum."\n".$teks);
    }

    #[Computed]
    public function tujuanOpsi()
    {
        // Pejabat yang bebas tugas hari ini (tanpa Plh) tidak muncul sebagai penerima instruksi
        return Jabatan::whereIn('jenjang', ['eselon3', 'jf_madya', 'eselon4', 'jf_muda'])->where('aktif', true)->with('pegawai')
            ->orderByRaw("case jenjang when 'eselon3' then 0 when 'jf_madya' then 1 else 2 end")->orderBy('urutan')
            ->get(['id', 'nama', 'jenjang', 'plh_user_id', 'plh_mulai', 'plh_sampai'])
            ->reject(fn ($j) => $j->bebasTugasHariIni() !== null)->values();
    }

    #[Computed]
    public function riwayat()
    {
        return Arahan::where('pengirim_jabatan_id', Akses::jabatan()->id)->where('tanggal', '<', today()->toDateString())
            ->with('pengirimUser', 'instruksi.tujuan')->orderByDesc('tanggal')->limit(7)->get();
    }

    #[Computed]
    public function kaskade(): array
    {
        $e3 = Jabatan::whereIn('jenjang', ['eselon3', 'jf_madya'])->pluck('id');
        $e4 = Jabatan::whereIn('jenjang', ['eselon4', 'jf_muda'])->pluck('id');
        $a = Arahan::where('tanggal', today()->toDateString())->get();

        return [
            [$a->whereIn('pengirim_jabatan_id', $e3)->count(), $e3->count(), 'Eselon III / JF Madya', Jam::teks('batas_eselon3')],
            [$a->whereIn('pengirim_jabatan_id', $e4)->count(), $e4->count(), 'Eselon IV / Ketua Tim', Jam::teks('batas_eselon4')],
        ];
    }

    public function tambah(): void
    {
        if (count($this->instruksi) < Pengaturan::int('aturan.maks_prioritas')) {
            $this->instruksi[] = ['id' => null, 'isi' => '', 'tujuan_jabatan_id' => '', 'tenggat' => '12.00'];
        }
    }

    public function hapus(int $i): void
    {
        $it = $this->instruksi[$i] ?? null;
        if ($it && ! empty($it['id']) && $this->arahan?->instruksi->firstWhere('id', $it['id'])?->ditanggapi_at) {
            Flux::toast(variant: 'warning', text: 'Instruksi sudah ditanggapi, tidak dapat dihapus.');

            return;
        }
        unset($this->instruksi[$i]);
        $this->instruksi = array_values($this->instruksi);
    }

    public function kirim(): void
    {
        $this->validate([
            'umum' => 'required|min:10|max:1000',
            'instruksi' => 'array|max:'.Pengaturan::int('aturan.maks_prioritas'),
            'instruksi.*.isi' => 'required|min:5|max:500',
            'instruksi.*.tujuan_jabatan_id' => 'required|exists:jabatans,id',
            'instruksi.*.tenggat' => ['required', 'regex:/^\d{2}[.:]\d{2}$/'],
        ], [], ['umum' => 'arahan umum', 'instruksi.*.isi' => 'isi instruksi', 'instruksi.*.tujuan_jabatan_id' => 'tujuan', 'instruksi.*.tenggat' => 'tenggat']);

        $svc = app(ArahanService::class);
        $arahan = $svc->kirim(Akses::jabatan(), auth()->user(), $this->umum);
        $svc->instruksi($arahan, array_map(fn ($i) => ['tenggat' => str_replace(':', '.', $i['tenggat'])] + $i, $this->instruksi));
        unset($this->arahan, $this->tugasInstruksi);
        $this->mount();
        Flux::toast(variant: 'success', text: 'Arahan terkirim ke seluruh pegawai.');
    }
}; ?>

@php
    $a = $this->arahan;
    $batas = \App\Support\Jam::batas('batas_kadis');
    $penerima = \App\Models\User::where('aktif', true)->whereNotNull('jabatan_id')->count() - 1;
@endphp
<div>
    <x-brief.hero :kicker="\App\Support\Jam::tanggal().' · '.now()->format('H.i')" title="Arahan Kepala Dinas"
        :badge="$a ? ($a->otomatis ? 'Otomatis '.$a->dikirim_at->format('H.i') : ($a->terlambat ? 'Terkirim '.$a->dikirim_at->format('H.i').' · terlambat' : 'Terkirim '.$a->dikirim_at->format('H.i').' ✓')) : 'Kirim sebelum '.\App\Support\Jam::teks('batas_kadis')"
        :tone="$a ? ($a->terlambat ? 'red' : 'green') : 'gold'" />

    <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start">
        <form wire:submit="kirim" class="flex flex-col gap-3 lg:col-span-3 lg:gap-5">
            @if ($this->agendaBrief->isNotEmpty())
                <section class="flex flex-col gap-2.5 rounded-2xl border border-green-200 bg-green-50 p-4" data-test="agenda-brief">
                    <div class="flex items-center gap-2"><flux:icon name="sparkles" class="size-4 text-green-800" /><h2 class="b-h2 text-green-800">Agenda dari Nilai BRIEF</h2></div>
                    <span class="text-xs text-green-800">Anda tandai dari Dashboard Akuntabilitas. Sisipkan ke arahan umum lalu sesuaikan kalimatnya.</span>
                    @foreach ($this->agendaBrief as $ag)
                        <div class="flex flex-col gap-1.5 rounded-xl bg-white p-3" wire:key="agenda-{{ $ag->id }}">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-bold">{{ $ag->huruf }} · {{ \App\Services\EvaluasiService::NILAI[$ag->huruf][0] }} <span class="font-semibold text-muted">({{ $ag->skor }})</span></span>
                                <button type="button" wire:click="sisipkanAgenda({{ $ag->id }})" class="b-btn-outline min-h-8 px-3 text-xs">Sisipkan</button>
                            </div>
                            @foreach ($ag->upaya as $i => $u)
                                <div class="flex gap-2 text-xs leading-relaxed"><b class="text-green-800">{{ $i + 1 }}.</b><span>{{ $u }}</span></div>
                            @endforeach
                        </div>
                    @endforeach
                </section>
            @endif
            <section class="b-card flex flex-col gap-2">
                <label class="b-h2" for="umum">Arahan umum</label>
                <span class="b-sub">Arah dan semangat kerja hari ini untuk seluruh pegawai. Tidak perlu merinci tugas.</span>
                <textarea id="umum" wire:model="umum" rows="4" class="b-input" placeholder="mis. Pekan ini fokus kita: tidak ada izin yang lewat SLA…"></textarea>
                @error('umum')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
            </section>

            <section class="b-card flex flex-col gap-2.5">
                <div class="flex items-baseline justify-between">
                    <h2 class="b-h2">Instruksi prioritas</h2>
                    <span class="text-xs font-semibold text-muted">Opsional · maks. {{ \App\Models\Pengaturan::int('aturan.maks_prioritas') }}</span>
                </div>
                <span class="b-sub">Hanya untuk hal penting yang harus segera ditindaklanjuti. Pejabat tujuan wajib menanggapi dalam {{ \App\Models\Pengaturan::int('menit.tanggap_prioritas') }} menit. Instruksi menjadi tugas pejabat tujuan: dilaporkan sendiri atau diteruskan ke bawahan, lalu laporannya Anda verifikasi di Verifikasi Laporan.</span>
                @foreach ($instruksi as $i => $it)
                    @php $ins = ! empty($it['id']) ? $a?->instruksi->firstWhere('id', $it['id']) : null; @endphp
                    <div class="flex flex-col gap-2 rounded-xl border-l-4 border-red-700 bg-red-50/50 p-3" wire:key="ins-{{ $i }}">
                        <textarea wire:model="instruksi.{{ $i }}.isi" rows="2" class="b-input" placeholder="Isi instruksi"></textarea>
                        @error("instruksi.$i.isi")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        <div class="grid grid-cols-3 gap-2">
                            <select wire:model="instruksi.{{ $i }}.tujuan_jabatan_id" class="b-input col-span-2" aria-label="Kepada">
                                <option value="">Kepada…</option>
                                @foreach ($this->tujuanOpsi as $o)<option value="{{ $o->id }}">{{ $o->nama }}</option>@endforeach
                            </select>
                            <input wire:model="instruksi.{{ $i }}.tenggat" class="b-input" placeholder="12.00" aria-label="Tenggat">
                        </div>
                        @error("instruksi.$i.tujuan_jabatan_id")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        <div class="flex items-center justify-between gap-2 text-xs">
                            @if ($ins)
                                <span @class(['font-semibold', 'text-green-800' => $ins->ditanggapi_at && ! $ins->tanggapTerlambat(), 'text-red-700' => $ins->tanggapTerlambat()])>
                                    @if ($ins->status === 'tuntas') Tuntas · Anda terima {{ $ins->tuntas_at->format('H.i') }}
                                    @elseif ($ins->ditanggapi_at) Ditanggapi {{ $ins->ditanggapi_at->format('H.i') }}{{ $ins->tanggapTerlambat() ? ' · terlambat' : '' }}
                                    @else Belum ditanggapi · batas {{ $ins->batas_tanggap_at->format('H.i') }} @endif
                                </span>
                            @else <span class="text-muted">Belum dikirim</span> @endif
                            <button type="button" wire:click="hapus({{ $i }})" class="font-bold text-red-700">Hapus</button>
                        </div>
                        @if ($ins && ($ti = $this->tugasInstruksi[$ins->id] ?? null))
                            {{-- Pantau: diteruskan ke bawahan atau dilaporkan sendiri --}}
                            <div class="rounded-lg bg-white px-2.5 py-2">
                                <x-brief.jejak :tugas="$ti" />
                                @if (\App\Models\Laporan::where('tujuan_jabatan_id', \App\Support\Akses::jabatan()->id)->where('verifikasi', 'menunggu')->whereIn('tugas_id', $ti->rantai()->pluck('id'))->exists())
                                    <a href="{{ route('tim.verifikasi') }}" wire:navigate class="mt-1.5 inline-block text-xs font-bold text-navy-700 underline">Laporan menunggu verifikasi Anda →</a>
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
                @if (count($instruksi) < \App\Models\Pengaturan::int('aturan.maks_prioritas'))
                    <button type="button" wire:click="tambah" class="min-h-11 rounded-xl border border-dashed border-line-strong text-[13px] font-bold text-navy-900">+ Tambah instruksi prioritas</button>
                @endif
            </section>

            <section class="rounded-2xl border border-gold-200 bg-gold-50 p-3.5 text-xs leading-relaxed text-gold-800">
                <b>Tugas tupoksi berjalan berjenjang tanpa perlu dirinci Kadis:</b> bila belum dikirim sampai pukul {{ \App\Support\Jam::teks('batas_kadis') }}, arahan umum otomatis terkirim atas nama Kepala Dinas. Eselon III dan JF Madya memberi tugas {{ \App\Support\Jam::teks('batas_kadis') }}–{{ \App\Support\Jam::teks('batas_eselon3') }}, Eselon IV dan Ketua Tim ≤ {{ \App\Support\Jam::teks('batas_eselon4') }}, semua pegawai SIAP {{ \App\Support\Jam::teks('buka_siap') }}–{{ \App\Support\Jam::teks('batas_siap') }}.
            </section>

            <div class="sticky bottom-16 z-10 -mx-4 flex flex-col gap-2 border-t border-line bg-white px-4 py-3 lg:static lg:mx-0 lg:rounded-2xl lg:border">
                @if ($a)
                    <div class="flex items-start gap-2 rounded-[10px] bg-green-100 px-3 py-2 text-xs font-semibold text-green-800">
                        <flux:icon name="check-circle" variant="mini" class="size-4 shrink-0" />
                        {{ $a->otomatis ? 'Arahan umum otomatis terkirim' : 'Terkirim' }} {{ $a->dikirim_at->format('H.i') }} ke {{ $penerima }} pegawai{{ $a->diperbarui_at ? ' · diperbarui '.$a->diperbarui_at->format('H.i') : '' }}. {{ $a->instruksi->count() }} instruksi prioritas wajib ditanggapi.
                    </div>
                @endif
                <button type="submit" class="b-btn-navy h-[50px] w-full text-base" wire:loading.attr="disabled">{{ $a ? 'Perbarui Arahan' : 'Kirim Arahan' }}</button>
            </div>
        </form>

        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <section class="b-card flex flex-col gap-3">
                <h2 class="b-h2">Arahan berjenjang hari ini</h2>
                @foreach ($this->kaskade as [$n, $tot, $lbl, $jam])
                    <div class="flex flex-col gap-1">
                        <div class="flex justify-between text-xs"><span class="font-semibold">{{ $lbl }} · ≤ {{ $jam }}</span><b>{{ $n }}/{{ $tot }}</b></div>
                        <x-brief.bar :pct="$tot ? $n * 100 / $tot : 0" :color="$n === $tot ? 'bg-green-600' : 'bg-gold-500'" />
                    </div>
                @endforeach
                <a href="{{ route('kepatuhan') }}" wire:navigate class="text-xs font-bold text-green-600">Lihat kepatuhan berjenjang →</a>
            </section>

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Riwayat arahan jabatan ini</h2>
                <span class="b-sub">Melekat pada jabatan Kepala Dinas, termasuk arahan pejabat sebelumnya.</span>
                @forelse ($this->riwayat as $r)
                    <div class="border-b border-line py-2 text-xs last:border-0">
                        <div class="flex justify-between font-semibold"><span>{{ $r->tanggal->translatedFormat('D, j M') }} · {{ $r->dikirim_at->format('H.i') }}</span>
                            @if ($r->terlambat)<x-brief.status tone="red">terlambat</x-brief.status>@else<x-brief.status tone="green">tepat</x-brief.status>@endif</div>
                        <p class="mt-0.5 text-muted">{{ \Illuminate\Support\Str::limit($r->isi, 120) }}</p>
                        @if ($r->instruksi->count())<p class="mt-0.5 text-[11px] text-red-700">{{ $r->instruksi->count() }} instruksi prioritas · {{ $r->instruksi->where('status', 'tuntas')->count() }} tuntas</p>@endif
                    </div>
                @empty
                    <span class="text-xs text-muted">Belum ada riwayat.</span>
                @endforelse
            </section>
        </div>
    </x-brief.page>
</div>
