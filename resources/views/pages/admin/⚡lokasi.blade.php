<?php

use App\Models\AuditLog;
use App\Models\LokasiKerja;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Lokasi & Radius')] class extends Component {
    public ?int $editId = null;
    public array $form = ['nama' => '', 'lat' => '', 'lng' => '', 'radius_m' => 100, 'aktif' => true];

    #[Computed]
    public function lokasi()
    {
        return LokasiKerja::orderBy('id')->get();
    }

    public function ubah(int $id): void
    {
        $l = LokasiKerja::findOrFail($id);
        $this->editId = $id;
        $this->form = $l->only(['nama', 'lat', 'lng', 'radius_m', 'aktif']);
        $this->dispatch('lokasi-pilih', lat: $l->lat, lng: $l->lng, radius: $l->radius_m);
    }

    public function baru(): void
    {
        $this->editId = null;
        $this->form = ['nama' => '', 'lat' => '', 'lng' => '', 'radius_m' => 100, 'aktif' => true];
    }

    public function simpan(): void
    {
        $d = $this->validate(['form.nama' => 'required|max:100', 'form.lat' => 'required|numeric|between:-90,90', 'form.lng' => 'required|numeric|between:-180,180',
            'form.radius_m' => 'required|integer|between:20,2000', 'form.aktif' => 'boolean'], [], ['form.lat' => 'lintang', 'form.lng' => 'bujur', 'form.radius_m' => 'radius'])['form'];
        $l = $this->editId ? LokasiKerja::findOrFail($this->editId) : new LokasiKerja;
        $l->fill($d)->save();
        AuditLog::catat('simpan_lokasi_kerja', $l, $d);
        $this->editId = $l->id;
        unset($this->lokasi);
        Flux::toast(variant: 'success', text: 'Lokasi disimpan. Muat ulang halaman untuk memperbarui peta.');
    }
}; ?>

<div>
    <x-brief.hero kicker="Geofence kantor DPMPTSP dan MPP" title="Lokasi & Radius" />
    <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start">
        <section class="b-card p-2 lg:col-span-3 lg:p-2">
            <div wire:ignore x-data="{ peta: null, pen: null, lok: @js($this->lokasi->map->only(['nama', 'lat', 'lng', 'radius_m'])) }"
                 x-init="$nextTick(() => {
                    peta = L.map($refs.peta).setView([lok[0]?.lat ?? 1.4730, lok[0]?.lng ?? 102.1170], 15);
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(peta);
                    lok.forEach(l => L.circle([l.lat, l.lng], { radius: l.radius_m, color: '#147346', weight: 2, fillOpacity: .12 }).addTo(peta).bindTooltip(l.nama, { permanent: true }));
                    const tandai = (lat, lng, r) => { if (pen) peta.removeLayer(pen); pen = L.circle([lat, lng], { radius: r || 100, color: '#D19C2D', weight: 2, dashArray: '4' }).addTo(peta); };
                    peta.on('click', e => { $wire.set('form.lat', e.latlng.lat.toFixed(7)); $wire.set('form.lng', e.latlng.lng.toFixed(7)); tandai(e.latlng.lat, e.latlng.lng, $wire.form.radius_m); });
                    window.addEventListener('lokasi-pilih', e => { peta.setView([e.detail.lat, e.detail.lng], 16); tandai(e.detail.lat, e.detail.lng, e.detail.radius); });
                 })">
                <div x-ref="peta" class="h-[360px] rounded-xl lg:h-[480px]"></div>
            </div>
            <p class="px-2 pt-2 text-[11px] text-muted">Klik peta untuk mengisi titik koordinat. Lingkaran hijau = radius tersimpan; emas = sedang diedit.</p>
        </section>
        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <section class="b-card flex flex-col gap-2">
                <div class="flex items-center justify-between"><h2 class="b-h2">Lokasi kerja</h2><button wire:click="baru" class="text-xs font-bold text-green-600">+ Lokasi baru</button></div>
                @foreach ($this->lokasi as $l)
                    <button wire:click="ubah({{ $l->id }})" @class(['flex justify-between rounded-xl border px-3 py-2 text-left text-[13px]', 'border-navy-700 bg-navy-50' => $editId === $l->id, 'border-line' => $editId !== $l->id])>
                        <span class="font-semibold">{{ $l->nama }}</span><span class="text-xs text-muted">r {{ $l->radius_m }} m{{ $l->aktif ? '' : ' · nonaktif' }}</span>
                    </button>
                @endforeach
            </section>
            <form wire:submit="simpan" class="b-card grid gap-3">
                <h2 class="b-h2">{{ $editId ? 'Ubah lokasi' : 'Lokasi baru' }}</h2>
                <div><label class="b-label">Nama</label><input wire:model="form.nama" class="b-input">@error('form.nama')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <div class="grid grid-cols-2 gap-2">
                    <div><label class="b-label">Lintang</label><input wire:model="form.lat" class="b-input">@error('form.lat')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
                    <div><label class="b-label">Bujur</label><input wire:model="form.lng" class="b-input">@error('form.lng')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
                </div>
                <div><label class="b-label">Radius (meter)</label><input type="number" wire:model="form.radius_m" class="b-input">@error('form.radius_m')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
                <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" wire:model="form.aktif" class="size-5 accent-green-600"> Aktif</label>
                <button class="b-btn-primary">Simpan</button>
                <p class="text-[11px] text-muted">Koordinat contoh perlu diganti dengan titik resmi Kantor DPMPTSP dan MPP Bengkalis.</p>
            </form>
        </div>
    </x-brief.page>
</div>
