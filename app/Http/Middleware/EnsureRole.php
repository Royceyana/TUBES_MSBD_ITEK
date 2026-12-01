<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Membatasi rute berdasarkan kolom users.role (admin | kasir | dapur | owner | waitress)
 * dan mengeluarkan akun yang sudah tidak aktif (users.status).
 * Pemakaian: ->middleware('role:kasir') atau 'role:admin,owner'.
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->guest(route('login'));
        }

        // Akun yang dinonaktifkan admin langsung dikeluarkan, tidak menunggu sesinya habis.
        if ($user->status !== 'active') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')
                ->withErrors(['email' => 'Akun ini dinonaktifkan. Hubungi admin.']);
        }

        if (! in_array($user->role, $roles, true)) {
            abort(403, 'Akun Anda tidak punya akses ke halaman ini.');
        }

        return $next($request);
    }
}
