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
5. Atur titik **Lokasi & Radius** dan tupoksi tiap jabatan di **Master Data → Tupoksi** (filter *Belum ada tupoksi* menunjukkan yang belum diisi).

Impor bersifat tambah/perbarui dan dapat diulang. Mengganti pegawai pada jabatan pejabat dicatat sebagai mutasi (riwayat jabatan + No. SK); opsi "nonaktifkan pegawai yang tidak ada di berkas" tersedia untuk sinkron penuh.

## Masuk

* **Email + kata sandi** (Fortify). **Passkey dihapus seluruhnya**: fitur `Features::passkeys` dimatikan (rute passkey tidak ada lagi), tombol di form login dan konfirmasi kata sandi serta pengelolaan passkey di Profil & keamanan dihapus, begitu pula paket npm `@laravel/passkeys`. Tabel `passkeys` dibiarkan (data lama tidak dipakai).
* **Kode OTP WhatsApp** (`/masuk/whatsapp`, tombol *Masuk dengan kode WhatsApp* muncul bila WhatsApp Gateway aktif): pegawai mengetik nomor WhatsApp atau NIP, kode 6 angka dikirim ke nomor yang terdaftar di Master Data → Pegawai, lalu dimasukkan untuk masuk.
  * Kode berlaku 5 menit, sekali pakai, hangus setelah 5 kali salah; kirim ulang membatalkan kode sebelumnya.
  * Permintaan dibatasi: jeda 60 detik dan 3 kali per 10 menit per akun, 10 kali per 10 menit per alamat IP.
  * Kode disimpan di sesi sebagai hash; log WhatsApp (jenis `login_otp`) menyamarkan kodenya. Masuk tercatat di Log Audit (`login_whatsapp`).
  * Hanya akun aktif dengan nomor WA valid. Akun yang mengaktifkan autentikasi dua faktor tetap melewati tantangan 2FA.
  * Pengiriman langsung ke gateway (tanpa antrean), sehingga gagal kirim langsung diberitahukan; tidak terpengaruh pengaturan kategori notifikasi WA.
* **Pengaman anti-blokir WhatsApp** (gateway tidak resmi diperlakukan WhatsApp seperti HP biasa; kirim massal serentak = diblokir):
  * **Kirim bertahap**: setiap pesan diberi `jadwal_at` dengan jeda acak (bawaan 8–20 detik) dari pesan sebelumnya. 90 pengingat SIAP tersebar ± 20 menit, bukan sekaligus. Job juga menjaga jarak minimal antarpesan dan **batas pesan per jam** dari nomor pengirim (bawaan 120), termasuk bila worker sempat mati lalu banyak job jatuh tempo bersamaan.
  * **Pesan personal & bervariasi**: semua notifikasi selain OTP/lupa sandi menyapa **nama, jabatan (Plh. bila sebagai Plh), hari & tanggal** dengan pola kalimat, kop, label tautan, dan penutup yang berganti-ganti, sehingga tidak ada pesan identik.
  * **Kurangi volume**: notifikasi sama (judul + isi) ke orang yang sama dalam 10 menit dilewati (`Duplikat`); pesan yang tertunda > 3 jam tidak dikirim lagi (`Kedaluwarsa`).
  * **Rem darurat**: gateway gagal 5× beruntun → semua pesan antre berstatus `ditahan`, Super Admin diberi notifikasi di aplikasi (bukan WA). Super Admin juga bisa **Hentikan / Lanjutkan pengiriman** manual di WhatsApp Gateway; saat dilanjutkan, pesan ditahan ≤ 3 jam dikirim ulang bertahap.
  * Kode masuk & lupa sandi juga personal (nama, jabatan, hari, tanggal & jam permintaan, kalimat bervariasi — `OtpWhatsAppService::teksKode`); kode verifikasi nomor baru tetap baku tanpa identitas karena nomor tujuan belum terbukti milik pegawai.
  * OTP masuk, lupa sandi, dan verifikasi nomor tetap dikirim langsung (tidak antre jeda). Jeda & batas per jam diatur di Master Data → WhatsApp Gateway → Pengaman anti-blokir.
