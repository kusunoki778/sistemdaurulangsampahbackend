<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Lupa password: Render memblokir port SMTP keluar, jadi email harus dikirim
 * lewat API Brevo (HTTPS). Tes ini memastikan jalur itu yang dipakai.
 */
class LupaPasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_kode_reset_dikirim_lewat_api_brevo(): void
    {
        config([
            'mail.brevo.api_key' => 'xkeysib-uji',
            'mail.from.address' => 'livora@contoh.com',
            'mail.from.name' => 'Livora',
        ]);

        Http::fake([
            '*api.brevo.com*' => Http::response(['messageId' => '<uji@brevo>']),
        ]);

        $user = User::factory()->create(['email' => 'member@contoh.com']);

        $response = $this->postJson('/api/auth/forgot-password', ['email' => 'member@contoh.com']);

        $response->assertOk();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api.brevo.com/v3/smtp/email')
                && $request['sender']['email'] === 'livora@contoh.com'
                && $request['to'][0]['email'] === 'member@contoh.com'
                && str_contains((string) $request['htmlContent'], 'Kode Atur Ulang Password');
        });

        // Kode tersimpan sebagai hash untuk email itu.
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_brevo_gagal_menghapus_kode_dan_memberi_error(): void
    {
        config(['mail.brevo.api_key' => 'xkeysib-uji']);

        Http::fake([
            '*api.brevo.com*' => Http::response(['message' => 'unauthorized'], 401),
        ]);

        User::factory()->create(['email' => 'member2@contoh.com']);

        $response = $this->postJson('/api/auth/forgot-password', ['email' => 'member2@contoh.com']);

        $response->assertStatus(500);
        $this->assertSame(
            0,
            DB::table('password_reset_tokens')->where('email', 'member2@contoh.com')->count(),
        );
    }
}
