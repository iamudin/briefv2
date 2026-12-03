<?php

namespace App\Jobs;

use App\Models\WhatsappPesan;
use App\Services\WhatsAppService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/** Kirim satu pesan WhatsApp lewat gateway; dicoba ulang 3x dengan jeda (bukan berulang tanpa batas). */
class KirimWhatsApp implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public int $pesanId) {}

    public function handle(WhatsAppService $wa): void
    {
        $pesan = WhatsappPesan::find($this->pesanId);
        if (! $pesan || $pesan->status === 'terkirim') {
            return;
        }

        $pesan->increment('percobaan');
        $res = $wa->kirimTeks($pesan->tujuan, $pesan->teks);

        if (! $res->successful()) {
            $galat = WhatsAppService::pesanGalat($res);
            $pesan->update(['galat' => str($galat)->limit(300)->toString()]);

            // 400/401/404 (mis. nomor tidak terdaftar di WhatsApp, API key salah) tidak akan berhasil bila diulang
            if (WhatsAppService::galatPermanen($res->status())) {
                $this->fail(new RuntimeException($galat));

                return;
            }

            throw new RuntimeException('Gagal mengirim WhatsApp ke '.$pesan->tujuan.': '.$galat);
        }

        $pesan->update(['status' => 'terkirim', 'terkirim_at' => now(), 'galat' => null, 'gateway_id' => $res->json('data.key.id')]);
    }

    public function failed(?Throwable $e): void
    {
        WhatsappPesan::whereKey($this->pesanId)->update(['status' => 'gagal', 'galat' => str($e?->getMessage() ?? 'Gagal')->limit(300)->toString()]);
    }
}
