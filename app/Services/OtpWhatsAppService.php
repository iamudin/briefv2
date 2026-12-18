<?php

namespace App\Services;

use App\Models\User;
use App\Models\WhatsappPesan;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Kode sekali pakai (OTP) yang dikirim ke WhatsApp pegawai, untuk tiga keperluan:
 * "masuk" (login tanpa kata sandi), "sandi" (atur ulang kata sandi yang lupa) — keduanya ke nomor terdaftar —
 * dan "nomor" (verifikasi nomor baru saat pegawai mengganti nomor WhatsApp di profil — dikirim ke nomor baru).
 *
 * Kode 6 angka berlaku 5 menit, disimpan di sesi sebagai hash (bukan teks asli), maksimal 5 percobaan;
 * pengiriman dibatasi per akun & keperluan (jeda 60 detik, 3 kali per 10 menit) dan per alamat IP
 * (10 kali per 10 menit untuk semua keperluan). Log WhatsApp hanya menyimpan kode yang disamarkan.
 */
class OtpWhatsAppService
{
    public const MENIT_BERLAKU = 5;

    public const MAKS_PERCOBAAN = 5;

    public const JEDA_DETIK = 60;

    /** keperluan => [judul pesan, kalimat keperluan] */
    public const TUJUAN = [
        'masuk' => ['Kode masuk BRIEF', 'Abaikan pesan ini bila Anda tidak sedang masuk ke BRIEF.'],
        'sandi' => ['Kode atur ulang kata sandi BRIEF', 'Abaikan pesan ini bila Anda tidak meminta atur ulang kata sandi; kata sandi Anda tidak berubah.'],
        'nomor' => ['Kode verifikasi nomor WhatsApp BRIEF', 'Masukkan kode ini di halaman Profil BRIEF untuk memakai nomor ini. Abaikan bila Anda tidak sedang mengganti nomor.'],
    ];

    private const JENIS_LOG = ['masuk' => 'login_otp', 'sandi' => 'sandi_otp', 'nomor' => 'nomor_otp'];

    /** Cari pegawai aktif dari nomor WhatsApp, NIP, atau email. */
    public function cari(string $masukan): ?User
    {
        $masukan = trim($masukan);
        if ($masukan === '') {
            return null;
        }
        if (str_contains($masukan, '@')) {
            return User::where('email', mb_strtolower($masukan))->where('aktif', true)->first();
        }
        $angka = preg_replace('/\D/', '', $masukan);
        if ($angka === '') {
            return null;
        }
        if ($u = User::where('nip', $angka)->where('aktif', true)->first()) {
            return $u;
        }
        $nomor = WhatsAppService::formatNomor($angka);

        return $nomor ? User::where('aktif', true)->whereNotNull('no_wa')->get(['id', 'no_wa'])
            ->first(fn ($u) => WhatsAppService::formatNomor($u->no_wa) === $nomor)?->fresh() : null;
    }

    /**
     * Kirim kode ke WhatsApp pegawai dan simpan hash-nya di sesi.
     *
     * @return string|null pesan galat, atau null bila terkirim
     */
    public function kirim(Request $request, string $masukan, string $tujuan = 'masuk', bool $ingat = false): ?string
    {
        if (! WhatsAppService::aktif()) {
            return 'Layanan kode WhatsApp sedang tidak tersedia.';
        }
        $kunciIp = 'login-wa-ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($kunciIp, 10)) {
            return 'Terlalu banyak permintaan kode dari perangkat ini. Coba lagi '.$this->menitLagi($kunciIp).'.';
        }
        RateLimiter::hit($kunciIp, 600);

