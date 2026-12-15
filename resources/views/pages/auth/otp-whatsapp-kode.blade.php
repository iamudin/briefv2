@php
    $rute = $alur === 'masuk' ? 'login.whatsapp' : 'password.whatsapp';
@endphp
<x-layouts::auth title="Masukkan kode WhatsApp">
    <div class="flex flex-col gap-6" x-data="{ code: '', sisa: {{ max(0, $menunggu['kedaluwarsa'] - now()->getTimestamp()) }}, init() { this.$nextTick(() => this.$refs.otp?.querySelector('input')?.focus()); setInterval(() => { if (this.sisa > 0) this.sisa-- }, 1000) } }">
        <x-auth-header title="Masukkan kode" :description="'Kode 6 angka sudah dikirim ke WhatsApp '.$menunggu['nomor'].'.'" />

        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route($rute.'.periksa') }}" class="flex flex-col gap-5 text-center">
            @csrf
            <div class="mx-auto my-2" x-ref="otp">
                <flux:otp x-model="code" length="6" name="code" label="Kode WhatsApp" label:sr-only class="mx-auto" />
            </div>
            @error('code')
                <flux:text color="red" data-test="galat-kode">{{ $message }}</flux:text>
            @enderror

            <flux:button variant="primary" type="submit" class="w-full" data-test="periksa-kode">{{ $alur === 'masuk' ? 'Masuk' : 'Lanjut' }}</flux:button>

            <p class="text-xs text-muted">
                <span x-show="sisa > 0">Kode berlaku <b x-text="Math.floor(sisa / 60) + ':' + String(sisa % 60).padStart(2, '0')"></b> lagi · sisa {{ $menunggu['sisa'] }} percobaan.</span>
                <span x-show="sisa <= 0" x-cloak class="text-red-700">Kode sudah kedaluwarsa. Minta kode baru.</span>
            </p>
        </form>

        <div class="flex items-center justify-center gap-4 text-sm">
            <form method="POST" action="{{ route($rute.'.batal') }}">
                @csrf
                <button type="submit" class="font-medium text-navy-700 underline">Batal</button>
            </form>
            <span class="text-muted">·</span>
            <form method="POST" action="{{ route($rute.'.ulang') }}">
                @csrf
                <button type="submit" class="font-medium text-navy-700 underline" data-test="kirim-ulang">Kirim ulang kode</button>
            </form>
        </div>
    </div>
</x-layouts::auth>