* **Ganti nomor WhatsApp di Profil wajib verifikasi**: nomor baru tidak langsung disimpan. Kode 6 angka dikirim ke **nomor baru** (aturan kode sama: 5 menit, 5 percobaan, jeda 60 detik, 3 kali/10 menit), dan nomor berganti hanya setelah kode benar. Nomor yang sudah terdaftar di akun lain ditolak. Bila gateway WhatsApp nonaktif, nomor tidak bisa diganti dari Profil (Admin tetap bisa mengubahnya di Master Data → Pegawai). Menghapus nomor tidak perlu kode. Log WhatsApp jenis `nomor_otp`; Log Audit `ganti_nomor_wa` (nomor disamarkan).
* **Reset kata sandi massal** (Master Data → Pegawai → *Reset kata sandi*, Super Admin & Admin Sekretariat): kata sandi standar diketik manual (min. 8 karakter, diulang) + konfirmasi kata sandi admin. Cakupan: semua akun aktif, atau hanya yang sesuai filter. Akun sendiri tidak ikut; Admin Sekretariat hanya mereset akun berperan Pegawai / Operator Surat. Semua akun yang direset keluar dari semua perangkat (sesi & "ingat saya" dicabut). Tercatat di Log Audit (`reset_sandi_massal`, jumlah akun); kata sandinya tidak disimpan di log.
* **Lupa kata sandi lewat WhatsApp** (`/lupa-sandi/whatsapp`, tombol *Atur ulang lewat kode WhatsApp* di halaman Lupa kata sandi bila gateway aktif): nomor WhatsApp atau NIP → kode 6 angka ke WhatsApp terdaftar (aturan kode sama dengan masuk, tetapi kode lupa sandi dan kode masuk tidak saling berlaku) → kata sandi baru (aturan kata sandi Fortify, wajib diulang) dalam 10 menit.
  * Setelah disimpan: semua sesi akun itu di perangkat lain dan token "ingat saya" dicabut, lalu diarahkan ke halaman masuk. Tercatat di Log Audit (`reset_sandi_whatsapp`); log WhatsApp jenis `sandi_otp` dengan kode disamarkan.
  * Atur ulang lewat email (tautan Fortify) tetap tersedia.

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

* **Pejabat (Kadis, Eselon III, JF Madya, Eselon IV, Ketua Tim): data melekat pada `jabatan_id`** — tupoksi, arahan, instruksi prioritas, verifikasi, teguran/pesan, notifikasi, dan tugas yang ditujukan ke jabatan. Pejabat pengganti (mutasi) atau Plh langsung melihat seluruh riwayat jabatan.
* **Staf & pendukung: data melekat pada `user_id`** — SIAP, tugas, laporan, rekap harian.
* Setiap aksi tetap mencatat `*_user_id` (siapa pemegang jabatan saat itu) untuk jejak audit.
* **Bebas tugas**: pengajuan melekat pada pegawai (`user_id`); persetujuannya melekat pada jabatan atasan langsung (`atasan_jabatan_id`) sehingga pejabat pengganti / Plh dapat memutus.
* **Tugas ke pejabat bawahan** (Eselon III → Eselon IV / Ketua Tim) melekat pada jabatan (`pic_jabatan_id`, `pic_user_id` null); laporannya diverifikasi jabatan atasan.
* **E-Arsip**: disposisi ke pejabat melekat pada jabatan (`ke_jabatan_id`, `ke_user_id` null); ke staf melekat pada user (`ke_user_id`). Surat yang menunggu paraf melekat pada jabatan atasan operator (`verifikator_jabatan_id`).
* Mutasi lewat **Master Pegawai**: riwayat jabatan ditutup/dibuka otomatis; jabatan pejabat hanya satu pemegang.
* **Plh** diatur di **Master Jabatan** (pegawai + periode). Plh memilih jabatan yang dijalankan di menu samping.

## Peta modul → layar

