# BRIEF — DPMPTSP Kabupaten Bengkalis

Aplikasi arahan berjenjang, akuntabilitas harian, dan pembinaan berkelanjutan, dibangun dari *Proposal Penerapan BRIEF v2.0* dan prototipe 15 layar.
Teknologi: Laravel 13, Livewire 4 (single-file component), Flux, Tailwind 4, Leaflet (peta OSM). Satu aplikasi responsif untuk HP (header + bottom-nav) dan desktop (sidebar).

## Menjalankan

```bash
composer install && npm install && npm run build
php artisan migrate:fresh --seed      # data contoh: 105 pegawai + riwayat 30 hari kerja
php artisan storage:link
herd secure briefv2                   # geolokasi browser hanya jalan di HTTPS
```

Scheduler (di server): `* * * * * cd /path/brief && php artisan schedule:run`
Antrean (notifikasi WhatsApp): `php artisan queue:work` (QUEUE_CONNECTION=database). Cetak lembar disposisi memakai Ghostscript (`gs`, atur `GHOSTSCRIPT_PATH` bila perlu) untuk PDF surat versi ≥1.5.
Proses dapat juga dijalankan manual: menu **Proses Terjadwal** (Super Admin) atau `php artisan brief:proses {terbit|evaluasi|tutup|...}`.

## Mengganti data contoh dengan data DPMPTSP

1. Siapkan database bersih tanpa data contoh (hanya jam/target, lokasi, dan satu Super Admin):
   ```bash
   BRIEF_SUPERADMIN_EMAIL=admin@bengkaliskab.go.id php artisan migrate:fresh --seeder=ProduksiSeeder
   ```
   Bila `BRIEF_SUPERADMIN_PASSWORD` tidak diisi, kata sandi dibuat acak dan ditampilkan sekali.
   *(Lewati langkah ini bila ingin memperbarui data yang ada tanpa menghapusnya.)*
2. Masuk sebagai Super Admin → **Master Data → Impor Data** → unduh **Templat kosong** (atau **Data saat ini** untuk diedit).
3. Isi sheet **Struktur** (unit & jabatan, kunci = `kode_jabatan`; wajib `KADIS` dan `SEKRETARIS`) lalu sheet **Pegawai** (kunci = NIP, lalu email; format sel NIP = Teks).
4. Unggah → periksa pratinjau per baris (galat merah wajib diperbaiki) → isi kata sandi awal akun baru → **Terapkan**.
5. Atur titik **Lokasi & Radius** dan **Checklist Pendukung**; setiap pejabat lalu mengisi **Formulir Setup F1–F6**.

Impor bersifat tambah/perbarui dan dapat diulang. Mengganti pegawai pada jabatan pejabat dicatat sebagai mutasi (riwayat jabatan + No. SK); opsi "nonaktifkan pegawai yang tidak ada di berkas" tersedia untuk sinkron penuh.

## Akun demo (kata sandi `password`, tombol pintas muncul di halaman login saat `APP_ENV=local`)

| Akun | Peran |
|---|---|
| kadis@brief.test | Kepala Dinas |
| sekretaris@brief.test · kabid.pelayanan@ · kabid.pm@ · kabid.pengendalian@ · kabid.data@ | Eselon III |
| madya.pm@ · madya.perizinan@ | JF Ahli Madya |
| kasubbag.umum@ · kasubbag.pk@ · ketua.berusaha@ · ketua.lkpm@ · … | Eselon IV / Ketua Tim |
| staf@brief.test | Staf (Analis Perizinan) |
| operator.surat@brief.test | Staf Arsiparis ber-peran **Operator Surat** (input surat E-Arsip) |
| staf.umum@brief.test | Staf Pelaksana Umum yang diberi **akses E-Arsip** (penerima disposisi) |
| satpam@brief.test · cs@brief.test | Tim pendukung |
| admin@brief.test | Admin Sekretariat (master data) |
| superadmin@brief.test | Super Admin (master data + peran + audit + proses) |

## Aturan kepemilikan data

* **Pejabat (Kadis, Eselon III, JF Madya, Eselon IV, Ketua Tim): data melekat pada `jabatan_id`** — setup F1–F6, arahan, instruksi prioritas, verifikasi, teguran/pesan, notifikasi, dan tugas yang ditujukan ke jabatan. Pejabat pengganti (mutasi) atau Plh langsung melihat seluruh riwayat jabatan.
* **Staf & pendukung: data melekat pada `user_id`** — SIAP, tugas, laporan, checklist, rekap harian.
* Setiap aksi tetap mencatat `*_user_id` (siapa pemegang jabatan saat itu) untuk jejak audit.
* **E-Arsip**: disposisi ke pejabat melekat pada jabatan (`ke_jabatan_id`, `ke_user_id` null); ke staf melekat pada user (`ke_user_id`). Surat yang menunggu paraf melekat pada jabatan atasan operator (`verifikator_jabatan_id`).
* Mutasi lewat **Master Pegawai**: riwayat jabatan ditutup/dibuka otomatis; jabatan pejabat hanya satu pemegang.
* **Plh** diatur di **Master Jabatan** (pegawai + periode). Plh memilih jabatan yang dijalankan di menu samping.

