<?php

namespace App\Jobs;

use App\Models\WhatsappPesan;
use App\Services\WhatsAppService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Kirim satu pesan WhatsApp lewat gateway. Galat gateway dicoba ulang 3x berjeda.
 *
 * Pengaman anti-blokir nomor pengirim (selain jadwal berjeda dari WhatsAppService::jadwalkan):
 *  - jarak antarpesan minimal JEDA_MIN detik, juga bila worker sempat mati lalu banyak job jatuh tempo bersamaan;
 *  - batas pesan terkirim per jam dari nomor pengirim;
 *  - pesan yang tertunda lebih dari KEDALUWARSA_JAM jam tidak dikirim lagi;
 *  - rem darurat: saat aktif pesan ditahan; gagal beruntun memasang rem otomatis.
 * Menunda karena jeda/batas memakai release() (bukan galat), sehingga tidak dihitung sebagai kegagalan.
 */
class KirimWhatsApp implements ShouldQueue
{
    use Queueable;

    public int $tries = 60;

    /** Kegagalan gateway sungguhan yang ditoleransi sebelum pesan ditandai gagal. */
    public int $maxExceptions = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public int $pesanId) {}

    public function handle(WhatsAppService $wa): void
    {
        $pesan = WhatsappPesan::find($this->pesanId);
        if (! $pesan || in_array($pesan->status, ['terkirim', 'dilewati', 'ditahan'], true)) {
            return;
        }

        if ($rem = WhatsAppService::rem()) {
            $pesan->update(['status' => 'ditahan', 'galat' => 'Ditahan: rem darurat aktif — '.$rem['alasan']]);

            return;
        }

        if ($pesan->jenis !== 'uji' && $pesan->created_at->lt(now()->subHours(WhatsAppService::KEDALUWARSA_JAM))) {
            $pesan->update(['status' => 'dilewati', 'galat' => 'Kedaluwarsa: tertunda lebih dari '.WhatsAppService::KEDALUWARSA_JAM.' jam.']);

            return;
        }

        $antrean = $this->job && ! $this->job instanceof SyncJob;
        $kunci = $antrean ? Cache::lock('wa.kirim', 60) : null;
        if ($kunci && ! $kunci->get()) {
            $this->release(WhatsAppService::jeda()[0] ?: 5);

            return;
        }

        try {
            if ($antrean && ($tunda = $this->perluTunda()) > 0) {
                $this->release($tunda);

                return;
            }
            Cache::put('wa.terakhir_kirim', now()->timestamp, now()->addHour());

            $pesan->increment('percobaan');
            $res = $wa->kirimTeks($pesan->tujuan, $pesan->teks);
        } finally {
            $kunci?->release();
        }

        if (! $res->successful()) {
            $galat = WhatsAppService::pesanGalat($res);
            $pesan->update(['galat' => str($galat)->limit(300)->toString()]);
            WhatsAppService::catatHasil(false, $galat);

            // 400/401/404 (mis. nomor tidak terdaftar di WhatsApp, API key salah) tidak akan berhasil bila diulang
            if (WhatsAppService::galatPermanen($res->status())) {
                $this->fail(new RuntimeException($galat));

                return;
            }

            throw new RuntimeException('Gagal mengirim WhatsApp ke '.$pesan->tujuan.': '.$galat);
        }

        WhatsAppService::catatHasil(true);
        $pesan->update(['status' => 'terkirim', 'terkirim_at' => now(), 'galat' => null, 'gateway_id' => $res->json('data.key.id')]);
    }

    /** Detik yang harus ditunggu sebelum boleh mengirim (jarak minimal & batas per jam); 0 = boleh sekarang. */
    private function perluTunda(): int
    {
        [$min, $maks] = WhatsAppService::jeda();
        $terakhir = (int) Cache::get('wa.terakhir_kirim', 0);
        if ($min > 0 && now()->timestamp - $terakhir < $min) {
            return $min - (now()->timestamp - $terakhir) + random_int(0, max(0, $maks - $min));
        }

        $sejam = WhatsappPesan::where('status', 'terkirim')->where('terkirim_at', '>=', now()->subHour());
        if ((clone $sejam)->count() >= WhatsAppService::batasPengirimPerJam()) {
            $tertua = (clone $sejam)->min('terkirim_at');

            return max(30, (int) now()->diffInSeconds(Carbon::parse($tertua)->addHour(), true)) + random_int(0, 30);
        }

        return 0;
    }

    public function failed(?Throwable $e): void
    {
        WhatsappPesan::whereKey($this->pesanId)->where('status', '!=', 'terkirim')
            ->update(['status' => 'gagal', 'galat' => str($e?->getMessage() ?? 'Gagal')->limit(300)->toString()]);
    }
}
