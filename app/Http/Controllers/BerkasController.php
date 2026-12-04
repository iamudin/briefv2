<?php

namespace App\Http\Controllers;

use App\Models\BebasTugas;
use App\Models\Tugas;
use App\Services\BebasTugasService;
use App\Support\Akses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Berkas privat: lampiran tugas khusus dan bukti bebas tugas (dicek haknya, tidak lewat disk publik). */
class BerkasController extends Controller
{
    public function lampiranTugas(Request $request, Tugas $tugas): StreamedResponse
    {
        abort_unless($tugas->punyaLampiran() && $tugas->bolehDilihat($request->user(), Akses::jabatan()), 403);

        return $this->kirim($request, $tugas->lampiran_path, $tugas->lampiran_nama ?: 'lampiran');
    }

    public function buktiBebasTugas(Request $request, BebasTugas $bebasTugas): StreamedResponse
    {
        abort_unless(BebasTugasService::bolehLihat($bebasTugas, $request->user(), Akses::jabatan()), 403);

        return $this->kirim($request, $bebasTugas->bukti_path, $bebasTugas->bukti_nama ?: 'bukti');
    }

    /** Tampil langsung (inline) agar bisa dipratinjau; ?unduh=1 untuk mengunduh. */
    protected function kirim(Request $request, string $path, string $nama): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return $request->boolean('unduh')
            ? $disk->download($path, $nama)
            : $disk->response($path, $nama, [
                'Content-Disposition' => HeaderUtils::makeDisposition('inline', $nama, Str::ascii($nama) ?: 'berkas'),
            ]);
    }
}