| Proposal | Layar | Peran |
|---|---|---|
| Tupoksi seluruh pegawai (butir tugas rutin per jabatan + fungsi unit), langsung berlaku tanpa pengajuan | Master Data → Tupoksi | Admin / Super Admin |
| Arahan Kadis (maks. 3 instruksi prioritas) | Arahan Kadis | Kadis |
| Arahan Berjenjang (beri tugas Eselon III 07.20–07.45 & Eselon IV 07.20–08.15, lewat batas diteruskan otomatis, tugas khusus berlampiran, ratakan beban) | Bagi Tugas | Eselon III/JF Madya, Eselon IV/Ketua Tim (fitur sama; menu Arahan Bidang dihapus) |
| SIAP + geotag, Tupoksi Saya, inisiatif, lapor berbukti, dinas luar | Hari Ini, Tupoksi Saya, Lapor Tugas | Semua pegawai |
| Verifikasi setelah batas laporan s.d. 16.30; teruskan laporan berjenjang; pantau tugas yang diberikan | Verifikasi Laporan | Kepala Dinas, Eselon III/JF Madya, Eselon IV/Ketua Tim |
| Bebas tugas: cuti / izin / sakit + keterangan + bukti foto/dokumen → persetujuan atasan langsung | Bebas Tugas | Semua bawahan Kadis (mengajukan), pejabat termasuk Kadis (memutus) |
| Dashboard tim: kewajiban jabatan hari ini, kondisi tiap anggota, tugas lewat tenggat, sebaran beban, rekap mingguan/bulanan + ekspor CSV | Dashboard Tim | Eselon IV/Ketua Tim (lingkup jabatannya) |
| Dashboard 8 indikator (harian/mingguan/bulanan), nilai BRIEF, funnel, ekspor CSV untuk SKP | Dashboard | Kadis, Eselon III (lingkup bidangnya) |
| Kepatuhan berjenjang, teguran/arahan + tembusan | Kepatuhan Berjenjang | Kadis |
| Pantau semua pegawai, profil, dialog kinerja | Semua Pegawai, Profil | Kadis (semua), pejabat (lingkup bawahannya) |
| Peta kehadiran (radius kantor & MPP) | Peta Kehadiran | Kadis |
| Kelompok pembinaan 15.00 | Kelompok Pembinaan | Kadis |
| Master data | Pegawai, Impor Data (Excel), Jabatan, Unit, Lokasi & Radius, Jam & Target, Tupoksi, Audit, Proses | Admin / Super Admin |
| Dashboard staf: statistik tugas (semua, tuntas, sebagian, ada kendala — dari hasil laporan terakhir) + riwayat tugas per minggu (minggu ini / bulan ini / 3 bulan) | Dashboard Saya | Staf |
| E-Arsip (diadopsi dari newbrief): input surat → paraf atasan operator → disposisi Kadis (harapan + catatan) → balas / teruskan ke bawahan / selesai; cetak lembar disposisi + file surat dalam satu PDF | Surat Masuk, Input Surat | Operator Surat (staf ber-peran `operator_surat`), pejabat, staf ber-akses E-Arsip |
| Notifikasi WhatsApp (mimamch/wa-gateway v5: API key, pairing QR, log & ulangi) untuk paraf, ke Kadis, dan setiap disposisi | WhatsApp Gateway | Super Admin |
| Analisa AI Nilai BRIEF (Claude, Anthropic API): API key terenkripsi, model, kedalaman analisa, uji koneksi, pemakaian token & riwayat | Analisa AI | Super Admin |

### Alur harian: SIAP, bagi tugas, bebas tugas

