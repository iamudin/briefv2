<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\OtpWhatsAppService;
use App\Services\WhatsAppService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Lupa kata sandi lewat WhatsApp: kode OTP ke nomor terdaftar → kata sandi baru.
 * Setelah diganti, semua sesi lain akun itu dan token "ingat saya" dicabut.
 */
class LupaSandiWhatsAppController extends Controller
{
    private const ALUR = 'sandi';

    /** Sesi berisi akun yang sudah lolos kode dan boleh mengganti kata sandi. */
    private const SESI_GANTI = 'otp_wa.sandi_lolos';

    private const MENIT_GANTI = 10;

    public function __construct(protected OtpWhatsAppService $otp) {}

    public function create(): View
    {
        return view('pages::auth.otp-whatsapp', ['alur' => self::ALUR, 'tersedia' => WhatsAppService::aktif()]);
    }

    public function kirim(Request $request): RedirectResponse
    {
        $data = $request->validate(['akun' => ['required', 'string', 'max:100']], [], ['akun' => 'nomor WhatsApp atau NIP']);
        if ($galat = $this->otp->kirim($request, $data['akun'], self::ALUR)) {
            return back()->withInput($request->only('akun'))->withErrors(['akun' => $galat]);
        }
        $request->session()->forget(self::SESI_GANTI);

        return redirect()->route('password.whatsapp.kode');
    }

    public function kode(Request $request): View|RedirectResponse
    {
        $menunggu = $this->otp->menunggu($request, self::ALUR);

        return $menunggu ? view('pages::auth.otp-whatsapp-kode', ['alur' => self::ALUR, 'menunggu' => $menunggu]) : redirect()->route('password.whatsapp');
    }

    public function periksa(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']], [], ['code' => 'kode']);
        [$user, $galat] = $this->otp->periksa($request, $data['code'], self::ALUR);
        if (! $user) {
            return $this->otp->menunggu($request, self::ALUR)
                ? back()->withErrors(['code' => $galat])
                : redirect()->route('password.whatsapp')->withErrors(['akun' => $galat]);
        }
        $request->session()->put(self::SESI_GANTI, ['user_id' => $user->id, 'sampai' => now()->addMinutes(self::MENIT_GANTI)->getTimestamp()]);

        return redirect()->route('password.whatsapp.sandi');
    }

    public function ulang(Request $request): RedirectResponse
    {
        if ($galat = $this->otp->ulang($request, self::ALUR)) {
            return $this->otp->menunggu($request, self::ALUR) ? back()->withErrors(['code' => $galat]) : redirect()->route('password.whatsapp')->withErrors(['akun' => $galat]);
        }

        return redirect()->route('password.whatsapp.kode')->with('status', 'Kode baru sudah dikirim. Kode sebelumnya tidak berlaku lagi.');
    }

    public function batal(Request $request): RedirectResponse
    {
        $this->otp->batal($request, self::ALUR);
        $request->session()->forget(self::SESI_GANTI);

        return redirect()->route('login');
    }

    /** Langkah 3: kata sandi baru. */
    public function sandi(Request $request): View|RedirectResponse
    {
        $user = $this->akunLolos($request);

        return $user ? view('pages::auth.otp-whatsapp-sandi', ['nama' => $user->name]) : redirect()->route('password.whatsapp')->withErrors(['akun' => 'Sesi atur ulang sudah habis. Minta kode baru.']);
    }

    public function simpan(Request $request, ResetUserPassword $reset): RedirectResponse
    {
        $user = $this->akunLolos($request);
        if (! $user) {
            return redirect()->route('password.whatsapp')->withErrors(['akun' => 'Sesi atur ulang sudah habis. Minta kode baru.']);
        }
        $reset->reset($user, $request->only('password', 'password_confirmation'));

        // Cabut sesi lain & "ingat saya" agar perangkat yang mungkin disalahgunakan ikut keluar
        $user->setRememberToken(Str::random(60));
        $user->save();
        $tabelSesi = config('session.table', 'sessions');
        if (Schema::hasTable($tabelSesi)) {
            DB::table($tabelSesi)->where('user_id', $user->id)->delete();
        }
        $request->session()->forget(self::SESI_GANTI);
        event(new PasswordReset($user));
        AuditLog::catat('reset_sandi_whatsapp', $user);

        return redirect()->route('login')->with('status', 'Kata sandi berhasil diganti. Silakan masuk dengan kata sandi baru.');
    }

    private function akunLolos(Request $request): ?User
    {
        $d = $request->session()->get(self::SESI_GANTI);
        if (! $d || now()->getTimestamp() > $d['sampai']) {
            $request->session()->forget(self::SESI_GANTI);

            return null;
        }

        return User::where('id', $d['user_id'])->where('aktif', true)->first();
    }
}
