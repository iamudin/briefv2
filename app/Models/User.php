<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'nip', 'email', 'no_wa', 'status_kepegawaian', 'role', 'jabatan_id', 'aktif', 'akses_earsip', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** Nilai bawaan agar konsisten dengan default kolom basis data. */
    protected $attributes = ['role' => 'pegawai', 'aktif' => true, 'akses_earsip' => false, 'status_kepegawaian' => 'PNS'];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'aktif' => 'boolean',
            'akses_earsip' => 'boolean',
        ];
    }

    public function jabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class);
    }

    public function riwayatJabatan(): HasMany
    {
        return $this->hasMany(RiwayatJabatan::class)->orderByDesc('mulai');
    }

    public function siaps(): HasMany
    {
        return $this->hasMany(Siap::class);
    }

    public function rekap(): HasMany
    {
        return $this->hasMany(RekapHarian::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === Role::SuperAdmin;
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, [Role::SuperAdmin, Role::Admin], true);
    }

    /** Staf yang ditugaskan menginput surat masuk E-Arsip. */
    public function isOperatorSurat(): bool
    {
        return $this->role === Role::OperatorSurat;
    }

    /** Staf diberi akses E-Arsip (operator surat otomatis berhak). Pejabat selalu berhak — lihat Akses::boleh('earsip'). */
    public function punyaAksesEarsip(): bool
    {
        return $this->akses_earsip || $this->isOperatorSurat();
    }

    /** Jabatan atasan langsung (dari struktur jabatan). */
    public function atasanJabatan(): ?Jabatan
    {
        return $this->jabatan?->atasan;
    }

    /** Pejabat yang sedang memegang jabatan atasan (definitif atau Plh). */
    public function atasanUser(): ?User
    {
        return $this->atasanJabatan()?->pemegang();
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
