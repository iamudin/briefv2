<?php

namespace App\Services;

use App\Enums\Jenjang;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Jabatan;
use App\Models\RiwayatJabatan;
use App\Models\Unit;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Impor struktur jabatan dan data pegawai dari Excel (XLSX) atau CSV.
 *
 * Kunci: jabatan dicocokkan dengan kode_jabatan (atau "ID-<n>" hasil ekspor),
 * pegawai dicocokkan dengan NIP lalu email. Impor bersifat tambah/perbarui;
 * data jabatan (tupoksi, arahan, riwayat) tidak pernah dihapus.
 */
class ImporService
{
    public const KOLOM_STRUKTUR = [
        'kode_jabatan' => ['Kode jabatan*', 'Kunci unik, mis. KB_PEL. Wajib KADIS dan SEKRETARIS untuk dua jabatan tersebut.'],
        'nama_jabatan' => ['Nama jabatan*', 'Sesuai Perbup SOTK / SK.'],
        'jenjang' => ['Jenjang*', 'kadis, eselon3, jf_madya, eselon4, jf_muda, staf, pendukung'],
        'eselon' => ['Eselon', 'mis. III.a (opsional)'],
        'kode_atasan' => ['Kode atasan*', 'Kode jabatan atasan langsung. Kosong hanya untuk Kepala Dinas.'],
        'unit' => ['Unit*', 'Nama unit kerja, mis. Tim Perizinan Berusaha'],
        'unit_induk' => ['Unit induk', 'Nama unit induk, mis. Bidang Pelayanan Perizinan & MPP'],
        'jenis_unit' => ['Jenis unit', 'pimpinan, sekretariat, bidang, subbagian, tim, pendukung (boleh kosong)'],
        'nama_tim' => ['Nama tim', 'Untuk Ketua Tim / JF (opsional)'],
        'aktif' => ['Aktif', 'ya / tidak (bawaan: ya)'],
    ];

    public const KOLOM_PEGAWAI = [
        'nama' => ['Nama*', 'Nama lengkap dengan gelar'],
        'nip' => ['NIP', '18 digit, format sel TEKS. Kosongkan untuk Non-ASN.'],
        'email' => ['Email*', 'Dipakai untuk login'],
        'no_wa' => ['No. WA', '08… atau 628…'],
        'status_kepegawaian' => ['Status', 'PNS, PPPK, Non-ASN'],
        'kode_jabatan' => ['Kode jabatan', 'Kode dari sheet Struktur'],
        'tmt_jabatan' => ['TMT jabatan', 'Tanggal mulai, mis. 2026-01-02 atau 02/01/2026'],
        'dasar_sk' => ['Dasar SK', 'Nomor SK penempatan (opsional)'],
        'peran' => ['Peran sistem', 'pegawai, operator_surat, admin, super_admin (bawaan: pegawai)'],
        'aktif' => ['Aktif', 'ya / tidak (bawaan: ya)'],
    ];

    // ------------------------------------------------------------------ baca

    /** @return array{struktur: array<int, array>, pegawai: array<int, array>} baris diberi nomor baris Excel */
    public function baca(string $path, string $ekstensi): array
    {
        $hasil = ['struktur' => [], 'pegawai' => []];
        $ekstensi = strtolower($ekstensi);
        if ($ekstensi === 'csv' || $ekstensi === 'txt') {
            $baris1 = (string) fgets(fopen($path, 'r'));
            $opt = new CsvOptions;
            $opt->FIELD_DELIMITER = substr_count($baris1, ';') > substr_count($baris1, ',') ? ';' : ',';
            $reader = new CsvReader($opt);
        } else {
            $reader = new XlsxReader;
        }
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            $header = null;
            $jenis = null;
            $no = 0;
            foreach ($sheet->getRowIterator() as $row) {
                $no++;
                $nilai = $row->toArray();
                if ($header === null) {
                    $norm = array_map(fn ($h) => $this->normalHeader((string) $h), $nilai);
                    if (in_array('kode_jabatan', $norm) && in_array('nama_jabatan', $norm)) {
                        $jenis = 'struktur';
                    } elseif (in_array('nama', $norm) && in_array('email', $norm)) {
                        $jenis = 'pegawai';
                    }
                    if ($jenis) {
                        $header = $norm;
                    }

                    continue;
                }
                if (! $jenis || $row->isEmpty() || collect($nilai)->filter(fn ($v) => trim((string) $this->sel($v)) !== '')->isEmpty()) {
                    continue;
                }
                $data = ['_baris' => $no, '_sheet' => $sheet->getName()];
                foreach ($header as $i => $k) {
                    if ($k !== '') {
                        $data[$k] = $this->sel($nilai[$i] ?? null);
                    }
                }
                // Baris contoh/penjelasan di bawah judul diabaikan
                if (str_starts_with((string) ($data['kode_jabatan'] ?? $data['nama'] ?? ''), '#')) {
                    continue;
                }
                $hasil[$jenis][] = $data;
            }
        }
        $reader->close();

