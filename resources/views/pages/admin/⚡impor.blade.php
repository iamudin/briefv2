<?php

use App\Models\AuditLog;
use App\Services\ImporService;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Impor Data Pegawai')] class extends Component {
    use WithFileUploads;

    public $berkas = null;
    public ?array $pratinjau = null;
    public string $tab = 'pegawai';
    public bool $hanyaMasalah = false;
    public string $kataSandi = '';
    public bool $nonaktifkanLainnya = false;
    public ?array $hasil = null;

    public function unduh(bool $isi)
    {
        $path = tempnam(sys_get_temp_dir(), 'brief').'.xlsx';
        app(ImporService::class)->tulisTemplat($path, $isi);
        AuditLog::catat($isi ? 'ekspor_data_pegawai' : 'unduh_templat_impor');

        return response()->download($path, $isi ? 'brief-data-'.now()->format('Ymd-Hi').'.xlsx' : 'brief-templat-impor.xlsx')->deleteFileAfterSend();
    }

    public function updatedBerkas(): void
    {
        $this->hasil = null;
        $this->validate(['berkas' => 'required|file|max:5120|mimes:xlsx,csv,txt'], [], ['berkas' => 'berkas']);
        $this->periksa();
    }

    protected function baca(): array
    {
        $svc = app(ImporService::class);
        $data = $svc->baca($this->berkas->getRealPath(), $this->berkas->getClientOriginalExtension());

        return [$svc, $data, $svc->periksa($data, auth()->user()->isSuperAdmin())];
    }

    public function periksa(): void
    {
        try {
            [, $data, $h] = $this->baca();
        } catch (\Throwable $e) {
            report($e);
            $this->addError('berkas', 'Berkas tidak dapat dibaca. Gunakan templat XLSX dari tombol di atas.');
            $this->pratinjau = null;

            return;
        }
        if (! $data['struktur'] && ! $data['pegawai']) {
            $this->addError('berkas', 'Tidak ditemukan sheet Struktur atau Pegawai dengan judul kolom yang dikenali.');
            $this->pratinjau = null;

            return;
        }
        $baris = fn ($x, $jenis) => [
            'baris' => $x['r']['_baris'], 'sheet' => $x['r']['_sheet'], 'aksi' => $x['aksi'],
            'kunci' => $jenis === 'struktur' ? $x['r']['kode_jabatan'] : ($x['nip'] ?? $x['email']),
            'nama' => $jenis === 'struktur' ? ($x['r']['nama_jabatan'] ?? '') : ($x['r']['nama'] ?? ''),
            'info' => $jenis === 'struktur' ? (($x['jenjang']?->label() ?? '?').' · '.($x['r']['unit'] ?? '').' · atasan '.(($x['r']['kode_atasan'] ?? '') ?: '—'))
                : ($x['status'].' · '.($x['kode'] ?? 'tanpa jabatan').($x['aktif'] ? '' : ' · nonaktif')),
            'galat' => $x['galat'], 'peringatan' => $x['peringatan'] ?? [],
        ];
        $this->pratinjau = [
            'nama' => $this->berkas->getClientOriginalName(),
            'ringkas' => $h['ringkas'], 'galat' => $h['galat'], 'peringatan' => $h['peringatan'],
            'struktur' => array_map(fn ($x) => $baris($x, 'struktur'), $h['struktur']),
            'pegawai' => array_map(fn ($x) => $baris($x, 'pegawai'), $h['pegawai']),
        ];
        $this->tab = $h['struktur'] && $h['galat'] && collect($h['struktur'])->sum(fn ($s) => count($s['galat'])) ? 'struktur' : ($h['pegawai'] ? 'pegawai' : 'struktur');
    }

    public function terapkan(): void
    {
        abort_unless($this->berkas && $this->pratinjau, 422);
        [$svc, , $h] = $this->baca();
        if ($h['galat']) {
            $this->periksa();
            Flux::toast(variant: 'danger', text: 'Masih ada galat. Perbaiki berkas lalu unggah ulang.');

            return;
        }
        if ($h['ringkas']['pegawai_baru'] > 0) {
            $this->validate(['kataSandi' => 'required|min:8'], [], ['kataSandi' => 'kata sandi awal']);
        }
        $this->hasil = $svc->terapkan($h, ['kata_sandi' => $this->kataSandi ?: null, 'nonaktifkan_lainnya' => $this->nonaktifkanLainnya, 'oleh' => auth()->id()]);
        $this->reset('berkas', 'pratinjau', 'kataSandi', 'nonaktifkanLainnya');
        Flux::toast(variant: 'success', text: 'Impor selesai.');
    }

    public function batal(): void
    {
        $this->reset('berkas', 'pratinjau', 'hasil');
    }
}; ?>

