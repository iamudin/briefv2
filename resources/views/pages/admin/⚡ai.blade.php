<?php

use App\Models\AnalisaBrief;
use App\Models\AuditLog;
use App\Models\Pengaturan;
use App\Services\AnalisaBriefService;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Pengaturan Analisa AI (Claude, Anthropic API) untuk Nilai BRIEF. Hanya Super Admin. */
new #[Title('Analisa AI')] class extends Component {
    public bool $aktif = false;
    public string $apiKey = ''; // kosong = pertahankan key tersimpan
    public string $model = AnalisaBriefService::MODEL_BAWAAN;
    public string $effort = 'high';

    public function mount(): void
    {
        $this->aktif = Pengaturan::get('ai.aktif') === '1';
        $this->model = AnalisaBriefService::model();
        $this->effort = AnalisaBriefService::effort();
    }

    public function simpan(): void
    {
        $this->resetErrorBag();
        $this->validate([
            'apiKey' => ['nullable', 'string', 'max:300'],
            'model' => ['required', Rule::in(array_keys(AnalisaBriefService::MODEL))],
            'effort' => ['required', Rule::in(array_keys(AnalisaBriefService::EFFORT))],
        ], [], ['apiKey' => 'API key', 'model' => 'model', 'effort' => 'kedalaman analisa']);

        if ($this->aktif && blank($this->apiKey) && blank(AnalisaBriefService::apiKey())) {
            $this->addError('apiKey', 'Isi API key sebelum mengaktifkan Analisa AI.');

            return;
        }
        if (filled($this->apiKey)) {
            AnalisaBriefService::simpanApiKey($this->apiKey);
            $this->apiKey = '';
        }

        Pengaturan::set('ai.aktif', $this->aktif ? '1' : '0');
        Pengaturan::set('ai.model', $this->model);
        Pengaturan::set('ai.effort', $this->effort);
        AuditLog::catat('ubah_analisa_ai', null, ['aktif' => $this->aktif, 'model' => $this->model, 'effort' => $this->effort]);
        Flux::toast(variant: 'success', text: 'Pengaturan Analisa AI disimpan.');
    }

    public function hapusKey(): void
    {
        AnalisaBriefService::simpanApiKey(null);
        if (blank(AnalisaBriefService::apiKey())) {
            Pengaturan::set('ai.aktif', '0');
            $this->aktif = false;
        }
        AuditLog::catat('hapus_kunci_analisa_ai');
        Flux::toast(text: 'API key tersimpan dihapus.');
    }

    public function uji(AnalisaBriefService $svc): void
    {
        [$ok, $pesan] = $svc->ujiKoneksi();
        Flux::toast(variant: $ok ? 'success' : 'danger', text: $pesan);
    }

    public function with(): array
    {
        $bulan = AnalisaBrief::where('created_at', '>=', today()->startOfMonth())->where('status', 'selesai')->get(['model', 'token_masuk', 'token_keluar']);

        return [
            'sumberKey' => AnalisaBriefService::sumberKey(),
            'siap' => AnalisaBriefService::aktif(),
            'pemakaian' => [
                'jumlah' => $bulan->count(),
                'masuk' => (int) $bulan->sum('token_masuk'),
                'keluar' => (int) $bulan->sum('token_keluar'),
                'biaya' => $bulan->sum(fn ($a) => AnalisaBriefService::biaya($a->model, $a->token_masuk, $a->token_keluar)),
            ],
            'riwayat' => AnalisaBrief::with('peminta')->latest('diminta_at')->limit(12)->get(),
        ];
    }
}; ?>