* **Jadwal berjenjang (revisi 2026-12-15, semua jam diatur di Jam & Target):**

  | Jam (bawaan) | Siapa | Ketentuan |
  |---|---|---|
  | ≤ 07.20 | Kepala Dinas | Arahan umum & instruksi prioritas, **manual atau otomatis**: bila belum dikirim sampai 07.20, *arahan umum otomatis* (teks di Jam & Target) terkirim atas nama Kadis (`arahans.otomatis`, tidak terlambat). Kadis tetap dapat memperbaruinya. |
  | 07.20–08.00 | Semua bawahan | **Tombol SIAP muncul otomatis** untuk staf, pendukung, Eselon IV, dan Eselon III **tanpa menunggu tugas dari atasan**. SIAP sesudah 08.00 tetap dicatat (terlambat). Pengingat 07.45. |
  | 07.20–07.45 | Eselon III / JF Madya | Wajib memberi tugas, minimal *arahan untuk tim* di Bagi Tugas. Pengingat 07.30 bila belum mengirim sama sekali. |
  | 07.20–08.15 | Eselon IV / Ketua Tim | Sama; pengingat 08.00. |
  | 15.00 / 15.30 / 16.00 | Staf / Eselon IV / Eselon III | **Batas membuat laporan / mengerjakan tugas** per jenjang; juga tenggat bawaan tugas baru. |
  | tenggat − 15 menit | Pemilik tugas | **Pengingat laporan per tenggat**: tugas hari ini yang belum dilaporkan (atau dikembalikan) dengan tenggat yang sama dirangkum dalam **satu notifikasi per orang**. Mis. tugas A–D tenggat 15.00 → satu pengingat 14.45; tugas khusus tenggat 14.00 → pengingat sendiri 13.45. Dicek tiap menit; tiap tugas diingatkan sekali (`tugas.pengingat_lapor_at`). Staf tanpa tugas yang belum melapor sama sekali diingatkan pada batas laporan staf − 15 menit. |
  | 16.30 | Sistem | Evaluasi harian (batas verifikasi digeser setelah batas laporan Eselon III). |

