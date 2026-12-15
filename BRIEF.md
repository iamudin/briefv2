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
| Arahan Berjenjang (tanggap instruksi prioritas ≤30 mnt, bagi tugas Eselon III ≤08.00 & Eselon IV ≤08.30, tugas khusus berlampiran, ratakan beban) | Bagi Tugas | Eselon III/JF Madya, Eselon IV/Ketua Tim (fitur sama; menu Arahan Bidang dihapus) |
| SIAP + geotag, Tupoksi Saya, inisiatif, lapor berbukti, dinas luar | Hari Ini, Tupoksi Saya, Lapor Tugas | Semua pegawai |
| Verifikasi 14.30–15.00; teruskan laporan berjenjang; pantau tugas yang diberikan | Verifikasi Laporan | Kepala Dinas, Eselon III/JF Madya, Eselon IV/Ketua Tim |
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

* **SIAP Eselon IV / Ketua Tim, staf, dan tim pendukung** baru muncul setelah atasan menginstruksikan atau meneruskan tugas pertama hari itu (tugas yang diberikan seseorang; tugas rutin terbit otomatis, inisiatif, dan tugas terbawa tidak dihitung). Batas SIAP = jam *Batas SIAP staf* atau, bila tugas datang belakangan, *Batas SIAP setelah tugas pertama* (bawaan 30 menit, di Jam & Target). Selama belum ada tugas, pegawai tidak dianggap "belum SIAP" (`rekap_harians.siap_wajib = false`) dan tidak dihitung di indikator SIAP. Eselon III tetap SIAP seperti biasa.
* **Tugas inisiatif** (Tupoksi Saya) langsung masuk ke tugas hari ini **tanpa persetujuan atasan** dan **hanya berlaku pada hari dibuat**: tidak dapat dilaporkan di hari lain dan tidak terbawa ke hari berikutnya. Laporannya tetap diverifikasi atasan langsung. Yang tidak dilaporkan ditutup otomatis pada proses *Tutup hari* (23.00, status `batal`) sehingga tidak mengurangi nilai. Kolom `status_inisiatif` hanya dipakai riwayat lama (`disetujui`/`ditolak`).
* **Bagi Tugas** dipakai Eselon III dan Eselon IV. Penerima = jabatan pejabat bawahan langsung (Eselon IV / Ketua Tim, kunci `j{id}`) + staf langsung (`u{id}`). Instruksi prioritas Kadis ditanggapi di halaman ini. Tugas khusus boleh berlampiran (PDF/gambar/Office ≤ 10 MB, disimpan privat; dibuka penerima, pemberi, dan atasan dalam lingkupnya).
* **Verifikator laporan** (`laporans.tujuan_jabatan_id`, melekat pada jabatan) = pemberi tugas bila tugas diinstruksikan / diteruskan seseorang, selain itu atasan langsung pelapor. Jadi laporan Eselon IV diverifikasi Eselon III dan laporan Eselon III (termasuk instruksi prioritas) diverifikasi Kepala Dinas di **Verifikasi Laporan**.
* **Instruksi prioritas Kadis = tugas dari atasan** (`tugas.sumber = prioritas`, `instruksi_id`) milik jabatan tujuan. Pejabat tujuan menanggapi (≤ 30 menit; melapor/meneruskan juga dihitung menanggapi), lalu **melaporkan sendiri** lewat Lapor Tugas atau **meneruskan ke bawahan** (Bagi Tugas → Tugas masuk). Instruksi berstatus tuntas saat Kadis menerima laporan atas tugas akarnya. Kadis memantau jejaknya (diteruskan ke siapa / dilaporkan sendiri, status tiap jenjang) di Arahan Kadis dan Verifikasi Laporan → *Pantau tugas yang Anda berikan*.
* **Teruskan laporan berjenjang**: mulai Eselon IV, laporan bawahan yang sudah *diterima* dapat diteruskan ke atasan (filter *Teruskan ke atasan*, dengan catatan pengantar) → diverifikasi atasan → bila diterima dapat diteruskan lagi s.d. Kepala Dinas. Bila tugas bawahan adalah turunan tugas jabatan penerus, laporan itu menjadi laporan penerus atas tugasnya sendiri; selain itu diteruskan sebagai laporan informatif (tidak mengubah status tugas staf). Bukti dan pelapor asli tetap terlihat.
* **Revisi laporan oleh pelapor**: setelah dikirim, laporan & buktinya tetap tampil di Lapor Tugas (juga daftar *Menunggu verifikasi* di halaman Lapor). Selama belum diverifikasi, pelapor dapat **merevisi** laporan yang sama: hasil, status hasil, menghapus bukti lama, dan menambah bukti baru (total maks. 5). Lokasi & jam lapor awal tetap; verifikator melihat tanda *direvisi* (`laporans.direvisi_at`, `jumlah_revisi`). Setelah diverifikasi laporan terkunci; laporan ganda dicegah.
* **Meneruskan terhitung mengerjakan**: tugas yang diteruskan ke bawahan (`status = dialihkan`) dan laporan yang diteruskan ke atasan dihitung sebagai tugas dikerjakan / laporan penerus di rekap, dengan ketepatan waktu dinilai dari jam meneruskan terhadap tenggat.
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
* Pengingat terjadwal ikut terkirim ke WhatsApp: **07.45** atasan Eselon III / JF Madya dan **08.15** Eselon IV / Ketua Tim yang masih punya bawahan bertugas yang belum menerima tugas darinya; **08.30** pegawai yang sudah menerima tugas dari atasan tetapi belum SIAP (yang bebas tugas dilewati); **14.15** pengingat laporan; instruksi prioritas lewat batas tanggap ke Kadis. Wajib menjalankan scheduler (`schedule:run`) dan `queue:work`.
* Analisa AI: isi API key Anthropic di **Master Data → Analisa AI** (Super Admin; buat di platform.claude.com → API Keys) atau `ANTHROPIC_API_KEY` di `.env`, tekan **Uji koneksi**, lalu centang *Aktifkan*. Biaya ditagih ke akun Anthropic dinas (perkiraan per bulan tampil di halaman itu). Server harus dapat mengakses `https://api.anthropic.com`. Setelah `composer install`, jalankan `php artisan migrate --force` (tabel `analisa_briefs`).
* Login OTP WA / SSO Pemkab, deteksi lokasi palsu, dan mode offline (proposal 13.4) belum dibangun.
* "Tugas lintas unit" (nilai Bersama) dan "izin dalam SLA" (nilai Responsif) belum punya sumber data; sementara diganti proksi (tugas tuntas, tanggap prioritas) — tertulis di tooltip nilai BRIEF.