        return $this->kirimKe($request, $this->cari($masukan), $tujuan, $ingat);
    }

    /**
     * Kirim ulang kode ke akun yang sedang menunggu di sesi (tanpa mengetik nomor lagi).
     *
     * @return string|null pesan galat, atau null bila terkirim
     */
    public function ulang(Request $request, string $tujuan = 'masuk'): ?string
    {
        $d = $request->session()->get($this->sesi($tujuan));
        if (! $d) {
            return 'Minta kode terlebih dahulu.';
        }
        if (! WhatsAppService::aktif()) {
            return 'Layanan kode WhatsApp sedang tidak tersedia.';
        }

        return $this->kirimKe($request, User::where('id', $d['user_id'])->where('aktif', true)->first(), $tujuan, (bool) $d['ingat'],
            $tujuan === 'nomor' ? ($d['nomor_tujuan'] ?? null) : null);
    }

    /**
     * Kirim kode verifikasi ke nomor BARU milik pegawai yang sedang masuk (keperluan "nomor").
     *
     * @return string|null pesan galat, atau null bila terkirim
     */
    public function kirimVerifikasiNomor(Request $request, User $user, string $nomorBaru): ?string
    {
        if (! WhatsAppService::aktif()) {
            return 'Layanan WhatsApp sedang tidak aktif, nomor belum bisa diverifikasi. Hubungi Admin Sekretariat.';
        }
        $nomor = WhatsAppService::formatNomor($nomorBaru);
        if (! $nomor) {
            return 'Format nomor WhatsApp tidak valid.';
        }

        return $this->kirimKe($request, $user, 'nomor', false, $nomor);
    }

    private function kirimKe(Request $request, ?User $user, string $tujuan, bool $ingat, ?string $nomorTujuan = null): ?string
    {
        $nomor = $nomorTujuan ?? WhatsAppService::formatNomor($user?->no_wa);
        if (! $user || ! $nomor) {
            return 'Nomor WhatsApp atau NIP tidak ditemukan, atau akun belum memiliki nomor WhatsApp. Hubungi Admin Sekretariat.';
        }

        $kunciJeda = 'login-wa-jeda:'.$tujuan.':'.$user->id;
        if (RateLimiter::tooManyAttempts($kunciJeda, 1)) {
            return 'Kode baru saja dikirim. Tunggu '.RateLimiter::availableIn($kunciJeda).' detik sebelum meminta lagi.';
        }
        $kunciAkun = 'login-wa-akun:'.$tujuan.':'.$user->id;
        if (RateLimiter::tooManyAttempts($kunciAkun, 3)) {
            return 'Sudah 3 kali meminta kode. Coba lagi '.$this->menitLagi($kunciAkun).'.';
        }

        $kode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $teks = self::teksKode($user, $tujuan, $kode);
        $log = ['user_id' => $user->id, 'tujuan' => $nomor, 'teks' => str_replace($kode, '******', $teks), 'jenis' => self::JENIS_LOG[$tujuan], 'percobaan' => 1];
        try {
            $res = app(WhatsAppService::class)->kirimTeks($nomor, $teks);
        } catch (Throwable $e) {
            WhatsappPesan::create($log + ['status' => 'gagal', 'galat' => str($e->getMessage())->limit(300)->toString()]);

            return 'Kode gagal dikirim: gateway WhatsApp tidak dapat dihubungi.';
        }
        if (! $res->successful()) {
            WhatsappPesan::create($log + ['status' => 'gagal', 'galat' => str(WhatsAppService::pesanGalat($res))->limit(300)->toString()]);

            return 'Kode gagal dikirim ke WhatsApp Anda. Pastikan nomor terdaftar di WhatsApp.';
        }
        WhatsappPesan::create($log + ['status' => 'terkirim', 'terkirim_at' => now(), 'gateway_id' => $res->json('data.key.id')]);

        RateLimiter::hit($kunciJeda, self::JEDA_DETIK);
        RateLimiter::hit($kunciAkun, 600);
        $request->session()->put($this->sesi($tujuan), [
            'user_id' => $user->id,
            'hash' => $this->hash($kode, $user->id, $tujuan),
            'kedaluwarsa' => now()->addMinutes(self::MENIT_BERLAKU)->getTimestamp(),
            'percobaan' => 0,
            'ingat' => $ingat,
            'nomor' => self::samarkan($nomor),
            'nomor_tujuan' => $nomor,
        ]);

        return null;
    }

    /** Data kode yang sedang menunggu di sesi (tanpa hash), atau null. */
    /**
     * Isi pesan kode. Login & lupa sandi (ke nomor terdaftar milik pegawai): personal — nama, jabatan, hari,
     * tanggal & jam permintaan — dengan kalimat bervariasi agar pesan beruntun tidak identik (anti-blokir).
     * Verifikasi nomor baru: format standar tanpa identitas, karena nomor tujuan belum terbukti milik pegawai.
     * Kode selalu ditulis *123456* (tebal).
     */
    public static function teksKode(User $user, string $tujuan, string $kode): string
    {
        [$judul, $keperluan] = self::TUJUAN[$tujuan];
        $menit = self::MENIT_BERLAKU;
        if ($tujuan === 'nomor') {
            return WhatsAppService::teks($judul, "Kode Anda: *{$kode}*\nBerlaku {$menit} menit. Jangan berikan kode ini kepada siapa pun, termasuk petugas. {$keperluan}");
        }

        ['nama' => $nama, 'jabatan' => $jab, 'hari' => $hari, 'tanggal' => $tgl, 'jam' => $jam, 'salam' => $salam] = WhatsAppService::identitas($user);
        $siapa = $jab ? "{$nama} ({$jab})" : $nama;
        $waktu = "{$hari}, {$tgl} pukul {$jam}";
        $hal = $tujuan === 'masuk' ? 'masuk ke BRIEF' : 'atur ulang kata sandi BRIEF';

        $sapaan = Arr::random([
            "Selamat {$salam}, {$siapa}. Ada permintaan {$hal} atas akun Anda pada {$waktu}.",
            "Yth. {$siapa}, berikut kode untuk {$hal} yang diminta {$waktu}.",
            "Halo {$siapa}. Anda meminta kode {$hal} pada {$waktu}.",
            "{$hari}, {$tgl} · {$jam}\nKepada {$siapa}, berikut kode {$hal} Anda.",
        ]);
        $baris = Arr::random(["Kode Anda: *{$kode}*", "Kode: *{$kode}*", "Gunakan kode *{$kode}*", "Masukkan kode *{$kode}*"]);
        $berlaku = Arr::random(["Berlaku {$menit} menit.", "Kode hanya berlaku {$menit} menit.", "Masa berlaku {$menit} menit sejak pesan ini dikirim."]);
        $rahasia = Arr::random([
            'Jangan berikan kode ini kepada siapa pun, termasuk petugas.',
            'Rahasiakan kode ini; petugas BRIEF tidak pernah memintanya.',
            'Kode ini rahasia — jangan dibagikan kepada siapa pun, termasuk petugas.',
        ]);
        $abaikan = $tujuan === 'masuk'
            ? Arr::random([$keperluan, 'Bila bukan Anda yang meminta, abaikan pesan ini; akun Anda tetap aman.', 'Tidak merasa meminta? Abaikan saja pesan ini.'])
            : Arr::random([$keperluan, 'Bila bukan Anda yang meminta, abaikan pesan ini; kata sandi tidak akan berubah.', 'Tidak merasa meminta? Abaikan saja; kata sandi Anda tetap sama.']);

        return collect([WhatsAppService::kop(), '', $sapaan, '', '*'.$judul.'*', $baris, "{$berlaku} {$rahasia}", $abaikan])->implode("\n");
    }

    public function menunggu(Request $request, string $tujuan = 'masuk'): ?array
    {
        $d = $request->session()->get($this->sesi($tujuan));

        return $d ? ['nomor' => $d['nomor'], 'kedaluwarsa' => $d['kedaluwarsa'], 'sisa' => self::MAKS_PERCOBAAN - $d['percobaan']] : null;
    }

    /**
     * Periksa kode. Kode benar langsung hangus (sekali pakai).
     *
     * @return array{0: ?User, 1: ?string, 2: bool, 3: ?string} [pengguna bila benar, pesan galat, ingat saya, nomor yang menerima kode]
     */
    public function periksa(Request $request, string $kode, string $tujuan = 'masuk'): array
    {
        $kunci = $this->sesi($tujuan);
        $d = $request->session()->get($kunci);
        if (! $d) {
            return [null, 'Minta kode terlebih dahulu.', false, null];
        }
        if (now()->getTimestamp() > $d['kedaluwarsa']) {
            $request->session()->forget($kunci);

            return [null, 'Kode sudah kedaluwarsa. Minta kode baru.', false, null];
        }
        if (! hash_equals($d['hash'], $this->hash(preg_replace('/\D/', '', $kode), $d['user_id'], $tujuan))) {
            $d['percobaan']++;
            if ($d['percobaan'] >= self::MAKS_PERCOBAAN) {
                $request->session()->forget($kunci);

                return [null, 'Kode salah '.self::MAKS_PERCOBAAN.' kali. Minta kode baru.', false, null];
            }
            $request->session()->put($kunci, $d);

            return [null, 'Kode salah. Sisa '.(self::MAKS_PERCOBAAN - $d['percobaan']).' percobaan.', false, null];
        }

        $request->session()->forget($kunci);
        $user = User::where('id', $d['user_id'])->where('aktif', true)->first();

        return $user ? [$user, null, (bool) $d['ingat'], $d['nomor_tujuan'] ?? null] : [null, 'Akun tidak aktif. Hubungi Admin Sekretariat.', false, null];
    }

    public function batal(Request $request, string $tujuan = 'masuk'): void
    {
        $request->session()->forget($this->sesi($tujuan));
    }

    /** 6281234567890 → 62812****7890 */
    public static function samarkan(string $nomor): string
    {
        return strlen($nomor) > 8 ? substr($nomor, 0, 5).str_repeat('*', strlen($nomor) - 9).substr($nomor, -4) : $nomor;
    }

    private function sesi(string $tujuan): string
    {
        abort_unless(isset(self::TUJUAN[$tujuan]), 404);

        return 'otp_wa.'.$tujuan;
    }

    private function hash(string $kode, int $userId, string $tujuan): string
    {
        return hash_hmac('sha256', $tujuan.'|'.$userId.'|'.$kode, (string) config('app.key'));
    }

    private function menitLagi(string $kunci): string
    {
        return 'dalam '.max(1, (int) ceil(RateLimiter::availableIn($kunci) / 60)).' menit';
    }
}