* **Lewat batas memberi tugas** (07.45 / 08.15) tanpa arahan: arahan atasan **diteruskan otomatis** ke bawahan (pejabat & staf langsung diberi tahu) dan tercatat **tidak tepat waktu** di arahan berjenjang. Pejabat yang **bebas tugas** (tanpa Plh) diteruskan otomatis **saat arahan atasannya masuk** dan hari itu tidak dinilai. Bawahan tetap dapat mengerjakan dan melaporkan tupoksinya walau tanpa tugas dari atasan.
* **Tidak melapor** (kategori tidak patuh `lapor`) dinilai setelah batas jenjangnya: staf tanpa laporan sama sekali; pejabat yang punya tugas hari itu tetapi tidak satu pun dilaporkan atau diteruskan ke bawahan.
* Migrasi `2026_12_15_000002` menambah `tugas.pengingat_lapor_at` (penanda pengingat per tenggat). Migrasi `2026_12_15_000001` menambah `arahans.otomatis` dan mengganti jam batas yang **masih bernilai bawaan lama** (07.15, 08.00, 08.30, 08.45, 14.30, 15.00) ke jam baru; jam yang sudah diubah admin dibiarkan.
* **Tugas inisiatif** (Tupoksi Saya) langsung masuk ke tugas hari ini **tanpa persetujuan atasan** dan **hanya berlaku pada hari dibuat**: tidak dapat dilaporkan di hari lain dan tidak terbawa ke hari berikutnya. Laporannya tetap diverifikasi atasan langsung. Yang tidak dilaporkan ditutup otomatis pada proses *Tutup hari* (23.00, status `batal`) sehingga tidak mengurangi nilai. Kolom `status_inisiatif` hanya dipakai riwayat lama (`disetujui`/`ditolak`).
* **Bagi Tugas** dipakai Eselon III dan Eselon IV. Penerima = jabatan pejabat bawahan langsung (Eselon IV / Ketua Tim, kunci `j{id}`) + staf langsung (`u{id}`). Instruksi prioritas Kadis tampil sebagai informasi (tanpa tombol *SIAP, tindak lanjuti* / *Laporkan sendiri*); tugasnya ada di **Hari Ini**. Pegawai bebas tugas tidak dapat dipilih sebagai penerima (juga ditolak di layanan). Tugas khusus boleh berlampiran (PDF/gambar/Office ≤ 10 MB, disimpan privat; dibuka penerima, pemberi, dan atasan dalam lingkupnya).
* **Verifikator laporan** (`laporans.tujuan_jabatan_id`, melekat pada jabatan) = pemberi tugas bila tugas diinstruksikan / diteruskan seseorang, selain itu atasan langsung pelapor. Jadi laporan Eselon IV diverifikasi Eselon III dan laporan Eselon III (termasuk instruksi prioritas) diverifikasi Kepala Dinas di **Verifikasi Laporan**.
* **Instruksi prioritas Kadis = tugas dari atasan** (`tugas.sumber = prioritas`, `instruksi_id`) milik jabatan tujuan. Tugasnya muncul di **Hari Ini** pejabat tujuan; tanggapan (≤ 30 menit) tercatat otomatis saat ia **melaporkan** tugas itu atau **meneruskannya ke bawahan** (Bagi Tugas → Tugas masuk). Instruksi berstatus tuntas saat Kadis menerima laporan atas tugas akarnya. Kadis memantau jejaknya (diteruskan ke siapa / dilaporkan sendiri, status tiap jenjang) di Arahan Kadis dan Verifikasi Laporan → *Pantau tugas yang Anda berikan*.
* **Teruskan laporan berjenjang**: mulai Eselon IV, laporan bawahan yang sudah *diterima* dapat diteruskan ke atasan (filter *Teruskan ke atasan*, dengan catatan pengantar) → diverifikasi atasan → bila diterima dapat diteruskan lagi s.d. Kepala Dinas. Bila tugas bawahan adalah turunan tugas jabatan penerus, laporan itu menjadi laporan penerus atas tugasnya sendiri; selain itu diteruskan sebagai laporan informatif (tidak mengubah status tugas staf). Bukti dan pelapor asli tetap terlihat.
* **Revisi laporan oleh pelapor**: setelah dikirim, laporan & buktinya tetap tampil di Lapor Tugas (juga daftar *Menunggu verifikasi* di halaman Lapor). Selama belum diverifikasi, pelapor dapat **merevisi** laporan yang sama: hasil, status hasil, menghapus bukti lama, dan menambah bukti baru (total maks. 5). Lokasi & jam lapor awal tetap; verifikator melihat tanda *direvisi* (`laporans.direvisi_at`, `jumlah_revisi`). Setelah diverifikasi laporan terkunci; laporan ganda dicegah.
* **Meneruskan terhitung mengerjakan**: tugas yang diteruskan ke bawahan (`status = dialihkan`) dan laporan yang diteruskan ke atasan dihitung sebagai tugas dikerjakan / laporan penerus di rekap, dengan ketepatan waktu dinilai dari jam meneruskan terhadap tenggat.
* **Kompres foto di browser sebelum diunggah** (`resources/js/kompres-gambar.js`, berlaku untuk semua `<input type="file">`: bukti laporan, bukti bebas tugas, lampiran tugas, file surat E-Arsip): foto JPG/PNG/WebP/BMP diperkecil (sisi terpanjang maks. 1920 px) dan diubah ke WebP kualitas 0,8 sebelum diserahkan ke Livewire; PDF/Office/GIF/SVG tidak diubah. Bila browser tidak bisa membaca/membuat WebP, berkas asli dikirim (validasi server tetap berlaku). Lewati input tertentu dengan atribut `data-tanpa-kompres`. Lembar disposisi E-Arsip mengonversi pindaian WebP ke JPG sementara (FPDF tidak mengenal WebP; butuh GD dengan dukungan WebP di server).
* **Bukti laporan berkas privat** (seperti E-Arsip): disimpan di disk `local` (`storage/app/private/bukti/…`), bukan disk publik. Pratinjau/unduh hanya lewat rute `laporan.bukti` (`/laporan/bukti/{id}`, `?unduh=1` untuk mengunduh) yang memeriksa hak akses (`Laporan::bolehDilihat`): pelapor, verifikator dan jabatan dalam rantai penerusan, pemberi tugas, pejabat dalam lingkupnya, Kepala Dinas, admin. Kecocokan jabatan hanya berlaku untuk pejabat (jabatan staf dipakai bersama). Migrasi `2026_12_18_000002` memindahkan berkas lama dari disk publik; berkas yang belum terpindah tetap terbaca lewat cadangan `LaporanBukti::disk()`.
* **Bebas Tugas** (cuti / izin / sakit, mulai paling lambat 14 hari ke belakang, rentang ≤ 90 hari, bukti wajib, tidak boleh beririsan). Setelah disetujui atasan langsung, pada rentang tersebut pegawai: tidak muncul di daftar penerima Bagi Tugas dan instruksi Kadis (pejabat tanpa Plh), tidak menerima tugas rutin otomatis, tidak dicatat di rekap harian (sehingga tidak dinilai harian, mingguan, bulanan; rekap yang sudah terhitung dihapus saat disetujui), dan hari itu tidak dihitung di indikator arahan tepat waktu.

