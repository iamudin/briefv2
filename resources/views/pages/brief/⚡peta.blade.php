<?php

use App\Models\AuditLog;
use App\Models\Laporan;
use App\Models\LokasiKerja;
use App\Models\Notifikasi;
use App\Models\Siap;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Peta Kehadiran')] class extends Component {
    public string $f = 'semua';
    public array $ditanya = [];

    public function mount(): void
    {
        AuditLog::catat('lihat_peta_kehadiran', null, ['tanggal' => today()->toDateString()]);
    }

    /** Posisi terakhir per pegawai hari ini: dari laporan terakhir, atau SIAP. */
    #[Computed]
    public function titik()
    {
        $siap = Siap::where('tanggal', today()->toDateString())->with('user.jabatan.unit')->get()->keyBy('user_id');
        $lap = Laporan::where('tanggal', today()->toDateString())->whereNotNull('lat')->orderBy('dilaporkan_at')->get()->keyBy('user_id');

        return $siap->map(function ($s) use ($lap) {
            $l = $lap[$s->user_id] ?? null;
            $src = $l ?? $s;
            $status = $src->dinas_luar ? 'dinas' : ($src->dalam_radius ? 'radius' : ($src->lat === null ? 'kosong' : 'luar'));

            return (object) [
                'id' => $s->user_id, 'nama' => $s->user->name, 'unit' => $s->user->jabatan?->unit?->singkatan,
                'lat' => $src->lat, 'lng' => $src->lng, 'status' => $status, 'jarak' => $src->jarak_m,
                'waktu' => ($l?->dilaporkan_at ?? $s->waktu)->format('H.i'), 'tujuan' => $src->tujuan_dinas_luar, 'sumber' => $l ? 'melapor' : 'SIAP',
                'atasan' => $s->user->jabatan?->atasan,
            ];
        })->values();
    }

    #[Computed]
    public function lokasi()
    {
        return LokasiKerja::where('aktif', true)->get(['nama', 'lat', 'lng', 'radius_m']);
    }

    public function tanya(int $userId): void
    {
        $t = $this->titik->firstWhere('id', $userId);
        abort_unless($t && $t->atasan, 404);
        Notifikasi::kirim($t->atasan, null, 'Klarifikasi lokasi pegawai', $t->nama.' tercatat di luar area tanpa izin ('.number_format(($t->jarak ?? 0) / 1000, 1, ',', '.').' km) pukul '.$t->waktu.'. Mohon dikonfirmasi.', route('pegawai.profil', $userId), 'lokasi');
        $this->ditanya[] = $userId;
        Flux::toast(variant: 'success', text: 'Ditanyakan ke '.$t->atasan->nama.'.');
    }
}; ?>

@php
    $t = $this->titik;
    $luar = $t->where('status', 'luar');
    $dinas = $t->where('status', 'dinas');
    $pin = $t->filter(fn ($x) => $x->lat !== null)->map(fn ($x) => ['lat' => $x->lat, 'lng' => $x->lng, 's' => $x->status, 'n' => $x->nama.' · '.$x->unit.' · '.$x->sumber.' '.$x->waktu])->values();
