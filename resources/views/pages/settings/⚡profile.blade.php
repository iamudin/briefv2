<?php

use App\Concerns\ProfileValidationRules;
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
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        if (config('fortify.lowercase_usernames')) {
            $this->email = Str::lower($this->email);
        }

        $validated = $this->validate($this->profileRules($user->id) + [
            'no_wa' => ['nullable', 'regex:/^(08|628)\d{7,12}$/'],
        ], [], ['no_wa' => 'nomor WhatsApp']);
        $validated['no_wa'] = $validated['no_wa'] ?: null;

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        Flux::toast(variant: 'success', text: 'Profil diperbarui.');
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
                <p class="mt-1 text-[11px] text-muted">Dipakai untuk meneruskan arahan, pengingat, dan undangan pembinaan.</p>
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