        return $hasil;
    }

    protected function normalHeader(string $h): string
    {
        $h = Str::of($h)->lower()->replace(['*', '.'], '')->replaceMatches('/\(.*?\)/', '')->trim()->replaceMatches('/[\s\-\/]+/', '_')->toString();
        $alias = [
            'kode' => 'kode_jabatan', 'jabatan' => 'nama_jabatan', 'nama_unit' => 'unit', 'atasan' => 'kode_atasan',
            'no_wa' => 'no_wa', 'nomor_wa' => 'no_wa', 'whatsapp' => 'no_wa', 'status' => 'status_kepegawaian',
            'tmt' => 'tmt_jabatan', 'sk' => 'dasar_sk', 'nomor_sk' => 'dasar_sk', 'role' => 'peran', 'peran_sistem' => 'peran',
            'status_pegawai' => 'status_kepegawaian', 'nama_pegawai' => 'nama', 'nama_lengkap' => 'nama',
        ];

        return $alias[$h] ?? $h;
    }

    protected function sel(mixed $v): string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        if (is_int($v) && abs($v) >= 1e15) {
            return '!ANGKA:'.$v;
        }
        if (is_float($v)) {
            // Angka besar (NIP diketik sebagai angka) kehilangan presisi di Excel
            return abs($v) >= 1e15 ? '!ANGKA:'.sprintf('%.0f', $v) : rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');
        }

        return trim((string) $v);
    }

    // --------------------------------------------------------------- periksa

    public function jenjang(string $v): ?Jenjang
    {
        $s = Str::of($v)->lower()->replace(['_', '-', '.'], ' ')->squish()->toString();
        if ($s === '') {
            return null;
        }
        if ($e = Jenjang::tryFrom(str_replace(' ', '_', $s))) {
            return $e;
        }

        return match (true) {
            str_contains($s, 'kepala dinas') || $s === 'kadis' || str_contains($s, 'eselon ii') && ! str_contains($s, 'iii') => Jenjang::Kadis,
            str_contains($s, 'madya') => Jenjang::JfMadya,
            str_contains($s, 'muda') || str_contains($s, 'ketua tim') => Jenjang::JfMuda,
            str_contains($s, 'eselon iv') || $s === 'iv' => Jenjang::Eselon4,
            str_contains($s, 'eselon iii') || $s === 'iii' => Jenjang::Eselon3,
            str_contains($s, 'pendukung') || str_contains($s, 'satpam') || str_contains($s, 'cleaning') || str_contains($s, 'pengemudi') => Jenjang::Pendukung,
            str_contains($s, 'staf') || str_contains($s, 'pelaksana') || str_contains($s, 'pertama') || str_contains($s, 'terampil') => Jenjang::Staf,
            default => null,
        };
    }

    /** Cari jabatan di DB dengan kode atau "ID-<n>". */
    protected function jabatanDb(string $kode, Collection $db): ?Jabatan
    {
        if (preg_match('/^ID-(\d+)$/i', $kode, $m)) {
            return $db->firstWhere('id', (int) $m[1]);
        }

        return $db->first(fn ($j) => strcasecmp((string) $j->kode, $kode) === 0);
    }

    protected function tanggal(string $v): ?string
    {
        if ($v === '') {
            return null;
        }
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'j/n/Y'] as $f) {
            try {
                $d = Date::createFromFormat($f, $v);
                if ($d && $d->format($f) === $v) {
                    return $d->toDateString();
                }
            } catch (\Throwable) {
            }
        }
        if (is_numeric($v) && (int) $v > 20000 && (int) $v < 80000) { // nomor seri tanggal Excel
            return Date::create(1899, 12, 30)->addDays((int) $v)->toDateString();
        }

        return null;
    }

    protected function yaTidak(string $v): bool
    {
        return ! in_array(Str::lower(trim($v)), ['tidak', 'no', 'n', '0', 'false', 'nonaktif', 't'], true);
    }

    /**
     * Validasi seluruh baris tanpa menyimpan.
     *
     * @return array{struktur: array, pegawai: array, ringkas: array, galat: int}
     */
    public function periksa(array $data, bool $bolehPeran = false): array
    {
        $dbJab = Jabatan::with('unit')->get();
        $dbUnit = Unit::pluck('nama')->map(fn ($n) => Str::lower($n))->all();
        $struktur = [];
        $kodeFile = [];
        $unitFile = [];

        foreach ($data['struktur'] as $r) {
            $unitFile[Str::lower($r['unit'] ?? '')] = true;
        }

        foreach ($data['struktur'] as $r) {
            $g = [];
            $kode = strtoupper(trim($r['kode_jabatan'] ?? ''));
            if ($kode === '') {
                $g[] = 'Kode jabatan kosong.';
            } elseif (isset($kodeFile[$kode])) {
                $g[] = "Kode $kode ganda (baris {$kodeFile[$kode]}).";
            } elseif (! preg_match('/^[A-Z0-9_\-\.]{2,40}$/', $kode)) {
                $g[] = 'Kode hanya huruf/angka/_/-, 2–40 karakter.';
            }
            $kodeFile[$kode] = $r['_baris'];
            if (blank($r['nama_jabatan'] ?? null)) {
                $g[] = 'Nama jabatan kosong.';
            }
            $jen = $this->jenjang($r['jenjang'] ?? '');
            if (! $jen) {
                $g[] = 'Jenjang "'.($r['jenjang'] ?? '').'" tidak dikenali.';
            }
            if (blank($r['unit'] ?? null)) {
                $g[] = 'Unit kosong.';
            }
            $induk = Str::lower($r['unit_induk'] ?? '');
            if ($induk !== '' && ! isset($unitFile[$induk]) && ! in_array($induk, $dbUnit, true)) {
                $g[] = 'Unit induk "'.$r['unit_induk'].'" tidak ditemukan.';
            }
            if ($induk !== '' && $induk === Str::lower($r['unit'] ?? '')) {
                $g[] = 'Unit induk tidak boleh sama dengan unit itu sendiri.';
            }
            if (filled($r['jenis_unit'] ?? null) && ! array_key_exists(Str::lower($r['jenis_unit']), Unit::JENIS)) {
                $g[] = 'Jenis unit tidak dikenali.';
            }
            $ada = $kode ? $this->jabatanDb($kode, $dbJab) : null;
            $struktur[] = ['r' => $r + ['kode_jabatan' => $kode], 'jenjang' => $jen, 'ada' => $ada, 'galat' => $g, 'aksi' => $ada ? 'ubah' : 'baru'];
        }

        // Atasan & siklus
        $atasanDari = [];
        foreach ($struktur as $i => $s) {
            $ka = strtoupper(trim($s['r']['kode_atasan'] ?? ''));
            $kode = $s['r']['kode_jabatan'];
            if ($ka === '') {
                if ($s['jenjang'] && $s['jenjang'] !== Jenjang::Kadis) {
                    $struktur[$i]['galat'][] = 'Kode atasan wajib diisi (kecuali Kepala Dinas).';
                }

                continue;
            }
            if ($ka === $kode) {
                $struktur[$i]['galat'][] = 'Atasan tidak boleh dirinya sendiri.';

                continue;
            }
            if (! isset($kodeFile[$ka]) && ! $this->jabatanDb($ka, $dbJab)) {
                $struktur[$i]['galat'][] = "Kode atasan $ka tidak ada di berkas maupun data.";

                continue;
            }
            $atasanDari[$kode] = $ka;
        }
        foreach ($atasanDari as $k => $a) {
            $lihat = [$k => true];
            $c = $a;
            for ($n = 0; $n < 60 && $c && isset($atasanDari[$c]); $n++) {
                if (isset($lihat[$c])) {
                    foreach ($struktur as $i => $s) {
                        if ($s['r']['kode_jabatan'] === $k) {
                            $struktur[$i]['galat'][] = 'Rantai atasan berputar (siklus).';
                        }
                    }
                    break;
                }
                $lihat[$c] = true;
                $c = $atasanDari[$c];
            }
        }

        // Pegawai
        $dbUser = User::get(['id', 'name', 'nip', 'email', 'jabatan_id', 'role']);
        $jenjangKode = collect($struktur)->mapWithKeys(fn ($s) => [$s['r']['kode_jabatan'] => $s['jenjang']])->all();
        $pegawai = [];
        $nipFile = $emailFile = $pejabatFile = [];
        foreach ($data['pegawai'] as $r) {
            $g = [];
            $w = [];
            $nip = preg_replace('/\s+/', '', $r['nip'] ?? '');
            $email = Str::lower(trim($r['email'] ?? ''));
            if (blank($r['nama'] ?? null)) {
                $g[] = 'Nama kosong.';
            }
            if (str_starts_with($nip, '!ANGKA:')) {
                $g[] = 'NIP tersimpan sebagai angka sehingga digit terakhir hilang. Ubah format sel NIP menjadi Teks lalu ketik ulang.';
                $nip = '';
            } elseif ($nip !== '' && ! preg_match('/^\d{18}$/', $nip)) {
                $g[] = 'NIP harus 18 digit.';
            } elseif ($nip !== '' && isset($nipFile[$nip])) {
                $g[] = "NIP ganda (baris {$nipFile[$nip]}).";
            }
            if ($nip !== '') {
                $nipFile[$nip] = $r['_baris'];
            }
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $g[] = 'Email tidak valid.';
            } elseif (isset($emailFile[$email])) {
                $g[] = "Email ganda (baris {$emailFile[$email]}).";
            }
            $emailFile[$email] = $r['_baris'];

            $byNip = $nip ? $dbUser->firstWhere('nip', $nip) : null;
            $byEmail = $dbUser->first(fn ($u) => Str::lower($u->email) === $email);
            if ($byNip && $byEmail && $byNip->id !== $byEmail->id) {
                $g[] = 'NIP milik '.$byNip->name.', tetapi email milik '.$byEmail->name.'.';
            }
            $ada = $byNip ?? $byEmail;

            $status = Str::lower($r['status_kepegawaian'] ?? '');
            $status = match (true) {
                $status === '' => $nip ? 'PNS' : 'Non-ASN',
                str_contains($status, 'pppk') || str_contains($status, 'p3k') => 'PPPK',
                str_contains($status, 'pns') || str_contains($status, 'cpns') => 'PNS',
                default => 'Non-ASN',
            };
            $wa = preg_replace('/[^\d]/', '', $r['no_wa'] ?? '');
            if ($wa !== '' && ! preg_match('/^(08|628)\d{7,12}$/', $wa)) {
                $g[] = 'Nomor WA tidak valid.';
            }

            $kodeJab = strtoupper(trim($r['kode_jabatan'] ?? ''));
            $jabDb = $kodeJab ? $this->jabatanDb($kodeJab, $dbJab) : null;
            $jen = $kodeJab ? ($jenjangKode[$kodeJab] ?? $jabDb?->jenjang) : null;
            if ($kodeJab !== '' && ! array_key_exists($kodeJab, $jenjangKode) && ! $jabDb) {
                $g[] = "Kode jabatan $kodeJab tidak ditemukan.";
            }
            $aktif = $this->yaTidak($r['aktif'] ?? 'ya');
            if ($jen && $jen->isPejabat() && $aktif) {
                if (isset($pejabatFile[$kodeJab])) {
                    $g[] = "Jabatan pejabat $kodeJab sudah diisi baris {$pejabatFile[$kodeJab]} (hanya satu pemegang).";
                }
                $pejabatFile[$kodeJab] = $r['_baris'];
                if ($jabDb && ($h = $dbUser->first(fn ($u) => $u->jabatan_id === $jabDb->id)) && $h->id !== $ada?->id) {
                    $w[] = $h->name.' akan dilepas dari jabatan ini.';
                }
            }
            $tmt = $this->tanggal($r['tmt_jabatan'] ?? '');
            if (filled($r['tmt_jabatan'] ?? null) && ! $tmt) {
                $g[] = 'TMT jabatan bukan tanggal yang dikenali.';
            }
            $peran = Str::of($r['peran'] ?? '')->lower()->replace([' ', '-'], '_')->toString();
            $peran = match ($peran) {
                '' => $ada?->role?->value ?? 'pegawai', // kolom kosong: pertahankan peran yang ada (mis. operator_surat)
                'pegawai' => 'pegawai',
                'admin', 'admin_sekretariat' => 'admin',
                'operator_surat', 'operator', 'operator_e_arsip' => 'operator_surat',
                'super_admin', 'superadmin' => 'super_admin',
                default => null,
            };
            if (! $peran) {
                $g[] = 'Peran tidak dikenali.';
            } elseif (! in_array($peran, Role::untukAdmin(), true) && ! $bolehPeran) {
                $w[] = 'Peran diabaikan (hanya Super Admin yang dapat menetapkan peran).';
                $peran = $ada?->role?->value ?? 'pegawai';
            }

            $pegawai[] = ['r' => $r, 'nip' => $nip ?: null, 'email' => $email, 'wa' => $wa ?: null, 'status' => $status, 'kode' => $kodeJab ?: null,
                'tmt' => $tmt, 'peran' => $peran, 'aktif' => $aktif, 'ada' => $ada, 'galat' => $g, 'peringatan' => $w, 'aksi' => $ada ? 'ubah' : 'baru'];
        }

        if (! collect($struktur)->contains(fn ($s) => $s['jenjang'] === Jenjang::Kadis) && ! $dbJab->contains(fn ($j) => $j->jenjang === Jenjang::Kadis)) {
            $peringatanUmum[] = 'Belum ada jabatan berjenjang Kepala Dinas.';
        }

        $galat = collect($struktur)->sum(fn ($s) => count($s['galat'])) + collect($pegawai)->sum(fn ($p) => count($p['galat']));

        return [
            'struktur' => $struktur,
            'pegawai' => $pegawai,
            'galat' => $galat,
            'peringatan' => $peringatanUmum ?? [],
            'ringkas' => [
                'jabatan_baru' => collect($struktur)->where('aksi', 'baru')->count(),
                'jabatan_ubah' => collect($struktur)->where('aksi', 'ubah')->count(),
                'pegawai_baru' => collect($pegawai)->where('aksi', 'baru')->count(),
                'pegawai_ubah' => collect($pegawai)->where('aksi', 'ubah')->count(),
            ],
        ];
    }

    // -------------------------------------------------------------- terapkan

    /**
     * @param  array{kata_sandi?: ?string, nonaktifkan_lainnya?: bool, oleh?: ?int}  $opsi
     */
    public function terapkan(array $hasil, array $opsi = []): array
    {
        abort_if($hasil['galat'] > 0, 422, 'Masih ada galat pada berkas.');
        $hitung = ['unit_baru' => 0, 'jabatan_baru' => 0, 'jabatan_ubah' => 0, 'pegawai_baru' => 0, 'pegawai_ubah' => 0, 'mutasi' => 0, 'dinonaktifkan' => 0];
        $svc = app(PegawaiService::class);

        DB::transaction(function () use ($hasil, $opsi, &$hitung, $svc) {
            // 1. Unit
            $unitPer = [];
            $cariUnit = function (string $nama) use (&$unitPer) {
                $k = Str::lower($nama);

                return $unitPer[$k] ??= Unit::whereRaw('lower(nama) = ?', [$k])->first();
            };
            foreach ($hasil['struktur'] as $s) {
                $r = $s['r'];
                foreach (array_filter([$r['unit_induk'] ?? null, $r['unit']]) as $nama) {
                    if (! $cariUnit($nama)) {
                        $u = Unit::create(['nama' => $nama, 'jenis' => $this->tebakJenis($nama), 'urutan' => (Unit::max('urutan') ?? 0) + 1]);
                        $unitPer[Str::lower($nama)] = $u;
                        $hitung['unit_baru']++;
                    }
                }
            }
            foreach ($hasil['struktur'] as $s) {
                $r = $s['r'];
                $u = $cariUnit($r['unit']);
                $upd = [];
                if (filled($r['unit_induk'] ?? null)) {
                    $indukId = $cariUnit($r['unit_induk'])->id;
                    if (! $u->akanSiklus($indukId)) {
                        $upd['parent_id'] = $indukId;
                    }
                }
                if (filled($r['jenis_unit'] ?? null)) {
                    $upd['jenis'] = Str::lower($r['jenis_unit']);
                }
                if ($upd) {
                    $u->update($upd);
                }
            }

            // 2. Jabatan (atasan diisi setelah semua jabatan ada)
            $jabPer = [];
            foreach ($hasil['struktur'] as $i => $s) {
                $r = $s['r'];
                $j = $s['ada'] ? Jabatan::find($s['ada']->id) : new Jabatan;
                $kodeSimpan = preg_match('/^ID-\d+$/i', $r['kode_jabatan']) ? $j->kode : $r['kode_jabatan'];
                $j->fill([
                    'nama' => $r['nama_jabatan'], 'kode' => $kodeSimpan, 'jenjang' => $s['jenjang'], 'eselon' => ($r['eselon'] ?? '') ?: null,
                    'unit_id' => $cariUnit($r['unit'])->id, 'nama_tim' => ($r['nama_tim'] ?? '') ?: null,
                    'aktif' => $this->yaTidak($r['aktif'] ?? 'ya'),
                ]);
                if (! $j->exists) {
                    $j->urutan = (Jabatan::max('urutan') ?? 0) + 1;
                    $hitung['jabatan_baru']++;
                } elseif ($j->isDirty()) {
                    $hitung['jabatan_ubah']++;
                }
                $j->save();
                $jabPer[$r['kode_jabatan']] = $j;
            }
            $semua = Jabatan::all();
            foreach ($hasil['struktur'] as $s) {
                $ka = strtoupper(trim($s['r']['kode_atasan'] ?? ''));
                $atasan = $ka === '' ? null : ($jabPer[$ka] ?? $this->jabatanDb($ka, $semua));
                $jabPer[$s['r']['kode_jabatan']]->update(['atasan_id' => $atasan?->id]);
            }

            // 3. Pegawai
            $semua = Jabatan::all();
            $diFile = [];
            foreach ($hasil['pegawai'] as $p) {
                $u = $p['ada'] ? User::find($p['ada']->id) : new User;
                $u->fill([
                    'name' => $p['r']['nama'], 'nip' => $p['nip'], 'email' => $p['email'], 'no_wa' => $p['wa'],
                    'status_kepegawaian' => $p['status'], 'role' => $p['peran'], 'aktif' => $p['aktif'],
                ]);
                if (! $u->exists) {
                    $u->password = Hash::make($opsi['kata_sandi'] ?? Str::random(16));
                    $u->email_verified_at = now();
                    $hitung['pegawai_baru']++;
                } elseif ($u->isDirty()) {
                    $hitung['pegawai_ubah']++;
                }
                $u->save();
                $jab = $p['kode'] && $p['aktif'] ? ($jabPer[$p['kode']] ?? $this->jabatanDb($p['kode'], $semua)) : null;
                if ((int) $u->jabatan_id !== (int) $jab?->id) {
                    $svc->tetapkanJabatan($u, $jab?->id, $p['tmt'], ($p['r']['dasar_sk'] ?? '') ?: null, $opsi['oleh'] ?? null);
                    $hitung['mutasi']++;
                }
                $diFile[] = $u->id;
            }

            if (! empty($opsi['nonaktifkan_lainnya'])) {
                foreach (User::whereNotIn('id', $diFile)->where('aktif', true)->whereIn('role', Role::untukAdmin())->get() as $u) {
                    $svc->tetapkanJabatan($u, null, today(), 'Tidak ada di berkas impor', $opsi['oleh'] ?? null);
                    $u->update(['aktif' => false]);
                    $hitung['dinonaktifkan']++;
                }
            }

            AuditLog::catat('impor_data', null, $hitung);
        });

        return $hitung;
    }

    protected function tebakJenis(string $nama): string
    {
        $n = Str::lower($nama);

        return match (true) {
            str_contains($n, 'pimpinan') || str_contains($n, 'kepala dinas') => 'pimpinan',
            str_starts_with($n, 'sekretariat') => 'sekretariat',
            str_starts_with($n, 'bidang') => 'bidang',
            str_starts_with($n, 'subbag') || str_starts_with($n, 'sub bag') => 'subbagian',
            str_contains($n, 'pendukung') || str_contains($n, 'satpam') => 'pendukung',
            default => 'tim',
        };
    }

    // ---------------------------------------------------------------- tulis

    /** Tulis templat XLSX. $isi = true mengisi dengan data saat ini (untuk diedit lalu diimpor ulang). */
    public function tulisTemplat(string $path, bool $isi = true): void
    {
        $opt = new XlsxOptions;
        $opt->setColumnWidth(18, 1);
        $opt->setColumnWidth(38, 2);
        $opt->setColumnWidth(14, 3, 4);
        $opt->setColumnWidth(18, 5);
        $opt->setColumnWidth(34, 6, 7);
        $opt->setColumnWidth(14, 8, 9, 10);
        $w = new XlsxWriter($opt);
        $w->openToFile($path);
        $judul = (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor('0E2B4B');
        $ket = (new Style)->setFontItalic()->setFontColor('5B6474')->setShouldWrapText(true);
        $teks = (new Style)->setFormat('@');

        // Petunjuk
        $w->getCurrentSheet()->setName('Petunjuk');
        foreach ([
            ['IMPOR DATA BRIEF — DPMPTSP Kabupaten Bengkalis'],
            [''],
            ['1. Isi sheet "Struktur" (unit & jabatan) lalu sheet "Pegawai". Kolom bertanda * wajib.'],
            ['2. Kode jabatan adalah kunci. Gunakan KADIS untuk Kepala Dinas dan SEKRETARIS untuk Sekretaris.'],
            ['   Kode "ID-<angka>" berasal dari ekspor sistem untuk jabatan yang belum berkode; biarkan apa adanya.'],
            ['3. Jenjang: kadis, eselon3, jf_madya, eselon4, jf_muda (Ketua Tim), staf, pendukung.'],
            ['4. Data pejabat (tupoksi, arahan, teguran) melekat pada jabatan. Mengganti pegawai di jabatan pejabat = mutasi; riwayat jabatan tetap.'],
            ['5. Satu jabatan pejabat hanya boleh satu pegawai aktif. Jabatan staf boleh banyak pegawai.'],
            ['6. Format sel NIP harus TEKS (18 digit) agar digit terakhir tidak hilang.'],
            ['7. Impor bersifat tambah/perbarui: pegawai dicocokkan dengan NIP, lalu email. Tidak ada data yang dihapus.'],
            ['8. Unggah di menu Master Data → Impor Data, periksa pratinjau, lalu Terapkan.'],
        ] as $i => $baris) {
            $w->addRow(Row::fromValues($baris, $i === 0 ? (new Style)->setFontBold()->setFontSize(14) : null));
        }

        // Struktur
        $w->addNewSheetAndMakeItCurrent()->setName('Struktur');
        $w->addRow(Row::fromValues(array_column(self::KOLOM_STRUKTUR, 0), $judul));
        $w->addRow(Row::fromValues(array_map(fn ($k) => '# '.$k, array_column(self::KOLOM_STRUKTUR, 1)), $ket));
        if ($isi) {
            foreach (Jabatan::with('unit.parent', 'atasan')->orderBy('urutan')->get() as $j) {
                $w->addRow(Row::fromValues([
                    $j->kode ?? 'ID-'.$j->id, $j->nama, $j->jenjang->value, $j->eselon, $j->atasan ? ($j->atasan->kode ?? 'ID-'.$j->atasan->id) : '',
                    $j->unit->nama, $j->unit->parent?->nama, $j->unit->jenis, $j->nama_tim, $j->aktif ? 'ya' : 'tidak',
                ], $teks));
            }
        } else {
            foreach ([
                ['KADIS', 'Kepala Dinas', 'kadis', 'II.b', '', 'Pimpinan', '', 'pimpinan', '', 'ya'],
                ['SEKRETARIS', 'Sekretaris', 'eselon3', 'III.a', 'KADIS', 'Sekretariat', 'Pimpinan', 'sekretariat', '', 'ya'],
                ['KB_PEL', 'Kepala Bidang Pelayanan Perizinan', 'eselon3', 'III.b', 'KADIS', 'Bidang Pelayanan Perizinan & MPP', 'Pimpinan', 'bidang', '', 'ya'],
                ['KT_BER', 'Ketua Tim Perizinan Berusaha', 'jf_muda', '', 'KB_PEL', 'Tim Perizinan Berusaha', 'Bidang Pelayanan Perizinan & MPP', 'tim', 'Tim Perizinan Berusaha', 'ya'],
                ['BER_VER', 'Pelaksana Verifikasi Berkas', 'staf', '', 'KT_BER', 'Tim Perizinan Berusaha', 'Bidang Pelayanan Perizinan & MPP', 'tim', '', 'ya'],
            ] as $b) {
                $w->addRow(Row::fromValues($b, $teks));
            }
        }

        // Pegawai
        $w->addNewSheetAndMakeItCurrent()->setName('Pegawai');
        $w->addRow(Row::fromValues(array_column(self::KOLOM_PEGAWAI, 0), $judul));
        $w->addRow(Row::fromValues(array_map(fn ($k) => '# '.$k, array_column(self::KOLOM_PEGAWAI, 1)), $ket));
        if ($isi) {
            $riwayat = RiwayatJabatan::whereNull('selesai')->get()->keyBy('user_id');
            foreach (User::with('jabatan')->orderByRaw('jabatan_id is null')->orderBy('name')->get() as $u) {
                $rj = $riwayat[$u->id] ?? null;
                $w->addRow(Row::fromValues([
                    $u->name, (string) $u->nip, $u->email, (string) $u->no_wa, $u->status_kepegawaian,
                    $u->jabatan ? ($u->jabatan->kode ?? 'ID-'.$u->jabatan->id) : '', $rj?->mulai?->toDateString(), $rj?->dasar,
                    $u->role->value, $u->aktif ? 'ya' : 'tidak',
                ], $teks));
            }
        } else {
            $w->addRow(Row::fromValues(['Contoh Nama, S.Sos', '198805202012112848', 'contoh.nama@bengkaliskab.go.id', '081234567890', 'PNS', 'BER_VER', '2026-01-02', '800/BKPSDM/123', 'pegawai', 'ya'], $teks));
        }
        $w->close();
    }
}