@endphp
<div>
    <x-brief.hero kicker="Posisi terakhir saat SIAP atau melapor · hanya Kadis" title="Peta Kehadiran" :back="route('dashboard')" />
    <x-brief.page class="lg:grid lg:grid-cols-3 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <div class="flex gap-1.5 overflow-x-auto" role="group">
                @foreach (['semua' => 'Semua · '.$t->count(), 'dinas' => 'Dinas luar · '.$dinas->count(), 'luar' => 'Tanpa izin · '.$luar->count()] as $k => $v)
                    <button wire:click="$set('f', '{{ $k }}')" @class(['b-pill shrink-0', 'b-pill-on' => $f === $k, 'b-pill-off' => $f !== $k])>{{ $v }}</button>
                @endforeach
            </div>
            <section class="b-card p-2 lg:p-2">
                <div wire:ignore x-data="{ peta: null, lapis: null, pin: @js($pin), lok: @js($this->lokasi) }"
                     x-init="$nextTick(() => {
                        peta = L.map($refs.peta, { attributionControl: true }).setView([lok[0]?.lat ?? 1.4730, lok[0]?.lng ?? 102.1170], 14);
                        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(peta);
                        lok.forEach(l => L.circle([l.lat, l.lng], { radius: l.radius_m, color: '#147346', weight: 2, fillOpacity: .15 }).addTo(peta).bindTooltip(l.nama, { permanent: true, direction: 'top' }));
                        lapis = L.layerGroup().addTo(peta);
                        const warna = { radius: '#147346', dinas: '#1A4272', luar: '#B3261E' };
                        window.addEventListener('peta-filter', e => {
                            lapis.clearLayers();
                            pin.filter(p => e.detail === 'semua' || p.s === e.detail).forEach(p => L.circleMarker([p.lat, p.lng], { radius: 6, color: '#fff', weight: 1.5, fillColor: warna[p.s] ?? '#999', fillOpacity: .95 }).addTo(lapis).bindTooltip(p.n));
                        });
                        window.dispatchEvent(new CustomEvent('peta-filter', { detail: 'semua' }));
                        const b = pin.map(p => [p.lat, p.lng]); if (b.length) peta.fitBounds(b, { padding: [24, 24], maxZoom: 15 });
                     })"
                     x-effect="window.dispatchEvent(new CustomEvent('peta-filter', { detail: $wire.f }))">
                    <div x-ref="peta" class="h-[360px] rounded-xl lg:h-[520px]"></div>
                </div>
                <div class="flex flex-wrap gap-3 px-2 pt-2 pb-1 text-xs">
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-green-600"></span>Di area kerja</span>
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-navy-700"></span>Dinas luar</span>
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-red-700"></span>Luar area, tanpa izin</span>
                </div>
            </section>
            <p class="text-[11px] text-muted">Lokasi hanya direkam saat SIAP, melapor, dan mengajukan dinas luar pada jam kerja. Koordinat mentah disimpan {{ \App\Models\Pengaturan::int('aturan.retensi_koordinat_hari') }} hari, selanjutnya hanya status rekap. Akses halaman ini tercatat di log audit.</p>
        </div>

        <div class="flex flex-col gap-3 lg:gap-5">
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Di luar area tanpa izin · {{ $luar->count() }}</h2>
                @forelse ($luar as $o)
                    <div class="flex items-center justify-between gap-2 border-b border-line py-2 last:border-0">
                        <div class="min-w-0"><a href="{{ route('pegawai.profil', $o->id) }}" wire:navigate class="block truncate text-sm font-bold hover:underline">{{ $o->nama }}</a>
                            <span class="text-xs text-muted">{{ $o->unit }} · {{ number_format(($o->jarak ?? 0) / 1000, 1, ',', '.') }} km · {{ $o->waktu }}</span></div>
                        @php $sudah = in_array($o->id, $ditanya); @endphp
                        <button wire:click="tanya({{ $o->id }})" @class(['shrink-0 rounded-[10px] px-2.5 py-1.5 text-xs font-bold', 'bg-green-100 text-green-800' => $sudah, 'border border-red-200 text-red-700' => ! $sudah])>{{ $sudah ? 'Ditanyakan ✓' : 'Tanya via atasan' }}</button>
                    </div>
                @empty
                    <span class="text-xs font-semibold text-green-800">Tidak ada pegawai di luar area tanpa izin.</span>
                @endforelse
            </section>
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Dinas luar · {{ $dinas->count() }}</h2>
                @forelse ($dinas->groupBy('tujuan') as $tujuan => $g)
                    <div class="flex items-start justify-between gap-2 border-b border-line py-2 last:border-0">
                        <div><div class="text-[13px] font-semibold">{{ $tujuan ?: 'Tujuan tidak diisi' }}</div><div class="text-xs text-muted">{{ $g->count() }} pegawai · {{ $g->pluck('unit')->unique()->implode(', ') }}</div></div>
                        <x-brief.status tone="navy">Sesuai tujuan</x-brief.status>
                    </div>
                @empty
                    <span class="text-xs text-muted">Tidak ada dinas luar hari ini.</span>
                @endforelse
            </section>
        </div>
    </x-brief.page>
</div>