<div>
    <x-brief.hero kicker="Master data · Super Admin" title="Analisa AI (Claude)" />

    <x-brief.page class="lg:grid lg:grid-cols-3 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <form wire:submit="simpan" class="b-card flex flex-col gap-4">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="b-h2">Anthropic API</h2>
                    <x-brief.status :tone="$siap ? 'green' : 'gray'" data-test="status-ai">{{ $siap ? 'Analisa AI aktif' : 'Analisa AI nonaktif' }}</x-brief.status>
                </div>
                <p class="text-[13px] leading-relaxed text-muted">Dipakai di Dashboard Akuntabilitas → Nilai BRIEF. Tombol <b class="text-ink">Analisa dengan AI</b> pada tiap huruf mengirim data olahan ke Claude, lalu mengisi Kesimpulan, Penyebab utama, dan Upaya pimpinan.</p>

                <div>
                    <label class="b-label" for="apiKey">API key</label>
                    <input id="apiKey" type="password" wire:model="apiKey" class="b-input" autocomplete="off" placeholder="{{ $sumberKey ? '•••••••• (kosongkan bila tidak diganti)' : 'sk-ant-…' }}">
                    <p class="mt-1 text-[11px] text-muted">{{ match ($sumberKey) { 'tersimpan' => 'Key tersimpan terenkripsi di basis data.', 'env' => 'Memakai ANTHROPIC_API_KEY dari .env.', default => 'Buat di platform.claude.com (Claude Console) → API Keys. Tagihan mengikuti akun Anthropic dinas.' } }}</p>
                    @error('apiKey')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>

                <fieldset class="flex flex-col gap-2">
                    <legend class="b-label">Model</legend>
                    @foreach (\App\Services\AnalisaBriefService::MODEL as $id => [$nama, $ket, $in, $out])
                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border p-3 {{ $model === $id ? 'border-navy-700 bg-navy-50' : 'border-line' }}">
                            <input type="radio" wire:model.live="model" value="{{ $id }}" class="size-4 accent-navy-700">
                            <span class="flex min-w-0 flex-1 flex-col"><span class="text-sm font-bold">{{ $nama }}</span><span class="text-xs text-muted">{{ $ket }}</span></span>
                            <span class="shrink-0 text-right text-[11px] text-muted">${{ rtrim(rtrim(number_format($in, 2), '0'), '.') }} / ${{ rtrim(rtrim(number_format($out, 2), '0'), '.') }}<br>per 1 jt token masuk/keluar</span>
                        </label>
                    @endforeach
                    @error('model')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                </fieldset>

                <div>
                    <label class="b-label" for="effort">Kedalaman analisa</label>
                    <select id="effort" wire:model="effort" class="b-input">
                        @foreach (\App\Services\AnalisaBriefService::EFFORT as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach
                    </select>
                    <p class="mt-1 text-[11px] text-muted">Makin dalam, makin cermat tetapi lebih lama (umumnya 20–90 detik) dan lebih banyak token.</p>
                </div>

                <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" wire:model="aktif" class="size-5 accent-green-600"> Aktifkan Analisa AI pada Nilai BRIEF</label>

                <div class="flex flex-wrap gap-2">
                    <button class="b-btn-navy">Simpan</button>
                    @if ($sumberKey)
                        <button type="button" wire:click="uji" wire:loading.attr="disabled" wire:target="uji" class="b-btn-outline">
                            <span wire:loading.remove wire:target="uji">Uji koneksi</span><span wire:loading wire:target="uji">Menguji…</span>
                        </button>
                    @endif
                    @if ($sumberKey === 'tersimpan')
                        <button type="button" wire:click="hapusKey" wire:confirm="Hapus API key tersimpan? Analisa AI berhenti bila tidak ada ANTHROPIC_API_KEY di .env." class="b-btn-outline text-red-700">Hapus key</button>
                    @endif
                </div>
            </form>

            <section class="b-card flex flex-col gap-3">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="b-h2">Riwayat analisa</h2>
                    <span class="text-xs text-muted">12 terakhir</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="b-table min-w-[560px]">
                        <thead><tr><th>Diminta</th><th>Nilai</th><th>Lingkup</th><th>Status</th><th class="text-right">Token</th></tr></thead>
                        <tbody>
                            @forelse ($riwayat as $r)
                                <tr wire:key="ai-{{ $r->id }}">
                                    <td class="text-xs whitespace-nowrap">{{ $r->diminta_at?->format('d/m H.i') }}<div class="text-muted">{{ $r->peminta?->name }}</div></td>
                                    <td class="text-xs"><b>{{ $r->huruf }}</b> · {{ \App\Services\EvaluasiService::NILAI[$r->huruf][0] ?? '' }}<div class="text-muted">minggu {{ $r->minggu?->format('d/m') }}</div></td>
                                    <td class="text-xs">{{ $r->lingkup === 'kantor' ? 'Seluruh kantor' : 'Unit' }}</td>
                                    <td><x-brief.status :tone="['selesai' => 'green', 'gagal' => 'red', 'proses' => 'gold'][$r->status] ?? 'gray'">{{ ucfirst($r->status) }}</x-brief.status>
                                        @if ($r->galat)<div class="mt-1 max-w-xs text-[11px] text-red-700">{{ $r->galat }}</div>@endif</td>
                                    <td class="text-right text-xs whitespace-nowrap">{{ number_format($r->token_masuk + $r->token_keluar, 0, ',', '.') }}<div class="text-muted">{{ $r->model }}</div></td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center text-sm text-muted">Belum ada analisa.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <aside class="flex flex-col gap-3 lg:gap-5">
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Pemakaian bulan ini</h2>
                <div class="grid grid-cols-2 gap-2 text-center">
                    <div class="rounded-xl bg-surface p-3"><div class="text-xl font-extrabold">{{ $pemakaian['jumlah'] }}</div><div class="text-[11px] text-muted">analisa selesai</div></div>
                    <div class="rounded-xl bg-surface p-3"><div class="text-xl font-extrabold">${{ number_format($pemakaian['biaya'], 2) }}</div><div class="text-[11px] text-muted">perkiraan biaya</div></div>
                </div>
                <span class="text-[11px] text-muted">{{ number_format($pemakaian['masuk'], 0, ',', '.') }} token masuk · {{ number_format($pemakaian['keluar'], 0, ',', '.') }} token keluar (termasuk proses berpikir model). Tagihan resmi ada di Claude Console.</span>
            </section>

            <section class="rounded-2xl border border-navy-100 bg-navy-50 p-4 text-xs leading-relaxed text-navy-900">
                <b>Data yang dikirim ke Anthropic</b>
                <p class="mt-1">Hanya angka olahan: skor & komponen nilai, persentase per unit dan per hari, jumlah tugas/laporan/instruksi, serta jam batas. <b>Tidak dikirim:</b> nama pegawai, NIP, nomor WhatsApp, isi laporan atau bukti, dan koordinat lokasi.</p>
            </section>
        </aside>
    </x-brief.page>
</div>
