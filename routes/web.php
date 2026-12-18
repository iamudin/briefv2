<?php

use App\Http\Controllers\BerkasController;
use App\Http\Controllers\EArsipController;
use App\Http\Controllers\LoginWhatsAppController;
use App\Http\Controllers\LupaSandiWhatsAppController;
use App\Models\AuditLog;
use App\Models\Jabatan;
use App\Support\Akses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/beranda')->name('home');

// Kode OTP WhatsApp: masuk tanpa kata sandi, dan lupa kata sandi (alternatif email)
foreach (['masuk/whatsapp' => ['login.whatsapp', LoginWhatsAppController::class], 'lupa-sandi/whatsapp' => ['password.whatsapp', LupaSandiWhatsAppController::class]] as $prefix => [$nama, $controller]) {
    Route::middleware('guest')->prefix($prefix)->name($nama)->controller($controller)->group(function () use ($nama) {
        Route::get('/', 'create');
        Route::post('/', 'kirim')->name('.kirim');
        Route::get('kode', 'kode')->name('.kode');
        Route::post('kode', 'periksa')->name('.periksa');
        Route::post('ulang', 'ulang')->name('.ulang');
        Route::post('batal', 'batal')->name('.batal');
        if ($nama === 'password.whatsapp') {
            Route::get('sandi', 'sandi')->name('.sandi');
            Route::post('sandi', 'simpan')->name('.simpan');
        }
    });
}

