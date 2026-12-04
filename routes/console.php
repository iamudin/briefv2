<?php

use App\Models\Pengaturan;
use Illuminate\Support\Facades\Schedule;

/*
| Proses otomatis BRIEF (Bagian 13.3 proposal).
| Aktifkan di server dengan cron: * * * * * php artisan schedule:run
| Setiap pengingat/notifikasi yang dibuat proses ini juga dikirim ke WhatsApp penerima (lihat WhatsAppService::cerminNotifikasi).
*/
$jam = fn (string $k, string $d) => rescue(fn () => str_replace('.', ':', Pengaturan::get($k) ?? $d), str_replace('.', ':', $d), false);

Schedule::command('brief:proses terbit')->weekdays()->dailyAt($jam('jam.terbit_rutin', '06.30'));
Schedule::command('brief:proses pengingat_eselon3')->weekdays()->dailyAt('07:45');
Schedule::command('brief:proses pengingat_eselon4')->weekdays()->dailyAt('08:15');
Schedule::command('brief:proses pengingat_siap')->weekdays()->dailyAt('08:30');
Schedule::command('brief:proses prioritas')->weekdays()->everyTenMinutes()->between('07:00', '16:00');
Schedule::command('brief:proses pengingat_laporan')->weekdays()->dailyAt('14:15');
Schedule::command('brief:proses evaluasi')->weekdays()->dailyAt($jam('jam.batas_verifikasi', '15.00'));
Schedule::command('brief:proses tutup')->weekdays()->dailyAt('23:00');
Schedule::command('brief:proses retensi')->dailyAt('01:00');
