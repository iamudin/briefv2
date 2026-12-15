<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Services\OtpWhatsAppService;
use App\Services\WhatsAppService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** Masuk dengan kode OTP yang dikirim ke WhatsApp (alternatif email + kata sandi). */
class LoginWhatsAppController extends Controller
{
    private const ALUR = 'masuk';

    public function __construct(protected OtpWhatsAppService $otp) {}

    /** Langkah 1: masukkan nomor WhatsApp atau NIP. */
    public function create(): View
    {
        return view('pages::auth.otp-whatsapp', ['alur' => self::ALUR, 'tersedia' => WhatsAppService::aktif()]);
    }

    public function kirim(Request $request): RedirectResponse
    {
        $data = $request->validate(['akun' => ['required', 'string', 'max:100']], [], ['akun' => 'nomor WhatsApp atau NIP']);
        if ($galat = $this->otp->kirim($request, $data['akun'], self::ALUR, $request->boolean('remember'))) {
            return back()->withInput($request->only('akun', 'remember'))->withErrors(['akun' => $galat]);
        }

        return redirect()->route('login.whatsapp.kode');
    }

    /** Langkah 2: masukkan kode 6 angka. */
    public function kode(Request $request): View|RedirectResponse
    {
        $menunggu = $this->otp->menunggu($request, self::ALUR);

        return $menunggu ? view('pages::auth.otp-whatsapp-kode', ['alur' => self::ALUR, 'menunggu' => $menunggu]) : redirect()->route('login.whatsapp');
    }

    public function periksa(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']], [], ['code' => 'kode']);
        [$user, $galat, $ingat] = $this->otp->periksa($request, $data['code'], self::ALUR);
        if (! $user) {
            return $this->otp->menunggu($request, self::ALUR)
                ? back()->withErrors(['code' => $galat])
                : redirect()->route('login.whatsapp')->withErrors(['akun' => $galat]);
        }

        // Akun dengan autentikasi dua faktor tetap melewati tantangan 2FA Fortify
        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => $ingat]);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user, $ingat);
        $request->session()->regenerate();
        AuditLog::catat('login_whatsapp', $user);

        return redirect()->intended(config('fortify.home'));
    }

    public function ulang(Request $request): RedirectResponse
    {
        if ($galat = $this->otp->ulang($request, self::ALUR)) {
            return $this->otp->menunggu($request, self::ALUR) ? back()->withErrors(['code' => $galat]) : redirect()->route('login.whatsapp')->withErrors(['akun' => $galat]);
        }

        return redirect()->route('login.whatsapp.kode')->with('status', 'Kode baru sudah dikirim. Kode sebelumnya tidak berlaku lagi.');
    }

    public function batal(Request $request): RedirectResponse
    {
        $this->otp->batal($request, self::ALUR);

        return redirect()->route('login');
    }
}
