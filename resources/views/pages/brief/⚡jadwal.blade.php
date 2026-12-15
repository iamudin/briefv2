<?php

use App\Support\Jam;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Jadwal Berjenjang')] class extends Component {
    #[Url]
    public string $tab = 'harian';

    public function data(): array
    {
        $j = fn ($k) => Jam::teks($k);

        return [
            'harian' => ['Alur satu hari kerja', 'Tugas rutin tupoksi terbit otomatis dari tupoksi yang diatur admin. Arahan harian hanya menambah atau menyesuaikan.',
                'Kadis memberi arahan umum dan instruksi prioritas saja. Tugas tupoksi dibagi berjenjang: Eselon III ke Eselon IV atau Ketua Tim, lalu ke staf atau tim kerja. Setiap jenjang punya batas waktu sendiri.', [
                    [$j('terbit_rutin'), 'SISTEM', 'Tugas rutin tupoksi terbit otomatis', 'Dari tupoksi tiap jabatan yang diatur Admin Sekretariat: harian, mingguan, bulanan.', 'kadis'],
                    ['≤ '.$j('batas_kadis'), 'KEPALA DINAS', 'Arahan umum dan instruksi prioritas', 'Bisa manual atau otomatis: bila belum dikirim sampai '.$j('batas_kadis').', arahan umum otomatis (Jam & Target) terkirim atas nama Kepala Dinas. Instruksi prioritas menjadi tugas pejabat tujuan di Hari Ini; ditindaklanjuti (dilaporkan atau diteruskan ke bawahan) dalam '.\App\Models\Pengaturan::int('menit.tanggap_prioritas').' menit, lalu diverifikasi Kadis.', 'kadis'],
                    [$j('buka_siap').'–'.$j('batas_siap'), 'SEMUA PEGAWAI', 'SIAP', 'Tombol SIAP muncul otomatis pukul '.$j('buka_siap').' untuk semua bawahan (staf, pendukung, Eselon IV, Eselon III) tanpa menunggu tugas dari atasan. Pengingat 15 menit sebelum batas; SIAP sesudah '.$j('batas_siap').' tercatat terlambat. Pegawai bebas tugas dilewati.', 'staf'],
                    ['07.30–07.40', 'SEMUA', 'Apel singkat', 'Absensi, motivasi, penekanan satu prioritas.', 'kadis'],
                    [$j('batas_kadis').'–'.$j('batas_eselon3'), 'ESELON III / JF MADYA', 'Beri tugas ke Eselon IV / Ketua Tim dan staf langsung', 'Menu Bagi Tugas: minimal arahan untuk tim, ditambah tugas khusus (boleh berlampiran). Pengingat 15 menit sebelum batas bila belum memberi tugas sama sekali. Lewat batas, arahan atasan diteruskan otomatis ke bawahan dan tercatat tidak tepat waktu; bila sedang bebas tugas, diteruskan otomatis dan tidak dinilai.', 'e3'],
                    [$j('batas_kadis').'–'.$j('batas_eselon4'), 'ESELON IV / KETUA TIM', 'Beri tugas ke staf atau anggota tim', 'Aturan sama dengan Eselon III. Pegawai bebas tugas (cuti, izin, sakit) tidak muncul sebagai penerima. Tanpa tugas dari atasan pun, bawahan tetap mengerjakan dan melaporkan tupoksinya.', 'e4'],
                    [$j('batas_siap').'–'.$j('batas_laporan'), 'STAF', 'Pelaksanaan dan laporan berjalan', 'Laporan dikirim begitu tugas selesai, dengan bukti dan lokasi.', 'staf'],
                    [$j('batas_laporan').'–'.$j('batas_laporan_eselon3'), 'BATAS LAPORAN', 'Batas membuat laporan / mengerjakan tugas', 'Staf '.$j('batas_laporan').', Eselon IV / Ketua Tim '.$j('batas_laporan_eselon4').', Eselon III / JF Madya '.$j('batas_laporan_eselon3').'. Pengingat 15 menit sebelum tenggat tiap tugas yang belum dilaporkan (tuntas, sebagian, atau ada kendala); tugas dengan tenggat sama dirangkum dalam satu notifikasi per orang, mis. tugas khusus tenggat 14.00 diingatkan 13.45.', 'eval'],
                    [$j('batas_laporan').'–'.$j('batas_verifikasi'), 'KADIS · ESELON III & IV / KETUA TIM', 'Verifikasi & teruskan laporan berjenjang', 'Pemberi tugas menerima atau mengembalikan laporan; laporan yang diterima dapat diteruskan ke atasan s.d. Kepala Dinas. Meneruskan tugas atau laporan terhitung mengerjakan (ikut tenggat).', 'e4'],
                    [$j('batas_verifikasi'), 'EVALUASI HARIAN', 'Evaluasi otomatis dan dashboard Kadis', 'Indikator dikunci; pegawai tidak patuh dikelompokkan.', 'eval'],
                    ['Setelah '.$j('batas_verifikasi'), 'KEPALA DINAS / ATASAN', 'Teguran, arahan, atau pembinaan kelompok', 'Tindak lanjut hari yang sama; tugas tertunda terbawa ke besok.', 'kadis'],
                ]],
            'mingguan' => ['Ritme mingguan', 'Untuk melihat pola, bukan kejadian sehari.',
                'Evaluasi mingguan mencari pola: unit atau pegawai yang berulang tidak patuh, beban yang tidak merata, dan tugas macet. Hasilnya menjadi agenda arahan minggu berikutnya.', [
                    ['Senin '.$j('batas_kadis'), 'KEPALA DINAS', 'Prioritas minggu ini', 'Maksimal tiga prioritas mingguan untuk seluruh kantor.', 'kadis'],
                    ['Senin '.$j('batas_eselon3'), 'ESELON III / JF MADYA', 'Target mingguan bidang', 'Diturunkan ke Eselon IV dan Ketua Tim.', 'e3'],
                    ['Rabu 14.00', 'ESELON III', 'Tinjau tugas macet', 'Eskalasi ke Kadis bila macet lebih dari dua hari.', 'e3'],
                    ['Jumat 09.30', 'SISTEM', 'Rekap mingguan otomatis', 'Skor lima nilai BRIEF, tren harian, daftar tidak patuh berulang.', 'eval'],
                    ['Jumat 10.00', 'KADIS + ESELON III', 'Rapat evaluasi mingguan', 'Membahas penyebab dan upaya; menetapkan pembinaan lanjutan.', 'kadis'],
                ]],
            'bulanan' => ['Ritme bulanan dan triwulanan', 'Pembinaan berkelanjutan dan bahan penilaian SKP.',
                'Analisis bulanan memastikan pembinaan berkelanjutan: siapa yang membaik, siapa yang berulang, dan tindak lanjut apa yang perlu dinaikkan. Rekap bulanan menjadi bahan dialog kinerja dan evaluasi SKP triwulanan.', [
                    ['Akhir bulan', 'SISTEM', 'Rekap bulanan otomatis', 'Tren mingguan, perbandingan dengan bulan lalu, status pembinaan per pegawai.', 'eval'],
                    ['Senin pertama', 'KADIS + ESELON III', 'Evaluasi bulanan', 'Menetapkan target bulan berikutnya dan daftar pembinaan lanjutan.', 'kadis'],
                    ['Minggu pertama', 'ATASAN LANGSUNG', 'Dialog kinerja dengan bawahan', 'Untuk pegawai yang berulang tidak patuh atau capaiannya menurun.', 'e4'],
                    ['Akhir triwulan', 'ATASAN LANGSUNG', 'Bahan evaluasi SKP triwulanan', 'Ekspor laporan BRIEF sebagai bukti realisasi RHK.', 'e3'],
                ]],
        ];
    }
}; ?>

