<?php

namespace App\Enums;

enum Jenjang: string
{
    case Kadis = 'kadis';
    case Eselon3 = 'eselon3';
    case JfMadya = 'jf_madya';
    case Eselon4 = 'eselon4';
    case JfMuda = 'jf_muda';
    case Staf = 'staf';
    case Pendukung = 'pendukung';

    public function label(): string
    {
        return match ($this) {
            self::Kadis => 'Kepala Dinas',
            self::Eselon3 => 'Eselon III',
            self::JfMadya => 'JF Ahli Madya',
            self::Eselon4 => 'Eselon IV',
            self::JfMuda => 'JF Ahli Muda / Ketua Tim',
            self::Staf => 'Staf',
            self::Pendukung => 'Tim Pendukung',
        };
    }

    /** 1 = Kadis, 2 = Eselon III/JF Madya, 3 = Eselon IV/Ketua Tim, 4 = staf & pendukung */
    public function level(): int
    {
        return match ($this) {
            self::Kadis => 1,
            self::Eselon3, self::JfMadya => 2,
            self::Eselon4, self::JfMuda => 3,
            self::Staf, self::Pendukung => 4,
        };
    }

    /** Pejabat: datanya melekat pada jabatan. */
    public function isPejabat(): bool
    {
        return $this->level() <= 3;
    }

    /** Tingkat arahan yang dikirim jenjang ini. */
    public function tingkatArahan(): ?string
    {
        return match ($this->level()) {
            1 => 'kadis',
            2 => 'eselon3',
            3 => 'eselon4',
            default => null,
        };
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all();
    }
}