### Nilai BRIEF & analisa AI (Claude)

* Di **Dashboard → Harian → Nilai BRIEF minggu ini**, tiap huruf B, R, I, E, F dapat diketuk (tautan `/dashboard?nilai=E`). Halaman rinciannya: skor (donat), **Dari mana skor ini** (nilai tiap komponen % dan bobotnya), lalu **Kesimpulan**, **Penyebab utama**, dan **Upaya yang perlu Kepala Dinas lakukan**. Bingkai kuning/merah menandai skor < 80 / < 70; ikon ✦ berarti huruf itu sudah dianalisa minggu ini.
* Tiga bagian terakhir diisi **Claude lewat Anthropic API**: tombol **Analisa dengan AI** menyiapkan data olahan minggu berjalan (skor & komponen, minggu lalu, indikator vs target, per unit, per hari, fakta tambahan per huruf, jam batas), lalu Claude dipanggil **setelah respons terkirim** (`dispatchAfterResponse`, tidak perlu queue worker dan tidak terkena batas waktu request). Halaman memantau status tiap 3 detik; umumnya selesai 20–90 detik. Hasil disimpan di `analisa_briefs` (satu baris per huruf + minggu + lingkup; **Analisa ulang** menimpa). Bila data bertambah sejak analisa, halaman memberi tanda untuk analisa ulang.
* **Data yang dikirim tanpa identitas pribadi**: tidak ada nama pegawai, NIP, nomor WA, isi laporan/bukti, atau koordinat — hanya angka olahan dan nama unit. Data yang dikirim tersimpan di kolom `data` untuk audit; setiap permintaan tercatat di Log Audit (`analisa_ai`).
* Permintaan memakai jawaban terstruktur (JSON: `kesimpulan`, `penyebab[]`, `upaya[]`), adaptive thinking, dan *server-side fallback* bawaan bila model menolak. Model bawaan **Claude Opus 5.5** (`claude-opus-5-5`); Super Admin dapat memilih Sonnet 5.5 / Haiku 5.5 dan kedalaman analisa di **Master Data → Analisa AI**.
* **Jadikan agenda arahan besok** (khusus Kadis, lingkup kantor): menandai upaya hasil analisa untuk hari kerja berikutnya. Pada hari itu halaman **Arahan Kepala Dinas** menampilkan kartu *Agenda dari Nilai BRIEF* dengan tombol **Sisipkan** (dua upaya teratas ditambahkan ke arahan umum, tetap dapat disunting). Ditekan lagi = batal.
* Eselon III yang membuka Dashboard melihat nilai & analisa untuk lingkup bidangnya sendiri (judul: "Upaya yang perlu Anda lakukan").

### Tupoksi dikelola admin

* Tupoksi **semua jenjang** (Eselon III s.d. staf) diatur di **Master Data → Tupoksi** oleh Admin Sekretariat / Super Admin. Formulir Setup F1–F6 beserta persetujuannya sudah dihapus; tautan lama `/setup…` diarahkan ke beranda.
* Butir (`butir_tugas_rutins`) melekat pada jabatan pelaksana (`pic_jabatan_id`) dan berlaku untuk semua pemegangnya. `status`: **aktif** (terbit otomatis pada jam terbit rutin; *kondisional* dipilih sendiri di Tupoksi Saya), **nonaktif** (disimpan, belum berlaku), **arsip** (dihapus admin / versi lama — riwayat tugas tetap menautnya).
* Migrasi `2026_12_10_000001` memindahkan isi formulir lama: butir dari setup yang disetujui menjadi aktif; butir dari formulir yang belum disetujui menjadi nonaktif dan tinggal diaktifkan admin. Tabel `setup_jabatans` dan `rhks` (kaskade RHK) dibiarkan sebagai arsip tanpa tampilan.
* **Tim pendukung** (satpam, cleaning service, pengemudi) bekerja **sama seperti staf**: Hari Ini/SIAP, Dashboard Saya, Tupoksi Saya, Lapor Tugas berbukti, diverifikasi atasan, dan dinilai dengan rumus yang sama. Fitur checklist (admin & pendukung) dan "Pesan untuk tim pendukung" dari Kadis sudah dihapus; migrasi `2026_12_10_000002` memindahkan butir checklist menjadi tupoksi harian. Tabel `checklist_items`, `checklist_centangs`, dan `pesan_pendukungs` dibiarkan sebagai arsip. Jenjang `pendukung` hanya label kepegawaian.