@php
    [$judul, $sub, $prinsip, $rows] = $this->data()[$tab];
    $c = ['kadis' => '#0E2B4B', 'e3' => '#1A4272', 'e4' => '#147346', 'staf' => '#D19C2D', 'eval' => '#B3261E'];
@endphp
<div>
    <x-brief.hero kicker="Berlaku untuk seluruh pegawai" title="Jadwal Berjenjang">
        <x-brief.tabs :tabs="['harian' => 'Harian', 'mingguan' => 'Mingguan', 'bulanan' => 'Bulanan']" :active="$tab" />
    </x-brief.hero>
    <x-brief.page class="lg:grid lg:grid-cols-3 lg:items-start">
        <section class="b-card flex flex-col lg:col-span-2">
            <h2 class="text-base font-bold">{{ $judul }}</h2>
            <span class="b-sub mb-3">{{ $sub }}</span>
            @foreach ($rows as $i => [$t, $who, $what, $note, $k])
                <div class="grid grid-cols-[5.5rem_1.25rem_1fr] gap-x-2 lg:grid-cols-[7rem_1.25rem_1fr]">
                    <span class="pt-0.5 text-right text-xs font-bold">{{ $t }}</span>
                    <div class="flex flex-col items-center"><span class="mt-1 size-3 rounded-full" style="background: {{ $c[$k] }}"></span>@unless ($loop->last)<span class="w-0.5 flex-1 bg-line"></span>@endunless</div>
                    <div class="flex flex-col gap-0.5 pb-4"><span class="text-[10px] font-bold tracking-wider" style="color: {{ $c[$k] }}">{{ $who }}</span><span class="text-sm font-bold">{{ $what }}</span><span class="text-xs text-muted">{{ $note }}</span></div>
                </div>
            @endforeach
        </section>
        <div class="flex flex-col gap-3 lg:gap-5">
            <section class="rounded-2xl bg-navy-900 p-4 text-white"><span class="b-kicker text-gold-500">Prinsip</span><p class="mt-1 text-[13px] leading-relaxed">{{ $prinsip }}</p></section>
            <section class="b-card flex flex-col gap-1.5 text-xs">
                @foreach (['kadis' => 'Kepala Dinas', 'e3' => 'Eselon III / JF Madya', 'e4' => 'Eselon IV / Ketua Tim', 'staf' => 'Staf', 'eval' => 'Titik evaluasi'] as $k => $v)
                    <span class="flex items-center gap-2"><span class="size-2.5 rounded-full" style="background: {{ $c[$k] }}"></span>{{ $v }}</span>
                @endforeach
                <span class="mt-2 text-[11px] text-muted">Jam disesuaikan dengan Perbup/SE Bupati tentang jam kerja; diubah oleh Admin di menu Jam & Target.</span>
            </section>
        </div>
    </x-brief.page>
</div>
