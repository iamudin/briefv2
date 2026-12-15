@php
    $c = $alur === 'masuk'
        ? ['rute' => 'login.whatsapp', 'judul' => 'Masuk dengan WhatsApp', 'desk' => 'Kode masuk 6 angka dikirim ke nomor WhatsApp yang terdaftar di BRIEF',
            'tidak' => 'Masuk dengan WhatsApp sedang tidak tersedia. Gunakan email dan kata sandi.']
        : ['rute' => 'password.whatsapp', 'judul' => 'Lupa kata sandi', 'desk' => 'Kode 6 angka dikirim ke nomor WhatsApp yang terdaftar di BRIEF untuk mengatur ulang kata sandi',
            'tidak' => 'Atur ulang lewat WhatsApp sedang tidak tersedia. Gunakan tautan lewat email.'];
@endphp
<x-layouts::auth :title="$c['judul']">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="$c['judul']" :description="$c['desk']" />

        @if ($tersedia)
            <form method="POST" action="{{ route($c['rute'].'.kirim') }}" class="flex flex-col gap-6">
                @csrf

                <flux:input
                    name="akun"
                    label="Nomor WhatsApp atau NIP"
                    :value="old('akun')"
                    required
                    autofocus
                    inputmode="numeric"
                    autocomplete="tel"
                    placeholder="mis. 0812xxxxxxxx atau NIP"
                />

                @if ($alur === 'masuk')
                    <flux:checkbox name="remember" label="Ingat saya" :checked="old('remember')" />
                @endif

                <flux:button variant="primary" type="submit" class="w-full" data-test="kirim-kode">
                    Kirim kode ke WhatsApp
                </flux:button>
            </form>
            <p class="text-center text-xs text-muted">Nomor WhatsApp diatur Admin Sekretariat di Master Data → Pegawai. Hubungi admin bila nomor Anda belum terdaftar atau berganti.</p>
        @else
            <div class="rounded-xl border border-gold-200 bg-gold-50 p-4 text-sm text-gold-800" data-test="wa-tidak-tersedia">{{ $c['tidak'] }}</div>
        @endif

        <div class="flex flex-col items-center gap-1 text-center text-sm">
            @if ($alur === 'sandi')
                <flux:link :href="route('password.request')" wire:navigate>Atur ulang lewat email</flux:link>
            @endif
            <flux:link :href="route('login')" wire:navigate>Kembali ke halaman masuk</flux:link>
        </div>
    </div>
</x-layouts::auth>