Route::middleware(['auth'])->group(function () {
    // Beranda: arahkan ke layar utama sesuai jenjang jabatan
    Route::get('beranda', function () {
        $u = auth()->user();
        $jab = Akses::jabatan();
        if (! $jab) {
            return redirect()->route($u->isAdmin() ? 'admin.pegawai' : 'jadwal');
        }

        return redirect()->route(match ($jab->jenjang->level()) {
            1 => 'dashboard',
            2 => 'tim.bagi',
            3 => 'tim.bagi',
            default => 'hari-ini',
        });
    })->name('beranda');
    Route::redirect('dashboard-lama', '/beranda')->name('dashboard.legacy');

    Route::post('ganti-jabatan', function (Request $r) {
        $id = (int) $r->input('jabatan_id');
        abort_unless(array_key_exists($id, Akses::jabatanTersedia()), 403);
        session(['jabatan_aktif' => $id]);
        AuditLog::catat('ganti_jabatan', Jabatan::find($id));

        return redirect()->route('beranda');
    })->name('ganti-jabatan');

    Route::livewire('jadwal', 'pages::brief.jadwal')->name('jadwal');
    Route::livewire('pesan', 'pages::brief.pesan')->name('pesan');

    // Pegawai (staf & pejabat): SIAP, tupoksi, lapor
    Route::middleware('akses:pegawai')->group(function () {
        Route::livewire('hari-ini', 'pages::brief.hari-ini')->name('hari-ini');
        Route::livewire('tupoksi', 'pages::brief.tupoksi')->name('tupoksi');
        Route::livewire('lapor/{tugas?}', 'pages::brief.lapor')->name('lapor');
    });
    Route::livewire('dashboard-saya', 'pages::brief.dashboard-saya')->middleware('akses:staf')->name('staf.dashboard');
    Route::redirect('checklist', '/hari-ini'); // checklist tim pendukung dihapus: mereka bekerja seperti staf

    // Bebas tugas (cuti / izin / sakit) & lampiran tugas — berkas privat
    Route::livewire('bebas-tugas', 'pages::brief.bebas-tugas')->middleware('akses:bebas-tugas')->name('bebas-tugas');
    Route::get('bebas-tugas/{bebasTugas}/bukti', [BerkasController::class, 'buktiBebasTugas'])->name('bebas-tugas.bukti');
    Route::get('tugas/{tugas}/lampiran', [BerkasController::class, 'lampiranTugas'])->name('tugas.lampiran');
    Route::get('laporan/bukti/{bukti}', [BerkasController::class, 'buktiLaporan'])->name('laporan.bukti');

    // Arahan berjenjang
    Route::livewire('arahan/kadis', 'pages::brief.arahan-kadis')->middleware('akses:arahan-kadis')->name('arahan.kadis');
    Route::redirect('arahan/bidang', '/tim/bagi-tugas'); // Arahan Bidang dilebur ke Bagi Tugas (tautan notifikasi lama)
    Route::livewire('tim/bagi-tugas', 'pages::brief.bagi-tugas')->middleware('akses:bagi-tugas')->name('tim.bagi');
    Route::livewire('tim/verifikasi', 'pages::brief.verifikasi')->middleware('akses:verifikasi')->name('tim.verifikasi');
    Route::livewire('tim/dashboard', 'pages::brief.dashboard-tim')->middleware('akses:dashboard-tim')->name('tim.dashboard');

    // Formulir setup jabatan sudah dihapus: tupoksi dikelola admin (tautan notifikasi lama diarahkan ke beranda)
    Route::redirect('setup/{lama?}', '/beranda')->where('lama', '.*');

    // Pemantauan
    Route::livewire('dashboard', 'pages::brief.dashboard')->middleware('akses:dashboard')->name('dashboard');
    Route::livewire('kepatuhan', 'pages::brief.kepatuhan')->middleware('akses:kepatuhan')->name('kepatuhan');
    Route::livewire('pegawai', 'pages::brief.pegawai')->middleware('akses:pantau')->name('pegawai');
    Route::livewire('pegawai/{user}', 'pages::brief.pegawai-profil')->middleware('akses:pantau')->name('pegawai.profil');
    Route::livewire('peta', 'pages::brief.peta')->middleware('akses:peta')->name('peta');
    Route::livewire('pembinaan', 'pages::brief.pembinaan')->middleware('akses:pembinaan')->name('pembinaan');

    // E-Arsip: surat masuk & disposisi berjenjang (pejabat; staf hanya yang diberi akses)
    Route::prefix('e-arsip')->name('arsip.')->middleware('akses:earsip')->group(function () {
        Route::livewire('/', 'pages::brief.arsip')->name('index');
        Route::livewire('surat-baru', 'pages::brief.arsip-form')->middleware('akses:earsip-input')->name('create');
        Route::livewire('{surat}', 'pages::brief.arsip-detail')->name('show');
        Route::livewire('{surat}/ubah', 'pages::brief.arsip-form')->name('edit');
        Route::get('{surat}/berkas', [EArsipController::class, 'berkas'])->name('berkas');
        Route::get('{surat}/lembar-disposisi', [EArsipController::class, 'cetak'])->name('cetak');
    });

    // Master data (Admin Sekretariat & Super Admin)
    Route::prefix('admin')->name('admin.')->middleware('akses:master')->group(function () {
        Route::livewire('unit', 'pages::admin.unit')->name('unit');
        Route::livewire('jabatan', 'pages::admin.jabatan')->name('jabatan');
        Route::livewire('pegawai', 'pages::admin.pegawai')->name('pegawai');
        Route::livewire('tupoksi', 'pages::admin.tupoksi')->name('tupoksi');
        Route::livewire('lokasi', 'pages::admin.lokasi')->name('lokasi');
        Route::livewire('pengaturan', 'pages::admin.pengaturan')->name('pengaturan');
        Route::redirect('checklist', '/admin/tupoksi');
        Route::livewire('impor', 'pages::admin.impor')->name('impor');
        Route::livewire('audit', 'pages::admin.audit')->middleware('akses:super')->name('audit');
        Route::livewire('proses', 'pages::admin.proses')->middleware('akses:super')->name('proses');
        Route::livewire('whatsapp', 'pages::admin.whatsapp')->middleware('akses:super')->name('whatsapp');
        Route::livewire('ai', 'pages::admin.ai')->middleware('akses:super')->name('ai');
    });
});

require __DIR__.'/settings.php';
