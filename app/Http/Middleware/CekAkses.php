<?php

namespace App\Http\Middleware;

use App\Support\Akses;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CekAkses
{
    public function handle(Request $request, Closure $next, string ...$kemampuan): Response
    {
        foreach ($kemampuan as $k) {
            if (Akses::boleh($k)) {
                return $next($request);
            }
        }
        abort(403, 'Menu ini tidak tersedia untuk jabatan Anda.');
    }
}