## Peta modul → layar

| Proposal | Layar | Peran |
|---|---|---|
| Setup & Struktur (F1–F6, persetujuan berjenjang, progres) | Formulir Setup, Progres & Persetujuan, Tinjau | Pejabat III/IV, Kadis, Sekretaris, Admin |
| Arahan Kadis (maks. 3 instruksi prioritas) | Arahan Kadis | Kadis |
| Arahan Berjenjang (tanggap ≤30 mnt, arahan ≤08.00, bagi tugas ≤08.30, ratakan beban) | Arahan Bidang, Bagi Tugas | Eselon III/JF Madya, Eselon IV/Ketua Tim |
| SIAP + geotag, Tupoksi Saya, inisiatif, lapor berbukti, dinas luar | Hari Ini, Tupoksi Saya, Lapor Tugas | Semua pegawai |
| Verifikasi 14.30–15.00 + persetujuan inisiatif | Verifikasi Laporan | Eselon IV/Ketua Tim |
| Dashboard tim: kewajiban jabatan hari ini, kondisi tiap anggota, tugas lewat tenggat, sebaran beban, rekap mingguan/bulanan + ekspor CSV | Dashboard Tim | Eselon IV/Ketua Tim (lingkup jabatannya) |
| Checklist pendukung + pesan Kadis | Checklist | Satpam, CS, pengemudi |
| Dashboard 8 indikator (harian/mingguan/bulanan), nilai BRIEF, funnel, ekspor CSV untuk SKP | Dashboard | Kadis, Eselon III (lingkup bidangnya) |
| Kepatuhan berjenjang, teguran/arahan + tembusan | Kepatuhan Berjenjang | Kadis |
| Pantau semua pegawai, profil, dialog kinerja | Semua Pegawai, Profil | Kadis (semua), pejabat (lingkup bawahannya) |
| Peta kehadiran (radius kantor & MPP) | Peta Kehadiran | Kadis |
| Kelompok pembinaan 15.00 | Kelompok Pembinaan | Kadis |
| Master data | Pegawai, Impor Data (Excel), Jabatan, Unit, Lokasi & Radius, Jam & Target, Checklist, Audit, Proses | Admin / Super Admin |
| Dashboard staf: statistik tugas (semua, tuntas, sebagian, ada kendala — dari hasil laporan terakhir) + riwayat tugas per minggu (minggu ini / bulan ini / 3 bulan) | Dashboard Saya | Staf |
| E-Arsip (diadopsi dari newbrief): input surat → paraf atasan operator → disposisi Kadis (harapan + catatan) → balas / teruskan ke bawahan / selesai; cetak lembar disposisi + file surat dalam satu PDF | Surat Masuk, Input Surat | Operator Surat (staf ber-peran `operator_surat`), pejabat, staf ber-akses E-Arsip |
| Notifikasi WhatsApp (mimamch/wa-gateway v5: API key, pairing QR, log & ulangi) untuk paraf, ke Kadis, dan setiap disposisi | WhatsApp Gateway | Super Admin |

### E-Arsip: peran & akses

* **Operator Surat** = staf dengan peran sistem `operator_surat` (Master Pegawai → Peran sistem; Admin Sekretariat boleh menetapkan Pegawai/Operator Surat). Harus staf aktif dengan jabatan yang punya atasan langsung — atasan itulah pemaraf surat (mis. Kasubbag Umum). Kolom `peran` di Impor Data juga menerima `operator_surat`; bila kolom dikosongkan peran lama dipertahankan.
* **Pejabat** (Kadis s.d. Eselon IV/Ketua Tim) selalu dapat membuka E-Arsip.
* **Staf** hanya dapat melihat menu & mengakses E-Arsip bila diberi **Akses E-Arsip** (Master Pegawai) atau ber-peran Operator Surat. Staf tanpa akses tidak muncul sebagai calon penerima disposisi.
* Kop lembar disposisi diatur lewat `.env`: `BRIEF_PEMERINTAH`, `BRIEF_INSTANSI`, `BRIEF_KABUPATEN`, `BRIEF_LOGO`.

## Perlu diputuskan / dilengkapi sebelum produksi

* Koordinat Kantor DPMPTSP & MPP masih **contoh** — atur titik resmi di *Lokasi & Radius*.
* Struktur, nama, NIP, tupoksi pada seeder adalah data contoh; ganti lewat **Impor Data** (lihat di atas).
* WhatsApp gateway (mimamch/wa-gateway v5) baru dipakai untuk notifikasi **E-Arsip**; atur URL, session, dan API key di **Master Data → WhatsApp Gateway** lalu scan QR. Teguran/undangan masih tersimpan di BRIEF dengan kanal `brief+wa` sebagai penanda integrasi.
* Login OTP WA / SSO Pemkab, deteksi lokasi palsu, dan mode offline (proposal 13.4) belum dibangun.
* "Tugas lintas unit" (nilai Bersama) dan "izin dalam SLA" (nilai Responsif) belum punya sumber data; sementara diganti proksi (tugas tuntas, tanggap prioritas) — tertulis di tooltip nilai BRIEF.
