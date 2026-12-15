<x-layouts::auth title="Kata sandi baru">
    <div class="flex flex-col gap-6">
        <x-auth-header title="Kata sandi baru" :description="'Kode benar. Buat kata sandi baru untuk '.$nama.'.'" />

        <form method="POST" action="{{ route('password.whatsapp.simpan') }}" class="flex flex-col gap-6">
            @csrf

            <flux:input name="password" label="Kata sandi baru" type="password" required autofocus autocomplete="new-password" placeholder="Kata sandi baru" viewable />
            <flux:input name="password_confirmation" label="Ulangi kata sandi baru" type="password" required autocomplete="new-password" placeholder="Ulangi kata sandi baru" viewable />

            <flux:button variant="primary" type="submit" class="w-full" data-test="simpan-sandi">Simpan kata sandi</flux:button>
        </form>
        <p class="text-center text-xs text-muted">Setelah disimpan, Anda keluar dari semua perangkat lain dan masuk kembali dengan kata sandi baru.</p>
    </div>
</x-layouts::auth>
