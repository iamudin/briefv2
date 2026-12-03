<?php

namespace App\Http\Controllers;

use App\Models\SuratMasuk;
use App\Services\EArsipService;
use App\Services\LembarDisposisiService;
use App\Support\Akses;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Berkas surat (pratinjau/unduh) dan cetak lembar disposisi E-Arsip. */
class EArsipController extends Controller
{
    public function berkas(Request $request, SuratMasuk $surat): StreamedResponse
    {
        abort_unless(EArsipService::bolehLihat($request->user(), Akses::jabatan(), $surat), 403);
        abort_unless(Storage::disk('local')->exists($surat->file_path), 404);

        // Tampil langsung (inline) agar bisa dipratinjau; ?unduh=1 untuk mengunduh.
        return $request->boolean('unduh')
            ? Storage::disk('local')->download($surat->file_path, $surat->file_nama)
            : Storage::disk('local')->response($surat->file_path, $surat->file_nama, [
                'Content-Disposition' => HeaderUtils::makeDisposition('inline', $surat->file_nama, Str::ascii($surat->file_nama) ?: 'surat'),
            ]);
    }

    public function cetak(Request $request, SuratMasuk $surat, LembarDisposisiService $pdf): Response
    {
        abort_unless(EArsipService::bolehLihat($request->user(), Akses::jabatan(), $surat), 403);
        abort_unless($surat->disposisi_at !== null, 404, 'Surat belum didisposisi.');

        $hasil = $pdf->buat($surat);
        $nama = 'disposisi-'.str($surat->no_agenda.'-'.$surat->nomor_surat)->slug().'.pdf';

        return response($hasil['isi'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('unduh') ? 'attachment' : 'inline').'; filename="'.$nama.'"',
            'X-Disposisi-Tergabung' => $hasil['tergabung'] ? '1' : '0',
        ]);
    }
}
