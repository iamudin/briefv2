<?php

namespace App\Support;

/** Navigasi berdasarkan hak akses jabatan & peran. */
class Menu
{
    /** @return array<int, array{judul:string, items:array}> */
    public static function grup(): array
    {
        $g = [
            ['Kerja Hari Ini', [
                ['Hari Ini', 'hari-ini', 'sun', 'pegawai'],
                ['Dashboard Saya', 'staf.dashboard', 'chart-bar', 'staf'],
                ['Checklist', 'checklist', 'clipboard-document-check', 'pendukung'],
                ['Tupoksi Saya', 'tupoksi', 'document-text', 'pegawai'],
                ['Lapor Tugas', 'lapor', 'arrow-up-tray', 'pegawai'],
            ]],
            ['Arahan Berjenjang', [
                ['Arahan Kadis', 'arahan.kadis', 'megaphone', 'arahan-kadis'],
                ['Arahan Bidang', 'arahan.bidang', 'megaphone', 'arahan-bidang'],
                ['Bagi Tugas', 'tim.bagi', 'user-group', 'bagi-tugas'],
                ['Verifikasi Laporan', 'tim.verifikasi', 'check-badge', 'verifikasi'],
            ]],
            ['E-Arsip', [
                ['Surat Masuk', 'arsip.index', 'archive-box', 'earsip'],
                ['Input Surat', 'arsip.create', 'document-plus', 'earsip-input'],
            ]],
            ['Pantau & Bina', [
                ['Dashboard', 'dashboard', 'chart-pie', 'dashboard'],
                ['Dashboard Tim', 'tim.dashboard', 'chart-pie', 'dashboard-tim'],
                ['Kepatuhan Berjenjang', 'kepatuhan', 'clock', 'kepatuhan'],
                ['Semua Pegawai', 'pegawai', 'users', 'pantau'],
                ['Peta Kehadiran', 'peta', 'map-pin', 'peta'],
                ['Kelompok Pembinaan', 'pembinaan', 'academic-cap', 'pembinaan'],
            ]],
            ['Setup Jabatan', [
                ['Formulir Setup', 'setup', 'pencil-square', 'setup'],
                ['Progres & Persetujuan', 'setup.progres', 'clipboard-document-list', 'progres-setup|persetujuan'],
            ]],
            ['Master Data', [
                ['Pegawai', 'admin.pegawai', 'identification', 'master'],
                ['Impor Data', 'admin.impor', 'arrow-up-tray', 'master'],
                ['Jabatan', 'admin.jabatan', 'briefcase', 'master'],
                ['Unit Kerja', 'admin.unit', 'building-office-2', 'master'],
                ['Lokasi & Radius', 'admin.lokasi', 'map', 'master'],
                ['Jam & Target', 'admin.pengaturan', 'adjustments-horizontal', 'master'],
                ['Checklist Pendukung', 'admin.checklist', 'list-bullet', 'master'],
                ['Proses Terjadwal', 'admin.proses', 'cog-6-tooth', 'super'],
                ['WhatsApp Gateway', 'admin.whatsapp', 'chat-bubble-left-right', 'super'],
                ['Log Audit', 'admin.audit', 'shield-check', 'super'],
            ]],
            ['Lainnya', [
                ['Pesan & Notifikasi', 'pesan', 'inbox', '*'],
                ['Jadwal Berjenjang', 'jadwal', 'calendar-days', '*'],
            ]],
        ];

        $out = [];
        foreach ($g as [$judul, $items]) {
            $f = array_values(array_filter($items, fn ($i) => static::boleh($i[3])));
            if ($f) {
                $out[] = ['judul' => $judul, 'items' => array_map(fn ($i) => ['label' => $i[0], 'route' => $i[1], 'icon' => $i[2]], $f)];
            }
        }

        return $out;
    }

    public static function boleh(string $k): bool
    {
        if ($k === '*') {
            return true;
        }
        foreach (explode('|', $k) as $x) {
            if (Akses::boleh($x)) {
                return true;
            }
        }

        return false;
    }

    /** Maks. 4 item untuk bottom-nav HP. */
    public static function mobile(): array
    {
        $lv = Akses::level();
        $pilih = match (true) {
            Akses::isKadis() => ['arahan.kadis', 'dashboard', 'pegawai', 'pembinaan'],
            $lv === 2 => ['arahan.bidang', 'hari-ini', 'dashboard', 'pesan'],
            $lv === 3 => ['tim.dashboard', 'tim.bagi', 'tim.verifikasi', 'hari-ini'],
            Akses::boleh('pendukung') => Akses::boleh('earsip') ? ['checklist', 'arsip.index', 'pesan', 'jadwal'] : ['checklist', 'pesan', 'jadwal'],
            Akses::boleh('earsip-input') => ['hari-ini', 'arsip.index', 'lapor', 'pesan'],
            Akses::boleh('staf') => ['hari-ini', 'staf.dashboard', 'lapor', 'pesan'],
            Akses::jabatan() !== null => ['hari-ini', 'tupoksi', 'lapor', 'pesan'],
            default => ['admin.pegawai', 'admin.jabatan', 'admin.pengaturan', 'pesan'],
        };
        $label = [
            'arahan.kadis' => ['Arahan', 'megaphone'], 'dashboard' => ['Dashboard', 'chart-pie'], 'tim.dashboard' => ['Dashboard', 'chart-pie'], 'pegawai' => ['Pegawai', 'users'],
            'pembinaan' => ['Bina', 'academic-cap'], 'arahan.bidang' => ['Arahan', 'megaphone'], 'hari-ini' => ['Hari Ini', 'home'],
            'pesan' => ['Pesan', 'inbox'], 'tim.bagi' => ['Bagi Tugas', 'user-group'], 'tim.verifikasi' => ['Verifikasi', 'check-badge'],
            'checklist' => ['Checklist', 'clipboard-document-check'], 'jadwal' => ['Jadwal', 'calendar-days'], 'tupoksi' => ['Tupoksi', 'document-text'],
            'lapor' => ['Lapor', 'arrow-up-tray'], 'admin.pegawai' => ['Pegawai', 'identification'], 'admin.jabatan' => ['Jabatan', 'briefcase'],
            'admin.pengaturan' => ['Pengaturan', 'adjustments-horizontal'], 'arsip.index' => ['E-Arsip', 'archive-box'], 'staf.dashboard' => ['Dashboard', 'chart-bar'],
        ];

        return array_map(fn ($r) => ['route' => $r, 'label' => $label[$r][0], 'icon' => $label[$r][1]], $pilih);
    }
}
