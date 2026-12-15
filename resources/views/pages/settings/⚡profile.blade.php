<?php

use App\Concerns\ProfileValidationRules;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\OtpWhatsAppService;
use App\Services\WhatsAppService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Profil')] class extends Component {
    use ProfileValidationRules;

    public string $name = '';
    public string $email = '';

    public string $no_wa = '';

    public string $kodeWa = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
        $this->no_wa = (string) Auth::user()->no_wa;
    }

    /**
     * Simpan nama & email. Nomor WhatsApp yang berubah tidak langsung disimpan:
     * kode verifikasi dikirim ke nomor baru, dan nomor baru dipakai setelah kode benar.
     */
    public function updateProfileInformation(OtpWhatsAppService $otp): void
    {
        $user = Auth::user();

        if (config('fortify.lowercase_usernames')) {
            $this->email = Str::lower($this->email);
        }

        $validated = $this->validate($this->profileRules($user->id) + [
            'no_wa' => ['nullable', 'regex:/^(08|628)\d{7,12}$/'],
        ], [], ['no_wa' => 'nomor WhatsApp']);
        $nomorBaru = WhatsAppService::formatNomor($validated['no_wa'] ?? null);
        unset($validated['no_wa']);

        $gantiNomor = $nomorBaru !== WhatsAppService::formatNomor($user->no_wa);
        if ($gantiNomor && $nomorBaru && $this->nomorDipakaiLain($nomorBaru, $user->id)) {
            $this->addError('no_wa', 'Nomor WhatsApp ini sudah terdaftar di akun lain. Hubungi Admin Sekretariat bila nomor ini milik Anda.');

            return;
        }

        $user->fill($validated);
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }
        if ($gantiNomor && ! $nomorBaru) {
            $user->no_wa = null;
        }
        $user->save();

        if (! $gantiNomor || ! $nomorBaru) {
            $otp->batal($this->req(), 'nomor');
            Flux::toast(variant: 'success', text: 'Profil diperbarui.');

            return;
        }

        if ($galat = $otp->kirimVerifikasiNomor($this->req(), $user, $nomorBaru)) {
            $this->addError('no_wa', $galat);

            return;
        }
        $this->kodeWa = '';
        Flux::toast(variant: 'success', text: 'Profil disimpan. Masukkan kode yang dikirim ke WhatsApp nomor baru untuk mengganti nomor.');
    }

    /** Periksa kode; bila benar, nomor yang menerima kode menjadi nomor WhatsApp akun. */
    public function verifikasiWa(OtpWhatsAppService $otp): void
    {
        $this->validate(['kodeWa' => ['required', 'digits:6']], [], ['kodeWa' => 'kode']);
        [$u, $galat, , $nomor] = $otp->periksa($this->req(), $this->kodeWa, 'nomor');
        $this->kodeWa = '';
        if ($galat || ! $u || $u->id !== Auth::id() || ! $nomor) {
            $this->addError('kodeWa', $galat ?? 'Kode tidak valid untuk akun ini.');

            return;
        }
        if ($this->nomorDipakaiLain($nomor, $u->id)) {
            $this->addError('no_wa', 'Nomor WhatsApp ini sudah terdaftar di akun lain.');

            return;
        }

        $lama = $u->no_wa;
        $u->forceFill(['no_wa' => '0'.substr($nomor, 2)])->save();
        $this->no_wa = $u->no_wa;
        AuditLog::catat('ganti_nomor_wa', $u, ['nomor' => [$lama ? OtpWhatsAppService::samarkan((string) WhatsAppService::formatNomor($lama)) : null, OtpWhatsAppService::samarkan($nomor)]]);
        Flux::toast(variant: 'success', text: 'Nomor WhatsApp terverifikasi dan disimpan.');
    }

    public function kirimUlangWa(OtpWhatsAppService $otp): void
    {
        if ($galat = $otp->ulang($this->req(), 'nomor')) {
            $this->addError('kodeWa', $galat);

            return;
        }
        Flux::toast(variant: 'success', text: 'Kode baru dikirim.');
    }

    public function batalWa(OtpWhatsAppService $otp): void
    {
        $otp->batal($this->req(), 'nomor');
        $this->no_wa = (string) Auth::user()->no_wa;
        $this->kodeWa = '';
        $this->resetErrorBag(['no_wa', 'kodeWa']);
    }

    #[Computed]
    public function menungguWa(): ?array
    {
        return app(OtpWhatsAppService::class)->menunggu($this->req(), 'nomor');
    }

    /** Request dengan sesi (permintaan Livewire selalu bersesi; uji Livewire::test belum tentu). */
    private function req(): \Illuminate\Http\Request
    {
        $r = request();
        if (! $r->hasSession()) {
            $r->setLaravelSession(app('session.store'));
        }

        return $r;
    }

    private function nomorDipakaiLain(string $nomor, int $userId): bool
    {
        return User::whereKeyNot($userId)->whereNotNull('no_wa')->pluck('no_wa')
            ->contains(fn ($n) => WhatsAppService::formatNomor($n) === $nomor);
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! Auth::user() instanceof MustVerifyEmail
            || (Auth::user() instanceof MustVerifyEmail && Auth::user()->hasVerifiedEmail());
    }
}; ?>

