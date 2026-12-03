<?php

namespace App\Models;

use App\Casts\Tanggal;
use App\Models\Concerns\PunyaWhatsapp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Surat masuk E-Arsip. */
class SuratMasuk extends Model
{
    use PunyaWhatsapp;

    protected $guarded = [];

    /** @var array<string, string> */
    public const SIFAT = [
        'biasa' => 'Biasa',
        'segera' => 'Segera',
        'sangat_segera' => 'Sangat Segera',
        'rahasia' => 'Rahasia',
    ];

    /**
     * Pilihan "harapan" disposisi. Item dengan 'prefix' meminta isian nama unit/jabatan.
     *
     * @var array<string, array<int, array{text:string, prefix?:string}>>
     */
    public const HARAPAN = [
        'Tindak lanjut & pelaksanaan' => [
            ['text' => 'Tindak lanjuti sesuai ketentuan/prosedur'],
            ['text' => 'Selesaikan segera'],
            ['text' => 'Pelajari dan laporkan'],
            ['text' => 'Proses sesuai aturan'],
        ],
        'Koordinasi & diskusi' => [
            ['text' => 'Koordinasikan dengan', 'prefix' => 'Koordinasikan dengan '],
            ['text' => 'Bicarakan dengan saya'],
            ['text' => 'Minta pertimbangan/saran teknis dari', 'prefix' => 'Minta pertimbangan/saran teknis dari '],
        ],
        'Penyiapan dokumen & balasan' => [
            ['text' => 'Siapkan konsep balasan'],
            ['text' => 'Siapkan bahan/data'],
            ['text' => 'Agendakan'],
        ],
        'Kehadiran & perwakilan' => [
            ['text' => 'Hadir/Wakili saya'],
            ['text' => 'Dampingi saya'],
        ],
        'Informasi & pengarsipan' => [
            ['text' => 'Untuk diketahui (U.d.k.)'],
            ['text' => 'File / Arsipkan'],
        ],
    ];

    protected function casts(): array
    {
        return [
            'tanggal_surat' => Tanggal::class,
            'tanggal_terima' => Tanggal::class,
            'paraf_at' => 'datetime',
            'disposisi_at' => 'datetime',
            'harapan' => 'array',
        ];
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_user_id');
    }

    public function operatorJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'operator_jabatan_id');
    }

    public function verifikatorJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'verifikator_jabatan_id');
    }

    public function kadisJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'kadis_jabatan_id');
    }

    public function parafUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paraf_user_id');
    }

    public function disposisiUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disposisi_user_id');
    }

    public function disposisi(): HasMany
    {
        return $this->hasMany(DisposisiSurat::class)->orderBy('id');
    }

    public function tahap(): string
    {
        return match (true) {
            $this->paraf_at === null => 'paraf',
            $this->disposisi_at === null => 'kadis',
            default => 'disposisi',
        };
    }

    public function tahapLabel(): string
    {
        return ['paraf' => 'Menunggu paraf', 'kadis' => 'Menunggu disposisi Kadis', 'disposisi' => 'Sudah didisposisi'][$this->tahap()];
    }

    /** Nada chip x-brief.status. */
    public function tahapTone(): string
    {
        return ['paraf' => 'gold', 'kadis' => 'navy', 'disposisi' => 'green'][$this->tahap()];
    }

    public function sifatLabel(): string
    {
        return self::SIFAT[$this->sifat] ?? $this->sifat;
    }

    public function sifatTone(): string
    {
        return ['segera' => 'gold', 'sangat_segera' => 'red', 'rahasia' => 'navy'][$this->sifat] ?? 'gray';
    }

    public function isPdf(): bool
    {
        return str_ends_with(mb_strtolower($this->file_nama), '.pdf');
    }
}
