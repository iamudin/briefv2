<?php

namespace App\Enums;

enum Role: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case Pegawai = 'pegawai';
    case OperatorSurat = 'operator_surat';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin',
            self::Admin => 'Admin Sekretariat',
            self::Pegawai => 'Pegawai',
            self::OperatorSurat => 'Operator Surat (E-Arsip)',
        };
    }

    /** Peran yang boleh ditetapkan Admin Sekretariat (selain Super Admin). */
    public static function untukAdmin(): array
    {
        return [self::Pegawai->value, self::OperatorSurat->value];
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all();
    }
}
