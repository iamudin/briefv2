<?php

namespace App\Services;

use App\Models\SuratMasuk;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use Throwable;

/**
 * Lembar disposisi PDF yang digabung dengan file surat (dompdf + FPDI):
 *  - PDF surat diimpor halaman per halaman.
 *  - PDF versi baru (≥1.5, kompresi xref) yang tidak didukung parser gratis FPDI
 *    dikonversi dulu ke PDF 1.4 dengan Ghostscript, lalu diimpor ulang.
 *  - Surat berupa gambar (JPG/PNG) ditempatkan pada halaman A4.
 */
class LembarDisposisiService
{
    /** @var array<int, string> */
    private array $sementara = [];

    /** @return array{isi: string, tergabung: bool, peringatan: ?string} */
    public function buat(SuratMasuk $surat): array
    {
        try {
            $lembar = $this->fileSementara($this->renderLembar($surat), 'pdf');
            $pdf = new Fpdi;
            $this->tambahPdf($pdf, $lembar);

            $sumber = Storage::disk('local')->path($surat->file_path);
            $peringatan = null;

            if (! is_file($sumber)) {
                $peringatan = 'File surat tidak ditemukan di penyimpanan.';
            } elseif ($surat->isPdf()) {
                $peringatan = $this->tambahPdfSurat($pdf, $sumber);
            } else {
                try {
                    $this->tambahGambar($pdf, $sumber);
                } catch (Throwable) {
                    $peringatan = 'File surat (gambar) tidak dapat digabung otomatis. Silakan unduh file surat secara terpisah.';
                }
            }

            if ($peringatan) {
                $this->tambahPemberitahuan($pdf, $peringatan);
            }

            return ['isi' => $pdf->Output('S'), 'tergabung' => $peringatan === null, 'peringatan' => $peringatan];
        } finally {
            foreach ($this->sementara as $f) {
                @unlink($f);
            }
            $this->sementara = [];
        }
    }

    public function renderLembar(SuratMasuk $surat): string
    {
        $surat->loadMissing('disposisi.keJabatan.pegawai', 'disposisi.keUser', 'disposisi.dariJabatan', 'disposisiUser', 'parafUser', 'verifikatorJabatan', 'kadisJabatan');
        $logo = config('brief.instansi.logo');
        $kadis = $surat->disposisiUser;

        return Pdf::loadView('arsip.lembar-disposisi', [
            'surat' => $surat,
            'instansi' => config('brief.instansi.nama'),
            'pemerintah' => config('brief.instansi.pemerintah'),
            'kabupaten' => config('brief.instansi.kabupaten'),
            'logoPath' => $logo && is_file(public_path($logo)) ? public_path($logo) : null,
            'kadis' => $kadis,
            'plh' => $kadis && $surat->kadis_jabatan_id && $kadis->jabatan_id !== $surat->kadis_jabatan_id,
            'tingkatPertama' => $surat->disposisi->whereNull('parent_id')->values(),
            'lanjutan' => $surat->disposisi->whereNotNull('parent_id')->values(),
        ])->setPaper('a4')->output();
    }

    private function tambahPdfSurat(Fpdi $pdf, string $sumber): ?string
    {
        try {
            $this->tambahPdf($pdf, $sumber);

            return null;
        } catch (Throwable) {
            // Parser gratis FPDI hanya mendukung PDF ≤ 1.4 → konversi dengan Ghostscript.
        }

        $konversi = $this->turunkanVersi($sumber);
        if (! $konversi) {
            return 'File surat (PDF) tidak dapat digabung otomatis karena formatnya tidak didukung. Silakan unduh file surat secara terpisah.';
        }

        try {
            $this->tambahPdf($pdf, $konversi);

            return null;
        } catch (Throwable) {
            return 'File surat (PDF) tidak dapat digabung otomatis. Silakan unduh file surat secara terpisah.';
        }
    }

    private function tambahPdf(Fpdi $pdf, string $file): void
    {
        $halaman = $pdf->setSourceFile($file);
        for ($i = 1; $i <= $halaman; $i++) {
            $tpl = $pdf->importPage($i);
            $ukuran = $pdf->getTemplateSize($tpl);
            $pdf->AddPage($ukuran['orientation'], [$ukuran['width'], $ukuran['height']]);
            $pdf->useTemplate($tpl);
        }
    }

    private function tambahGambar(Fpdi $pdf, string $file): void
    {
        $file = $this->gambarUntukFpdf($file);
        [$w0, $h0] = getimagesize($file) ?: [210, 297];
        $lanskap = $w0 > $h0;
        $pdf->AddPage($lanskap ? 'L' : 'P', 'A4');

        $pageW = $lanskap ? 297 : 210;
        $pageH = $lanskap ? 210 : 297;
        $margin = 8;
        $skala = min(($pageW - 2 * $margin) / $w0, ($pageH - 2 * $margin) / $h0);
        $w = $w0 * $skala;
        $h = $h0 * $skala;

        $pdf->Image($file, ($pageW - $w) / 2, ($pageH - $h) / 2, $w, $h);
    }

    /** FPDF hanya mengenal JPG/PNG/GIF: gambar WebP (hasil kompresi di browser) dikonversi ke JPG sementara. */
    private function gambarUntukFpdf(string $file): string
    {
        if ((getimagesize($file)[2] ?? null) !== IMAGETYPE_WEBP) {
            return $file;
        }
        $gd = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false;
        if (! $gd) {
            throw new \RuntimeException('Server tidak dapat membaca gambar WebP (GD tanpa dukungan WebP).');
        }
        $jpg = $this->fileSementara('', 'jpg');
        imagejpeg($gd, $jpg, 90);
        imagedestroy($gd);

        return $jpg;
    }

    private function tambahPemberitahuan(Fpdi $pdf, string $pesan): void
    {
        $pdf->AddPage('P', 'A4');
        $pdf->SetFont('Helvetica', 'B', 13);
        $pdf->SetXY(20, 40);
        $pdf->MultiCell(170, 7, 'Lampiran file surat');
        $pdf->SetFont('Helvetica', '', 11);
        $pdf->SetX(20);
        $pdf->MultiCell(170, 6, iconv('UTF-8', 'windows-1252//TRANSLIT', $pesan) ?: $pesan);
    }

    private function turunkanVersi(string $sumber): ?string
    {
        $target = $this->pathSementara('pdf');

        try {
            $hasil = Process::timeout(60)->run([
                config('services.ghostscript.path', 'gs'), '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.4',
                '-dNOPAUSE', '-dQUIET', '-dBATCH', '-dSAFER', '-sOutputFile='.$target, $sumber,
            ]);
        } catch (Throwable) {
            return null;
        }

        return $hasil->successful() && is_file($target) && filesize($target) > 0 ? $target : null;
    }

    private function fileSementara(string $isi, string $ext): string
    {
        $path = $this->pathSementara($ext);
        file_put_contents($path, $isi);

        return $path;
    }

    private function pathSementara(string $ext): string
    {
        $dir = storage_path('app/temp');
        is_dir($dir) || mkdir($dir, 0755, true);

        return $this->sementara[] = $dir.'/disposisi-'.bin2hex(random_bytes(6)).'.'.$ext;
    }
}