@php
    $p = $pratinjau;
    $rows = $p ? collect($p[$tab])->when($hanyaMasalah, fn ($c) => $c->filter(fn ($r) => $r['galat'] || $r['peringatan']))->sortByDesc(fn ($r) => count($r['galat']) * 10 + count($r['peringatan'])) : collect();
@endphp
<div>
    <x-brief.hero kicker="Master data · struktur jabatan & pegawai dari Excel" title="Impor Data" />
    <x-brief.page>
        <div class="grid gap-3 lg:grid-cols-3 lg:gap-5">
            <section class="b-card flex flex-col gap-2.5">
                <div class="flex items-center gap-2"><span class="flex size-7 items-center justify-center rounded-full bg-gold-500 text-sm font-extrabold text-navy-900">1</span><h2 class="b-h2">Unduh berkas</h2></div>
                <p class="text-xs text-muted">Paling mudah: unduh <b>data saat ini</b>, ganti isinya dengan data DPMPTSP, lalu unggah kembali. Kode jabatan yang sama akan diperbarui, bukan diduplikasi.</p>
                <button wire:click="unduh(true)" class="b-btn-navy"><flux:icon name="arrow-down-tray" class="size-4" /> Data saat ini (.xlsx)</button>
                <button wire:click="unduh(false)" class="b-btn-outline"><flux:icon name="document-arrow-down" class="size-4" /> Templat kosong (.xlsx)</button>
            </section>

            <section class="b-card flex flex-col gap-2.5">
                <div class="flex items-center gap-2"><span class="flex size-7 items-center justify-center rounded-full bg-gold-500 text-sm font-extrabold text-navy-900">2</span><h2 class="b-h2">Unggah & periksa</h2></div>
                <label class="flex min-h-24 cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border border-dashed border-line-strong px-3 text-center hover:bg-navy-50">
                    <flux:icon name="arrow-up-tray" class="size-6 text-navy-700" />
                    <span class="text-sm font-bold text-navy-900">{{ $p['nama'] ?? 'Pilih berkas .xlsx atau .csv' }}</span>
                    <span class="text-[11px] text-muted">Sheet "Struktur" dan/atau "Pegawai" · maks. 5 MB</span>
                    <input type="file" wire:model="berkas" accept=".xlsx,.csv" class="hidden">
                </label>
                <div wire:loading wire:target="berkas" class="text-xs text-muted">Membaca dan memeriksa berkas…</div>
                @error('berkas')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                <p class="text-[11px] text-muted">Pemeriksaan tidak menyimpan apa pun.</p>
            </section>

            <section class="b-card flex flex-col gap-2.5">
                <div class="flex items-center gap-2"><span class="flex size-7 items-center justify-center rounded-full bg-gold-500 text-sm font-extrabold text-navy-900">3</span><h2 class="b-h2">Terapkan</h2></div>
                @if ($p)
                    <div class="grid grid-cols-2 gap-1.5 text-xs">
                        <span>Jabatan baru <b>{{ $p['ringkas']['jabatan_baru'] }}</b></span><span>Jabatan diperbarui <b>{{ $p['ringkas']['jabatan_ubah'] }}</b></span>
                        <span>Pegawai baru <b>{{ $p['ringkas']['pegawai_baru'] }}</b></span><span>Pegawai diperbarui <b>{{ $p['ringkas']['pegawai_ubah'] }}</b></span>
                    </div>
                    @if ($p['ringkas']['pegawai_baru'])
                        <div>
                            <label class="b-label" for="ks">Kata sandi awal akun baru</label>
                            <input id="ks" type="text" wire:model="kataSandi" class="b-input" autocomplete="off" placeholder="min. 8 karakter">
                            @error('kataSandi')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                            <p class="mt-1 text-[11px] text-muted">Sampaikan ke pegawai dan minta diganti di Profil & keamanan.</p>
                        </div>
                    @endif
                    <label class="flex items-start gap-2 text-xs"><input type="checkbox" wire:model.live="nonaktifkanLainnya" class="mt-0.5 size-4 accent-red-700">
                        <span>Nonaktifkan pegawai yang <b>tidak ada</b> di berkas (pensiun/pindah). Akun admin tidak terdampak.</span></label>
                    @if ($p['galat'])
                        <div class="rounded-[10px] bg-red-50 px-3 py-2 text-xs font-semibold text-red-700">{{ $p['galat'] }} galat harus diperbaiki di berkas, lalu unggah ulang.</div>
                    @endif
                    <div class="grid grid-cols-[1fr_2fr] gap-2">
                        <button wire:click="batal" class="b-btn-outline">Batal</button>
                        <button wire:click="terapkan" wire:confirm="{{ $nonaktifkanLainnya ? 'Terapkan impor DAN nonaktifkan pegawai yang tidak ada di berkas?' : 'Terapkan impor sekarang?' }}" class="b-btn-primary" @disabled($p['galat'])>Terapkan</button>
                    </div>
                @elseif ($hasil)
                    <div class="rounded-xl bg-green-100 p-3 text-xs text-green-800">
                        <b class="text-sm">Impor selesai.</b><br>
                        Unit baru {{ $hasil['unit_baru'] }} · jabatan baru {{ $hasil['jabatan_baru'] }} · jabatan diperbarui {{ $hasil['jabatan_ubah'] }}<br>
                        Pegawai baru {{ $hasil['pegawai_baru'] }} · diperbarui {{ $hasil['pegawai_ubah'] }} · penempatan jabatan {{ $hasil['mutasi'] }} · dinonaktifkan {{ $hasil['dinonaktifkan'] }}
                    </div>
                    <a href="{{ route('admin.jabatan') }}" wire:navigate class="text-xs font-bold text-green-600">Periksa master jabatan →</a>
                @else
                    <p class="text-xs text-muted">Tombol aktif setelah berkas diperiksa tanpa galat.</p>
                @endif
            </section>
        </div>

        @if ($p)
            @foreach ($p['peringatan'] as $w)<div class="rounded-xl border border-gold-200 bg-gold-50 px-3 py-2 text-xs text-gold-800">{{ $w }}</div>@endforeach
            <section class="flex flex-col gap-3 rounded-2xl border border-line bg-white p-3 lg:p-4">
                <div class="flex flex-wrap items-center gap-2">
                    @foreach (['struktur' => 'Struktur · '.count($p['struktur']), 'pegawai' => 'Pegawai · '.count($p['pegawai'])] as $k => $v)
                        <button wire:click="$set('tab', '{{ $k }}')" @class(['b-pill', 'b-pill-on' => $tab === $k, 'b-pill-off' => $tab !== $k])>{{ $v }}</button>
                    @endforeach
                    <label class="ms-auto flex items-center gap-2 text-xs font-semibold"><input type="checkbox" wire:model.live="hanyaMasalah" class="size-4"> Hanya baris bermasalah</label>
                </div>
                <div class="overflow-x-auto">
                    <table class="b-table min-w-[720px]">
                        <thead><tr><th class="w-16">Baris</th><th>{{ $tab === 'struktur' ? 'Kode' : 'NIP / email' }}</th><th>Nama</th><th>Keterangan</th><th class="w-24">Aksi</th></tr></thead>
                        <tbody>
                            @forelse ($rows as $r)
                                <tr @class(['bg-red-50/60' => $r['galat']])>
                                    <td class="text-xs text-muted">{{ $r['sheet'] }}:{{ $r['baris'] }}</td>
                                    <td class="text-xs font-semibold">{{ $r['kunci'] }}</td>
                                    <td>{{ $r['nama'] }}
                                        @foreach ($r['galat'] as $g)<div class="text-xs font-semibold text-red-700">✕ {{ $g }}</div>@endforeach
                                        @foreach ($r['peringatan'] as $g)<div class="text-xs text-gold-800">! {{ $g }}</div>@endforeach
                                    </td>
                                    <td class="text-xs text-muted">{{ $r['info'] }}</td>
                                    <td>@if ($r['galat'])<x-brief.status tone="red">Galat</x-brief.status>@else<x-brief.status :tone="$r['aksi'] === 'baru' ? 'green' : 'navy'">{{ $r['aksi'] === 'baru' ? 'Baru' : 'Perbarui' }}</x-brief.status>@endif</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="py-6 text-center text-sm text-muted">{{ $hanyaMasalah ? 'Tidak ada baris bermasalah.' : 'Sheet ini kosong di berkas.' }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <section class="b-card flex flex-col gap-2 text-xs text-muted">
            <h2 class="b-h2 text-ink">Catatan</h2>
            <p>• Jabatan dicocokkan dengan <b>kode jabatan</b>; pegawai dengan <b>NIP</b>, lalu <b>email</b>. Impor tidak menghapus jabatan, setup, arahan, atau riwayat.</p>
            <p>• Mengganti pegawai di jabatan pejabat dicatat sebagai mutasi; pejabat baru langsung melihat seluruh data jabatan tersebut.</p>
            <p>• Tupoksi (butir tugas rutin) tidak diimpor: diisi setiap pejabat lewat Formulir Setup F1–F6 lalu disetujui atasan, sesuai proposal.</p>
            <p>• Checklist tim pendukung diatur di menu Checklist Pendukung setelah jabatan Satpam/CS/Pengemudi ada.</p>
        </section>
    </x-brief.page>
</div>
