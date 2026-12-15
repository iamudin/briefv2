<x-layouts::auth :title="__('Log in')">
    <div class="flex flex-col gap-6">
        <x-auth-header title="Masuk ke BRIEF" description="Gunakan email dinas dan kata sandi Anda" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6">
            @csrf

            <!-- Email Address -->
            <flux:input
                name="email"
                :label="'Email'"
                :value="old('email')"
                type="email"
                required
                autofocus
                autocomplete="email"
                placeholder="nama@dpmptsp.bengkaliskab.go.id"
            />

            <!-- Password -->
            <div class="relative">
                <flux:input
                    name="password"
                    :label="'Kata sandi'"
                    type="password"
                    required
                    autocomplete="current-password"
                    :placeholder="'Kata sandi'"
                    viewable
                />

                @if (Route::has('password.request'))
                    <flux:link class="absolute top-0 text-sm end-0" :href="route('password.request')" wire:navigate>
                        Lupa kata sandi?
                    </flux:link>
                @endif
            </div>

            <!-- Remember Me -->
            <flux:checkbox name="remember" :label="'Ingat saya'" :checked="old('remember')" />

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                    Masuk
                </flux:button>
            </div>
        </form>

        @if (\App\Services\WhatsAppService::aktif())
            <div class="flex flex-col gap-3" data-test="login-whatsapp">
                <div class="flex items-center gap-3 text-xs text-muted"><span class="h-px flex-1 bg-line"></span>atau<span class="h-px flex-1 bg-line"></span></div>
                <flux:button :href="route('login.whatsapp')" icon="chat-bubble-left-right" class="w-full">
                    Masuk dengan kode WhatsApp
                </flux:button>
            </div>
        @endif

        @if (app()->isLocal())
            <div class="rounded-2xl border border-line bg-white p-4" x-data>
                <div class="mb-2 text-xs font-bold text-ink">Akun demo (mode lokal) · kata sandi: <code>password</code></div>
                <div class="grid grid-cols-2 gap-1.5">
                    @foreach ([
                        'kadis@brief.test' => 'Kepala Dinas', 'sekretaris@brief.test' => 'Sekretaris', 'kabid.pelayanan@brief.test' => 'Kabid Pelayanan',
                        'madya.pm@brief.test' => 'JF Ahli Madya PM', 'ketua.berusaha@brief.test' => 'Ketua Tim Berusaha', 'kasubbag.umum@brief.test' => 'Kasubbag Umum',
                        'staf@brief.test' => 'Staf (Analis Perizinan)', 'operator.surat@brief.test' => 'Operator Surat (E-Arsip)', 'staf.umum@brief.test' => 'Staf ber-akses E-Arsip', 'satpam@brief.test' => 'Satpam (Pendukung)', 'admin@brief.test' => 'Admin Sekretariat',
                        'superadmin@brief.test' => 'Super Admin',
                    ] as $em => $lbl)
                        <button type="button" class="rounded-lg border border-line px-2 py-1.5 text-left text-[11px] font-semibold text-navy-900 hover:bg-navy-50"
                            @click="document.querySelector('input[name=email]').value='{{ $em }}'; document.querySelector('input[name=password]').value='password'; document.querySelector('[data-test=login-button]').click()">{{ $lbl }}</button>
                    @endforeach
                </div>
            </div>
        @endif

    </div>
</x-layouts::auth>