@php
    $u = auth()->user()->load('jabatan.unit', 'jabatan.atasan');
    $jab = \App\Support\Akses::jabatan();
@endphp
<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout heading="Data akun" subheading="Nama, email untuk masuk, dan nomor WhatsApp untuk pemberitahuan dinas.">
        <x-slot:atas>
            <section class="b-card flex items-center gap-4">
                <flux:avatar :name="$u->name" :initials="$u->initials()" size="lg" color="auto" />
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="truncate text-base font-bold">{{ $u->name }}</span>
                    <span class="truncate text-xs text-muted">{{ $jab?->nama ?? $u->role->label() }}{{ $jab ? ' · '.$jab->unit?->nama : '' }}</span>
                    @if (\App\Support\Akses::sebagaiPlh())<span class="b-chip w-fit bg-gold-50 text-gold-800">Sedang menjalankan Plh</span>@endif
                </div>
            </section>
        </x-slot:atas>

        <form wire:submit="updateProfileInformation" class="flex flex-col gap-3">
            <div>
                <label class="b-label" for="name">Nama lengkap</label>
                <input id="name" wire:model="name" class="b-input" required autocomplete="name">
                @error('name')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="b-label" for="email">Email (untuk masuk)</label>
                <input id="email" type="email" wire:model="email" class="b-input" required autocomplete="email">
                @error('email')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                @if ($this->hasUnverifiedEmail)
                    <p class="mt-2 text-xs text-gold-800">Email belum terverifikasi.
                        <button type="button" class="font-bold underline" wire:click.prevent="resendVerificationNotification">Kirim ulang email verifikasi</button></p>
                    @if (session('status') === 'verification-link-sent')<p class="mt-1 text-xs font-semibold text-green-800">Tautan verifikasi baru telah dikirim.</p>@endif
                @endif
            </div>
            <div>
                <label class="b-label" for="no_wa">Nomor WhatsApp dinas</label>
                <input id="no_wa" wire:model="no_wa" class="b-input" inputmode="tel" placeholder="08…">
                @error('no_wa')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                <p class="mt-1 text-[11px] text-muted">Dipakai untuk masuk dengan WhatsApp, meneruskan arahan, pengingat, dan undangan pembinaan. Nomor baru wajib diverifikasi dengan kode yang dikirim ke nomor tersebut.</p>
                @if ($w = $this->menungguWa)
                    <div class="mt-2 flex flex-col gap-2 rounded-xl border border-gold-200 bg-gold-50 p-3" data-test="verifikasi-wa">
                        <p class="text-xs text-gold-800">Kode verifikasi dikirim ke <b>{{ $w['nomor'] }}</b>, berlaku sampai {{ \Illuminate\Support\Carbon::createFromTimestamp($w['kedaluwarsa'])->timezone(config('app.timezone'))->format('H.i') }}.
                            Nomor terdaftar saat ini: <b>{{ auth()->user()->no_wa ?: '—' }}</b> (belum berubah sampai kode benar).</p>
                        <div class="flex flex-wrap items-center gap-2">
                            <input wire:model="kodeWa" wire:keydown.enter.prevent="verifikasiWa" class="b-input w-36 text-center tracking-[0.3em]" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="••••••" aria-label="Kode verifikasi">
                            <button type="button" wire:click="verifikasiWa" class="b-btn-navy">Verifikasi</button>
                            <button type="button" wire:click="kirimUlangWa" class="text-xs font-semibold text-navy-700 underline">Kirim ulang</button>
                            <button type="button" wire:click="batalWa" class="text-xs font-semibold text-muted underline">Batal</button>
                        </div>
                        @error('kodeWa')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                @endif
            </div>
            <div class="flex justify-end">
                <button type="submit" class="b-btn-navy min-w-32" data-test="update-profile-button">Simpan</button>
            </div>
        </form>

        <x-slot:bawah>
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Data kepegawaian</h2>
                <p class="b-sub">Dikelola Admin Sekretariat. Hubungi admin bila ada yang tidak sesuai.</p>
                <dl class="mt-1 grid gap-x-6 gap-y-2.5 text-[13px] sm:grid-cols-2">
                    <div><dt class="text-xs text-muted">NIP</dt><dd class="font-semibold">{{ $u->nip ?? '—' }}</dd></div>
                    <div><dt class="text-xs text-muted">Status</dt><dd class="font-semibold">{{ $u->status_kepegawaian }}</dd></div>
                    <div><dt class="text-xs text-muted">Jabatan definitif</dt><dd class="font-semibold">{{ $u->jabatan?->nama ?? '—' }}</dd></div>
                    <div><dt class="text-xs text-muted">Jenjang</dt><dd class="font-semibold">{{ $u->jabatan?->jenjang->label() ?? '—' }}</dd></div>
                    <div><dt class="text-xs text-muted">Unit</dt><dd class="font-semibold">{{ $u->jabatan?->unit?->nama ?? '—' }}</dd></div>
                    <div><dt class="text-xs text-muted">Atasan langsung</dt><dd class="font-semibold">{{ $u->jabatan?->atasan?->nama ?? '—' }}</dd></div>
                    <div><dt class="text-xs text-muted">Peran sistem</dt><dd class="font-semibold">{{ $u->role->label() }}</dd></div>
                </dl>
            </section>
        </x-slot:bawah>
    </x-pages::settings.layout>
</section>
