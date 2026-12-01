<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

/**
 * Koneksi database per peran.
 *
 * Setelah pengguna terautentikasi, koneksi database default diganti ke koneksi milik perannya
 * (config('database.role_connections'), mis. kasir -> pgsql_peran_kasir) selama request berjalan,
 * lalu dikembalikan. Dengan begitu setiap peran terhubung ke PostgreSQL memakai akun sendiri
 * (staff_kasir, staff_chef, dst.) dan hak aksesnya ditentukan database, bukan hanya aplikasi.
 *
 * Tamu, proses login, dan pengguna yang perannya tidak ada di daftar tetap memakai koneksi dasar
 * (akun aplikasi). Nama koneksi diambil dari daftar tetap di config, bukan dari input pengguna.
 * Middleware ini harus berjalan sebelum SetDatabaseUser supaya app.user_id dicatat di koneksi peran.
 */
class RoleDatabaseConnection
{
    public function handle(Request $request, Closure $next): Response
    {
        $connection = $this->connectionFor($request->user()?->role);
        if ($connection === null) {
            return $next($request);
        }

        $previous = Config::get('database.default');
        Config::set('database.default', $connection);

        try {
            return $next($request);
        } finally {
            Config::set('database.default', $previous);
        }
    }

    private function connectionFor(?string $appRole): ?string
    {
        if ($appRole === null) {
            return null;
        }

        return config('database.role_connections', [])[$appRole] ?? null;
    }
}
