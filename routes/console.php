<?php

use App\Services\ProsesService;
use Illuminate\Support\Facades\Schedule;

/*
| Proses otomatis BRIEF (Bagian 13.3 proposal).
| Aktifkan di server dengan cron: * * * * * php artisan schedule:run
| Jam mengikuti Master Data → Jam & Target ("jam.x-15" = 15 menit sebelum jam itu); dibaca ulang tiap menit.
| Setiap pengingat/notifikasi yang dibuat proses ini juga dikirim ke WhatsApp penerima (lihat WhatsAppService::cerminNotifikasi).
*/
$bawaan = ['terbit' => '06:30', 'arahan_kadis' => '07:20', 'pengingat_eselon3' => '07:30', 'arahan_eselon3' => '07:45', 'pengingat_siap' => '07:45',
    'pengingat_eselon4' => '08:00', 'arahan_eselon4' => '08:15', 'pengingat_laporan' => '14:45', 'evaluasi' => '16:30'];

foreach ($bawaan as $proses => $cadangan) {
    $jam = rescue(fn () => str_replace('.', ':', ProsesService::jamJadwal(ProsesService::daftar()[$proses][1]) ?? $cadangan), $cadangan, false);
    Schedule::command('brief:proses '.$proses)->weekdays()->dailyAt($jam);
}
Schedule::command('brief:proses prioritas')->weekdays()->everyTenMinutes()->between('07:00', '16:30');
// Pengingat laporan 15 menit sebelum tenggat tiap tugas (dirangkum per orang per tenggat)
Schedule::command('brief:proses pengingat_tenggat')->weekdays()->everyMinute()->between('06:30', '18:00')->withoutOverlapping();
Schedule::command('brief:proses tutup')->weekdays()->dailyAt('23:00');
Schedule::command('brief:proses retensi')->dailyAt('01:00');