### E-Arsip: peran & akses

* **Operator Surat** = staf dengan peran sistem `operator_surat` (Master Pegawai → Peran sistem; Admin Sekretariat boleh menetapkan Pegawai/Operator Surat). Harus staf aktif dengan jabatan yang punya atasan langsung — atasan itulah pemaraf surat (mis. Kasubbag Umum). Kolom `peran` di Impor Data juga menerima `operator_surat`; bila kolom dikosongkan peran lama dipertahankan.
* **Pejabat** (Kadis s.d. Eselon IV/Ketua Tim) selalu dapat membuka E-Arsip.
* **Staf** hanya dapat melihat menu & mengakses E-Arsip bila diberi **Akses E-Arsip** (Master Pegawai) atau ber-peran Operator Surat. Staf tanpa akses tidak muncul sebagai calon penerima disposisi.
* Kop lembar disposisi diatur lewat `.env`: `BRIEF_PEMERINTAH`, `BRIEF_INSTANSI`, `BRIEF_KABUPATEN`, `BRIEF_LOGO`.

## Perlu diputuskan / dilengkapi sebelum produksi

* Koordinat Kantor DPMPTSP & MPP masih **contoh** — atur titik resmi di *Lokasi & Radius*.
* Struktur, nama, NIP, tupoksi pada seeder adalah data contoh; ganti lewat **Impor Data** (lihat di atas).
* WhatsApp gateway (mimamch/wa-gateway v5): atur URL, session, dan API key di **Master Data → WhatsApp Gateway** lalu scan QR. **Setiap notifikasi & pesan yang diterima pengguna di BRIEF juga dikirim ke WhatsApp-nya** (pejabat: pemegang jabatan + Plh aktif; pesan langsung dengan isi lengkap + tembusan; pengguna tanpa nomor WA dilewati; maks. 20 pesan/jam per orang). Kategori dapat dimatikan di halaman yang sama. E-Arsip tetap memakai format WA khususnya (tidak dikirim ganda).
* Proses terjadwal (jam mengikuti Jam & Target, pengingat = 15 menit sebelum batas; daftar lengkap di **Proses Terjadwal**): 07.20 arahan umum otomatis; 07.30 / 08.00 pengingat belum memberi tugas; 07.45 / 08.15 teruskan arahan otomatis; 07.45 pengingat SIAP; tiap menit pengingat laporan 15 menit sebelum tenggat tugas (dirangkum per orang per tenggat); 14.45 pengingat staf tanpa tugas yang belum melapor; 16.30 evaluasi; instruksi prioritas lewat batas tanggap ke Kadis. Semua pengingat ikut terkirim ke WhatsApp. Wajib menjalankan scheduler (`schedule:run` tiap menit) dan `queue:work`.
* Analisa AI: isi API key Anthropic di **Master Data → Analisa AI** (Super Admin; buat di platform.claude.com → API Keys) atau `ANTHROPIC_API_KEY` di `.env`, tekan **Uji koneksi**, lalu centang *Aktifkan*. Biaya ditagih ke akun Anthropic dinas (perkiraan per bulan tampil di halaman itu). Server harus dapat mengakses `https://api.anthropic.com`. Setelah `composer install`, jalankan `php artisan migrate --force` (tabel `analisa_briefs`).
* SSO Pemkab, deteksi lokasi palsu, dan mode offline (proposal 13.4) belum dibangun.
* "Tugas lintas unit" (nilai Bersama) dan "izin dalam SLA" (nilai Responsif) belum punya sumber data; sementara diganti proksi (tugas tuntas, tanggap prioritas) — tertulis di tooltip nilai BRIEF.
