<?php

namespace App\Services;

use App\Jobs\KirimWhatsApp;
use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\PesanLangsung;
use App\Models\User;
use App\Models\WhatsappPesan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Klien WA gateway mimamch/wa-gateway v5 (https://github.com/mimamch/wa-gateway).
 * Setiap request wajib membawa API key di header `key` (dibuat di dashboard gateway → API Keys).
 *  POST   {host}/message/send-text   {session, to, text}            → {data: {key: {id}}}
 *  POST   {host}/session/start       {session}                      → {qr} | {data: {message: "Connected"}} | 400 Session already exist
 *  GET    {host}/session/{session}                                  → {data: {status, connection: {isConnected}}} | 404
 *  DELETE {host}/session/{session}   (logout perangkat + hapus kredensial session)
 * Galat: kode HTTP + {message}. 400/401/404 bersifat permanen (mis. nomor tidak terdaftar di WhatsApp).
 * Host, session & API key diatur Super Admin di menu Master Data → WhatsApp Gateway.
 */
class WhatsAppService
{
    /** Batas pesan WhatsApp per penerima per jam (mencegah spam / nomor diblokir WhatsApp). */
    public const BATAS_PER_JAM = 20;

    /**
     * Pengaman anti-blokir untuk NOMOR PENGIRIM (gateway tidak resmi diperlakukan WhatsApp seperti HP biasa).
     * Pesan dikirim satu per satu berjeda acak, dibatasi per jam, dan dihentikan otomatis (rem darurat)
     * bila gateway gagal beruntun. Nilai dapat diubah Super Admin di menu WhatsApp Gateway.
     */
    public const JEDA_MIN = 8;          // detik

    public const JEDA_MAKS = 20;        // detik

    public const BATAS_PENGIRIM_PER_JAM = 120;

    public const REM_GAGAL_BERUNTUN = 5;

    /** Pesan yang tertunda lebih lama dari ini tidak dikirim lagi (mis. pengingat SIAP pagi yang tertahan). */
    public const KEDALUWARSA_JAM = 3;

    /** Pesan sama ke orang yang sama dalam rentang ini dilewati (menit). */
    public const MENIT_DUPLIKAT = 10;

    /** Jenis yang dikirim tanpa antre jeda (pesan uji admin). OTP & lupa sandi dikirim langsung, tidak lewat antrean. */
    public const JENIS_PRIORITAS = ['uji'];

    /**
     * Kategori notifikasi yang diteruskan ke WhatsApp (dapat dimatikan per kategori di menu WhatsApp Gateway).
     * Kunci => [label, jenis-jenis Notifikasi / WhatsappPesan]. Jenis yang tidak terdaftar masuk "lainnya".
     */
    public const KATEGORI = [
        'pengingat' => ['Pengingat (beri tugas, SIAP, laporan)', ['pengingat', 'pengingat_bagi', 'pengingat_siap', 'pengingat_laporan']],
        'tugas' => ['Tugas, arahan & instruksi prioritas', ['tugas', 'arahan', 'prioritas']],
        'verifikasi' => ['Verifikasi laporan', ['verifikasi']],
        'pesan' => ['Pesan langsung (teguran, arahan, dialog, undangan)', ['pesan', 'teguran', 'dialog', 'undangan', 'tembusan']],
        'bebas_tugas' => ['Bebas tugas (cuti / izin / sakit)', ['bebas_tugas']],
        'surat' => ['E-Arsip (paraf, disposisi, balasan)', ['surat', 'arsip_paraf', 'arsip_kadis', 'disposisi']],
        'lainnya' => ['Lainnya (evaluasi, Plh, dll.)', []],
    ];

    public static function kategoriJenis(string $jenis): string
    {
        foreach (self::KATEGORI as $k => [, $jenisList]) {
            if (in_array($jenis, $jenisList, true)) {
                return $k;
            }
        }

        return 'lainnya';
    }

    /** @return array<int, string> kunci kategori yang dimatikan */
    public static function kategoriMati(): array
    {
        return array_values(array_filter(explode(',', (string) Pengaturan::get('wa.kategori_mati'))));
    }

    public static function jenisAktif(string $jenis): bool
    {
        return ! in_array(self::kategoriJenis($jenis), self::kategoriMati(), true);
    }

    /**
     * Teruskan notifikasi BRIEF ke WhatsApp penerimanya (pejabat via jabatan: pemegang + Plh aktif;
     * staf via user). Pengguna tanpa nomor WA dilewati diam-diam agar log tidak penuh.
     */
    public function cerminNotifikasi(Notifikasi $n): void
    {
        if (! self::aktif() || ! self::jenisAktif($n->jenis ?? 'info')) {
            return;
        }
        $jab = $n->jabatan_id ? Jabatan::find($n->jabatan_id) : null;
        $penerima = $n->user_id ? User::whereKey($n->user_id)->get() : self::penerimaJabatan($jab);
        foreach ($penerima->filter(fn ($u) => filled($u->no_wa) && $u->aktif) as $u) {
            $this->kirimPersonal($u, $jab, $n->judul, (string) $n->isi, $n->url, $n->jenis ?? 'info', $n);
        }
    }

    /** Teruskan pesan langsung (teguran, arahan, dialog, undangan) beserta isi lengkap & tembusannya. */
    public function cerminPesan(PesanLangsung $p): void
    {
        if (! self::aktif() || ! self::jenisAktif($p->jenis)) {
            return;
        }
        $p->loadMissing('pengirimJabatan', 'pengirimUser', 'penerimaJabatan', 'penerimaUser');
        $dari = $p->pengirimJabatan?->nama ?? $p->pengirimUser?->name ?? 'BRIEF';
        $isi = collect([
            $p->isi,
            $p->konteks ? 'Konteks: '.$p->konteks : null,
            $p->tenggat ? 'Tenggat: '.$p->tenggat->translatedFormat('j F Y') : null,
        ])->filter()->implode("\n");
        $judul = (PesanLangsung::JENIS[$p->jenis] ?? ucfirst($p->jenis)).' dari '.$dari;

        $kirim = function ($penerima, ?Jabatan $jab, string $j) use ($isi, $p) {
            foreach ($penerima->filter(fn ($u) => filled($u->no_wa) && $u->aktif) as $u) {
                $this->kirimPersonal($u, $jab, $j, $isi, route('pesan'), $p->jenis, $p);
            }
        };
        $kirim($p->penerima_user_id ? collect([$p->penerimaUser])->filter() : self::penerimaJabatan($p->penerimaJabatan), $p->penerima_user_id ? null : $p->penerimaJabatan, $judul);
        if ($p->tembusan_jabatan_id) {
            $tembusan = Jabatan::find($p->tembusan_jabatan_id);
            $kirim(self::penerimaJabatan($tembusan), $tembusan, 'Tembusan · '.$judul.' kepada '.$p->penerimaNama());
        }
    }

    public static function terkonfigurasi(): bool
    {
        return filled(Pengaturan::get('wa.host')) && filled(Pengaturan::get('wa.session')) && filled(self::apiKey());
    }

    /** API key gateway: tersimpan terenkripsi di pengaturan, atau dari .env WA_GATEWAY_KEY. */
    public static function apiKey(): ?string
    {
        $simpan = Pengaturan::get('wa.api_key');
        if (filled($simpan)) {
            try {
                return Crypt::decryptString($simpan);
            } catch (Throwable) {
                return null;
            }
        }

        return config('services.wa_gateway.key') ?: null;
    }

    public static function simpanApiKey(?string $key): void
    {
        Pengaturan::set('wa.api_key', filled($key) ? Crypt::encryptString(trim($key)) : null);
    }

    /** Galat dari gateway bersifat permanen (tidak perlu dicoba ulang). */
    public static function galatPermanen(int $status): bool
    {
        return in_array($status, [400, 401, 403, 404, 422], true);
    }

    /** Pesan galat gateway yang mudah dibaca. */
    public static function pesanGalat(Response $res): string
    {
        $pesan = $res->json('message') ?? $res->json('error') ?? str($res->body())->limit(200)->toString();

        return match ($res->status()) {
            401 => 'API key gateway tidak valid atau belum diisi (HTTP 401).',
            default => 'HTTP '.$res->status().': '.$pesan,
        };
    }

    public static function aktif(): bool
    {
        return Pengaturan::get('wa.aktif') === '1' && self::terkonfigurasi();
    }

    public static function formatNomor(?string $nomor): ?string
    {
        $nomor = preg_replace('/[^0-9]/', '', (string) $nomor);
        if ($nomor === '') {
            return null;
        }
        if (str_starts_with($nomor, '0')) {
            $nomor = '62'.substr($nomor, 1);
        } elseif (str_starts_with($nomor, '8')) {
            $nomor = '62'.$nomor;
        }

        return strlen($nomor) >= 10 ? $nomor : null;
    }

    /** Penerima WA sebuah jabatan: pemegang definitif + Plh yang sedang aktif. */
    public static function penerimaJabatan(?Jabatan $jab): Collection
    {
        if (! $jab) {
            return collect();
        }
        $jab->loadMissing('pegawai', 'plh');

        return collect([$jab->pemegang(), $jab->plhAktif() ? $jab->plh : null])->filter()->unique('id')->values();
    }

    /**
     * Format pesan: kop, judul tebal, isi, tautan. Bila penerima diberikan (semua notifikasi selain OTP/lupa sandi),
     * pesan dipersonalisasi — sapaan nama + jabatan + hari/tanggal — dengan susunan kalimat yang berganti-ganti,
     * agar pesan massal tidak identik (pesan identik ke banyak nomor adalah ciri utama spam bagi WhatsApp).
     */
    public static function teks(string $judul, string $isi, ?string $url = null, ?User $penerima = null, ?Jabatan $jabatan = null): string
    {
        $kab = config('brief.instansi.kabupaten');
        if (! $penerima) {
            return collect(['*BRIEF — DPMPTSP Kab. '.$kab.'*', '', '*'.$judul.'*', $isi, $url ? "\nBuka: ".$url : null])
                ->filter(fn ($b) => $b !== null)->implode("\n");
        }

        $kop = self::kop();
        $tautan = $url ? "\n".Arr::random(['Buka: ', 'Lihat di BRIEF: ', 'Tautan: ', 'Selengkapnya: ']).$url : null;
        $penutup = Arr::random([null, 'Terima kasih.', 'Terima kasih atas perhatiannya.', 'Salam kinerja.', 'Kerja benar, benar kerja.']);

        return collect([$kop, '', self::sapaan($penerima, $jabatan), '', '*'.$judul.'*', $isi, $tautan, $penutup ? "\n".$penutup : null])
            ->filter(fn ($b) => $b !== null)->implode("\n");
    }

    /** Kop pesan (variasi acak) agar pesan beruntun tidak identik. */
    public static function kop(): string
    {
        $kab = config('brief.instansi.kabupaten');

        return Arr::random(['*BRIEF — DPMPTSP Kab. '.$kab.'*', '*BRIEF · DPMPTSP Kabupaten '.$kab.'*', '*BRIEF* — DPMPTSP Kab. '.$kab]);
    }

    /**
     * Unsur sapaan personal: nama, jabatan (dengan "Plh." bila penerima sebagai Plh), hari, tanggal, jam, salam.
     *
     * @return array{nama: string, jabatan: ?string, hari: string, tanggal: string, jam: string, salam: string}
     */
    public static function identitas(User $u, ?Jabatan $jabatan = null): array
    {
        $jabatan ??= $u->jabatan;
        $namaJab = null;
        if ($jabatan) {
            $jabatan->loadMissing('pegawai');
            $sebagaiPlh = $jabatan->plh_user_id === $u->id && $jabatan->plhAktif() && $jabatan->pemegang()?->id !== $u->id;
            $namaJab = ($sebagaiPlh ? 'Plh. ' : '').$jabatan->nama;
        }

        return [
            'nama' => $u->name,
            'jabatan' => $namaJab,
            'hari' => now()->translatedFormat('l'),
            'tanggal' => now()->translatedFormat('j F Y'),
            'jam' => now()->format('H.i'),
            'salam' => match (true) {
                now()->hour < 11 => 'pagi',
                now()->hour < 15 => 'siang',
                now()->hour < 18 => 'sore',
                default => 'malam',
            },
        ];
    }

    /**
     * Kalimat pembuka personal: nama, jabatan (Plh bila penerima sebagai Plh), hari & tanggal; pola dipilih acak.
     * $jabatan = jabatan tujuan notifikasi (pejabat); bila kosong dipakai jabatan pegawai itu sendiri.
     */
    public static function sapaan(User $u, ?Jabatan $jabatan = null): string
    {
        ['nama' => $nama, 'jabatan' => $namaJab, 'hari' => $hari, 'tanggal' => $tgl, 'salam' => $salam] = self::identitas($u, $jabatan);

        $pola = $namaJab ? [
            "Selamat {$salam}, {$nama} ({$namaJab}). Berikut informasi BRIEF untuk {$hari}, {$tgl}:",
            "Yth. {$nama}, {$namaJab}. Kami sampaikan pemberitahuan BRIEF hari {$hari}, {$tgl}.",
            "Halo {$nama}, selaku {$namaJab}, ada pemberitahuan BRIEF untuk Anda pada {$hari}, {$tgl}.",
            "{$hari}, {$tgl}\nKepada {$nama} ({$namaJab}), berikut kabar terbaru dari BRIEF:",
            "Selamat {$salam} {$nama}. Untuk {$namaJab}, berikut informasi BRIEF per {$hari}, {$tgl}:",
        ] : [
            "Selamat {$salam}, {$nama}. Berikut informasi BRIEF untuk {$hari}, {$tgl}:",
            "Yth. {$nama}, kami sampaikan pemberitahuan BRIEF hari {$hari}, {$tgl}.",
            "Halo {$nama}, ada pemberitahuan BRIEF untuk Anda pada {$hari}, {$tgl}.",
        ];

        return Arr::random($pola);
    }

    /**
     * Kirim notifikasi personal ke satu pengguna. Notifikasi yang sama (judul + isi) ke orang yang sama dalam
     * MENIT_DUPLIKAT menit dilewati, agar satu kejadian tidak menghasilkan beberapa WA ke orang yang sama.
     */
    public function kirimPersonal(User $u, ?Jabatan $jab, string $judul, string $isi, ?string $url, string $jenis, ?Model $subject = null): WhatsappPesan
    {
        $teks = self::teks($judul, $isi, $url, $u, $jab);
        if (! Cache::add('wa.dup.'.$u->id.'.'.md5($judul.'|'.$isi), 1, now()->addMinutes(self::MENIT_DUPLIKAT))) {
            return WhatsappPesan::create([
                'user_id' => $u->id, 'tujuan' => self::formatNomor($u->no_wa) ?? '-', 'teks' => $teks, 'jenis' => $jenis,
                'status' => 'dilewati', 'galat' => 'Duplikat: pesan yang sama sudah dikirim ke '.$u->name.' dalam '.self::MENIT_DUPLIKAT.' menit terakhir.',
                'subject_type' => $subject?->getMorphClass(), 'subject_id' => $subject?->getKey(),
            ]);
        }

        return $this->antrekanKeUser($u, $teks, $jenis, $subject);
    }

    /** Kirim ke pejabat (via jabatan) atau staf (via user). */
    public function kirimKe(?Jabatan $jab, ?User $user, string $judul, string $isi, ?string $url, string $jenis, ?Model $subject = null): void
    {
        if (! self::jenisAktif($jenis)) {
            return;
        }
        $penerima = $user ? collect([$user]) : self::penerimaJabatan($jab);
        foreach ($penerima as $u) {
            $this->kirimPersonal($u, $user ? null : $jab, $judul, $isi, $url, $jenis, $subject);
        }
    }

    /**
     * Antrekan pesan ke pengguna. Bila tidak bisa dikirim (WA nonaktif, nomor kosong/tidak valid,
     * akun nonaktif, batas anti-spam) tetap dicatat berstatus "dilewati" beserta alasannya.
     */
    public function antrekanKeUser(User $user, string $teks, string $jenis = 'info', ?Model $subject = null): WhatsappPesan
    {
        $tujuan = self::formatNomor($user->no_wa);

        $alasan = match (true) {
            ! self::terkonfigurasi() => 'Gateway WhatsApp belum dikonfigurasi.',
            ! self::aktif() => 'Notifikasi WhatsApp sedang dinonaktifkan.',
            blank($user->no_wa) => 'Nomor WhatsApp '.$user->name.' belum diisi.',
            ! $tujuan => 'Nomor WhatsApp '.$user->name.' tidak valid.',
            ! $user->aktif => 'Akun '.$user->name.' nonaktif.',
            self::jumlahSejamTerakhir($user->id) >= self::BATAS_PER_JAM => 'Batas '.self::BATAS_PER_JAM.' pesan/jam ke '.$user->name.' tercapai (anti-spam).',
            default => null,
        };

        if ($alasan) {
            return WhatsappPesan::create([
                'user_id' => $user->id, 'tujuan' => $tujuan ?? '-', 'teks' => $teks, 'jenis' => $jenis,
                'status' => 'dilewati', 'galat' => $alasan,
                'subject_type' => $subject?->getMorphClass(), 'subject_id' => $subject?->getKey(),
            ]);
        }

        return $this->antrekan($tujuan, $teks, $jenis, $user->id, $subject);
    }

    public function antrekan(string $tujuan, string $teks, string $jenis = 'info', ?int $userId = null, ?Model $subject = null): WhatsappPesan
    {
        $rem = self::rem();
        $pesan = WhatsappPesan::create([
            'user_id' => $userId, 'tujuan' => $tujuan, 'teks' => $teks, 'jenis' => $jenis,
            'subject_type' => $subject?->getMorphClass(), 'subject_id' => $subject?->getKey(),
            'status' => $rem ? 'ditahan' : 'antre', 'galat' => $rem ? 'Ditahan: rem darurat aktif — '.$rem['alasan'] : null,
        ]);

        if (! $rem) {
            $this->jadwalkan($pesan);
        }

        return $pesan->refresh();
    }

    /** Masukkan pesan ke antrean pada slot kirim berikutnya (berjeda acak dari pesan sebelumnya). */
    public function jadwalkan(WhatsappPesan $pesan): void
    {
        $jadwal = in_array($pesan->jenis, self::JENIS_PRIORITAS, true) ? now() : self::slotBerikut();
        $pesan->update(['jadwal_at' => $jadwal]);

        try {
            $job = KirimWhatsApp::dispatch($pesan->id);
            if ($jadwal->isFuture()) {
                $job->delay($jadwal);
            }
            unset($job); // PendingDispatch mengirim job saat dihancurkan
        } catch (Throwable $e) {
            // Gateway gagal saat antrean sinkron: jangan gagalkan aksi pengguna, cukup catat.
            $pesan->update(['status' => 'gagal', 'galat' => str($e->getMessage())->limit(300)->toString()]);
        }
    }

    /** @return array{0: int, 1: int} jeda minimum & maksimum antarpesan (detik) */
    public static function jeda(): array
    {
        $min = max(0, (int) (Pengaturan::get('wa.jeda_min') ?? self::JEDA_MIN));
        $maks = max($min, (int) (Pengaturan::get('wa.jeda_maks') ?? self::JEDA_MAKS));

        return [$min, $maks];
    }

    public static function batasPengirimPerJam(): int
    {
        return max(1, (int) (Pengaturan::get('wa.batas_jam') ?? self::BATAS_PENGIRIM_PER_JAM));
    }

    /**
     * Slot kirim berikutnya: max(sekarang, slot terakhir) lalu slot terakhir dimajukan jeda acak.
     * Contoh 90 pengingat SIAP dengan jeda 8–20 dtk → tersebar ±20 menit, bukan sekaligus.
     */
    public static function slotBerikut(): Carbon
    {
        $ambil = function () {
            [$min, $maks] = self::jeda();
            $slot = max(now()->timestamp, (int) Cache::get('wa.slot_berikut', 0));
            Cache::put('wa.slot_berikut', $slot + random_int($min, $maks), now()->addHours(6));

            return Carbon::createFromTimestamp($slot, config('app.timezone'));
        };

        return rescue(fn () => Cache::lock('wa.slot', 10)->block(5, $ambil), fn () => $ambil(), false);
    }

    /** Perkiraan pesan antre terakhir selesai dikirim. */
    public static function perkiraanSelesai(): ?Carbon
    {
        $t = WhatsappPesan::where('status', 'antre')->max('jadwal_at');

        return $t ? Carbon::parse($t) : null;
    }

    /** Rem darurat aktif? @return array{sejak: string, alasan: string}|null */
    public static function rem(): ?array
    {
        $r = Pengaturan::get('wa.rem');

        return $r ? json_decode($r, true) : null;
    }

    /**
     * Pasang rem darurat: semua pengiriman antre ditahan dan Super Admin diberi tahu di aplikasi (tidak via WA).
     * Dipasang otomatis saat gateway gagal REM_GAGAL_BERUNTUN kali beruntun, atau manual oleh admin.
     */
    public static function pasangRem(string $alasan): void
    {
        if (self::rem()) {
            return;
        }
        Pengaturan::set('wa.rem', json_encode(['sejak' => now()->toDateTimeString(), 'alasan' => $alasan]));
        WhatsappPesan::where('status', 'antre')->update(['status' => 'ditahan', 'galat' => 'Ditahan: rem darurat aktif — '.$alasan]);
        Cache::forget('wa.slot_berikut');
        Cache::forget('wa.gagal_beruntun');

        Notifikasi::tanpaWa(fn () => User::where('role', 'super_admin')->where('aktif', true)->get()
            ->each(fn (User $u) => Notifikasi::create(['user_id' => $u->id, 'jenis' => 'sistem', 'judul' => 'Pengiriman WhatsApp dihentikan',
                'isi' => $alasan.' Periksa nomor & gateway, lalu buka WhatsApp Gateway untuk melanjutkan.', 'url' => route('admin.whatsapp')])));
    }

    /**
     * Lepas rem: pesan "ditahan" yang belum kedaluwarsa diantrekan ulang berjeda; yang sudah lewat dilewati.
     *
     * @return array{0: int, 1: int} [diantrekan ulang, kedaluwarsa]
     */
    public function lepasRem(): array
    {
        Pengaturan::set('wa.rem', null);
        Cache::forget('wa.gagal_beruntun');
        $batas = now()->subHours(self::KEDALUWARSA_JAM);
        $kedaluwarsa = WhatsappPesan::where('status', 'ditahan')->where('created_at', '<', $batas)
            ->update(['status' => 'dilewati', 'galat' => 'Kedaluwarsa: tertahan lebih dari '.self::KEDALUWARSA_JAM.' jam.']);
        $ulang = 0;
        WhatsappPesan::where('status', 'ditahan')->orderBy('id')->each(function (WhatsappPesan $p) use (&$ulang) {
            $p->update(['status' => 'antre', 'galat' => null]);
            $this->jadwalkan($p);
            $ulang++;
        });

        return [$ulang, $kedaluwarsa];
    }

    /** Catat hasil kirim untuk rem otomatis: sukses mereset hitungan, gagal beruntun memasang rem. */
    public static function catatHasil(bool $sukses, ?string $galat = null): void
    {
        if ($sukses) {
            Cache::forget('wa.gagal_beruntun');

            return;
        }
        Cache::add('wa.gagal_beruntun', 0, now()->addMinutes(30));
        if (Cache::increment('wa.gagal_beruntun') >= self::REM_GAGAL_BERUNTUN) {
            self::pasangRem('Gateway gagal mengirim '.self::REM_GAGAL_BERUNTUN.' kali berturut-turut (terakhir: '.str($galat)->limit(120).'). Kemungkinan perangkat terputus atau nomor dibatasi WhatsApp.');
        }
    }

    public function kirimTeks(string $tujuan, string $teks): Response
    {
        return $this->klien()->post('/message/send-text', ['session' => Pengaturan::get('wa.session'), 'to' => $tujuan, 'text' => $teks]);
    }

    /**
     * Mulai session & minta QR.
     *
     * @return array{qr?: string, status?: string, error?: string, exists?: bool}
     */
    public function mulaiSesi(): array
    {
        try {
            $res = $this->klien()->post('/session/start', ['session' => Pengaturan::get('wa.session')]);
        } catch (Throwable $e) {
            return ['error' => 'Tidak dapat terhubung ke gateway: '.$e->getMessage()];
        }

        if ($res->successful()) {
            if (filled($res->json('qr'))) {
                return ['qr' => $res->json('qr')];
            }

            // Sudah pernah ditautkan → langsung tersambung tanpa QR
            return str_contains(strtolower((string) $res->json('data.message')), 'connected')
                ? ['status' => 'connected']
                : ['error' => 'Respons gateway tanpa QR: '.str($res->body())->limit(150)];
        }

        $galat = self::pesanGalat($res);

        return ['error' => $galat, 'exists' => $res->status() === 400 && str_contains(strtolower($galat), 'already exist')];
    }

    /** Logout perangkat & hapus session di gateway (DELETE /session/{session}). */
    public function putusSesi(): array
    {
        try {
            $res = $this->klien()->delete('/session/'.rawurlencode((string) Pengaturan::get('wa.session')));
        } catch (Throwable $e) {
            return ['error' => 'Tidak dapat terhubung ke gateway: '.$e->getMessage()];
        }

        return $res->successful() || $res->status() === 404 ? ['ok' => true] : ['error' => self::pesanGalat($res)];
    }

    /**
     * Status perangkat terakhir yang tersimpan.
     *
     * @return array{state: string, message: ?string, checked_at: ?string}
     */
    public static function koneksi(): array
    {
        if (! self::terkonfigurasi()) {
            return ['state' => 'unconfigured', 'message' => null, 'checked_at' => null];
        }

        return [
            'state' => Pengaturan::get('wa.koneksi') ?: 'unknown',
            'message' => Pengaturan::get('wa.koneksi_pesan'),
            'checked_at' => Pengaturan::get('wa.koneksi_dicek'),
        ];
    }

    /** Simpan status koneksi: connected | needs_scan | unreachable. */
    public static function ingatKoneksi(?string $state, ?string $pesan = null): void
    {
        Pengaturan::set('wa.koneksi', $state);
        Pengaturan::set('wa.koneksi_pesan', $pesan);
        Pengaturan::set('wa.koneksi_dicek', $state ? now()->toDateTimeString() : null);
    }

    /**
     * Status session dari gateway TANPA memulai/mereset session (tidak membuat QR baru).
     *
     * @return array{status: string, error?: string}
     */
    public function statusSesi(): array
    {
        try {
            $res = $this->klien()->timeout(10)->get('/session/'.rawurlencode((string) Pengaturan::get('wa.session')));
        } catch (Throwable $e) {
            return ['status' => 'unknown', 'error' => 'Tidak dapat terhubung ke gateway: '.$e->getMessage()];
        }

        if ($res->status() === 404) {
            return ['status' => 'not_found'];
        }
        if (! $res->successful()) {
            return ['status' => 'unknown', 'error' => self::pesanGalat($res)];
        }

        $status = $res->json('data.status');
        if ($res->json('data.connection.isConnected') === true) {
            $status = 'connected';
        }

        return ['status' => in_array($status, ['connected', 'connecting', 'disconnected'], true) ? $status : 'unknown'];
    }

    /**
     * Periksa & simpan status perangkat (hanya membaca status, aman dipanggil berkala).
     *
     * @return array{state: string, message: ?string, checked_at: ?string}
     */
    public function cekKoneksi(): array
    {
        if (! self::terkonfigurasi()) {
            return self::koneksi();
        }

        $hasil = $this->statusSesi();
        [$state, $pesan] = match (true) {
            isset($hasil['error']) => ['unreachable', $hasil['error']],
            $hasil['status'] === 'connected' => ['connected', null],
            $hasil['status'] === 'connecting' => ['needs_scan', 'Menunggu scan QR.'],
            default => ['needs_scan', 'Perangkat belum ditautkan. Scan QR untuk menghubungkan.'],
        };
        self::ingatKoneksi($state, $pesan);

        return self::koneksi();
    }

    private static function jumlahSejamTerakhir(int $userId): int
    {
        return WhatsappPesan::where('user_id', $userId)->whereIn('status', ['antre', 'terkirim'])->where('created_at', '>=', now()->subHour())->count();
    }

    /**
     * Klien HTTP ke gateway: base URL + API key (header `key`); verifikasi sertifikat TLS aktif
     * kecuali dimatikan admin (gateway self-signed).
     */
    private function klien(): PendingRequest
    {
        $klien = Http::baseUrl(rtrim((string) Pengaturan::get('wa.host'), '/'))
            ->acceptJson()->asJson()->timeout(15)
            ->withHeaders(['key' => (string) self::apiKey()])
            ->withOptions(['allow_redirects' => false]);

        return Pengaturan::get('wa.verifikasi_tls') === '0' ? $klien->withoutVerifying() : $klien;
    }
}
