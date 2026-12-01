<?php

namespace Tests\Feature;

use App\Http\Middleware\RoleDatabaseConnection;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class RoleDatabaseConnectionTest extends TestCase
{
    private function jalankan(?string $peran): array
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $peran === null ? null : new User(['role' => $peran]));
        $dipakai = null;

        (new RoleDatabaseConnection)->handle($request, function () use (&$dipakai) {
            $dipakai = config('database.default');

            return new Response;
        });

        return [$dipakai, config('database.default')];
    }

    private const PEMETAAN = [
        'admin' => 'pgsql_peran_admin',
        'kasir' => 'pgsql_peran_kasir',
        'dapur' => 'pgsql_peran_dapur',
        'waitress' => 'pgsql_peran_waitress',
        'owner' => 'pgsql_peran_owner',
    ];

    public function test_tanpa_pemetaan_tetap_memakai_koneksi_dasar(): void
    {
        config(['database.role_connections' => [], 'database.default' => 'pgsql']);

        [$dipakai, $sesudah] = $this->jalankan('kasir');

        $this->assertSame('pgsql', $dipakai);
        $this->assertSame('pgsql', $sesudah);
    }

    public function test_setiap_peran_memakai_koneksi_miliknya_lalu_dikembalikan(): void
    {
        config(['database.role_connections' => self::PEMETAAN, 'database.default' => 'pgsql']);

        foreach (['admin', 'kasir', 'dapur', 'waitress', 'owner'] as $peran) {
            [$dipakai, $sesudah] = $this->jalankan($peran);

            $this->assertSame('pgsql_peran_'.$peran, $dipakai);
            $this->assertSame('pgsql', $sesudah);
        }
    }

    public function test_tamu_dan_peran_tak_dikenal_memakai_koneksi_dasar(): void
    {
        config(['database.role_connections' => self::PEMETAAN, 'database.default' => 'pgsql']);

        $this->assertSame('pgsql', $this->jalankan(null)[0]);
        $this->assertSame('pgsql', $this->jalankan('tidak_ada')[0]);
    }
}
