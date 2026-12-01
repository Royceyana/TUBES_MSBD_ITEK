<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class InactiveUserTest extends TestCase
{
    public function test_akun_nonaktif_dikeluarkan_dari_sesi_yang_berjalan(): void
    {
        $user = User::factory()->role('kasir')->create(['status' => 'inactive']);

        $this->actingAs($user)->get('/kasir/dashboard')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }
}
