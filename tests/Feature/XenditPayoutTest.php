<?php

namespace Tests\Feature;

use App\Models\PermintaanReward;
use App\Models\User;
use App\Models\Wallet;
use App\Services\RewardClaimService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Payout koin -> saldo e-wallet via Xendit Payouts v3.
 * Kunci uji disetel lewat config; HTTP dibungkus Http::fake supaya tidak
 * memanggil API nyata. Webhook memakai x-callback-token.
 */
class XenditPayoutTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'xnd_development_uji';

    private const CALLBACK = 'token-callback-uji';

    private function buatUser(float $saldo = 2000): User
    {
        $user = User::factory()->create(['role' => 'user']);

        Wallet::create([
            'user_id' => $user->id,
            'saldo_koin' => $saldo,
            'koin_ditahan' => 0,
            'total_koin_diperoleh' => $saldo,
            'total_sampah_kg' => 0,
        ]);

        return $user;
    }

    private function buatPermintaan(User $user): PermintaanReward
    {
        return app(RewardClaimService::class)->konversiSaldo(
            $user,
            2000,
            'dana',
            '081234567890',
            'Budi Uji',
        );
    }

    private function denganKunci(): void
    {
        config([
            'services.xendit.secret_key' => self::SECRET,
            'services.xendit.callback_token' => self::CALLBACK,
        ]);
    }

    private function payloadPayout(string $status = 'ACCEPTED'): array
    {
        return [
            'payout_id' => 'po-123',
            'reference_id' => 'LIVORA-PO-1-abcd1234',
            'status' => $status,
        ];
    }

    public function test_membuat_payout_dan_menyimpan_data_xendit(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);

        Http::fake([
            'api.xendit.co/v3/payouts' => Http::response($this->payloadPayout(), 200),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'DANA',
                'nomor' => '081234567890',
                'nama_pemilik' => 'Budi Uji',
            ])
            ->assertOk()
            ->assertJsonPath('data.payout_id', 'po-123')
            ->assertJsonPath('data.status_xendit', 'ACCEPTED')
            ->assertJsonPath('data.nilai_rupiah', 200000);

        $permintaan->refresh();
        $this->assertSame('po-123', $permintaan->xendit_payout_id);
        $this->assertSame('DANA', $permintaan->xendit_channel_code);
        $this->assertSame('ACCEPTED', $permintaan->xendit_status);
        $this->assertSame('081234567890', $permintaan->nomor_tujuan_digital);
        // Payout sudah dipegang Xendit, batas waktu kupon tidak berlaku lagi.
        $this->assertNull($permintaan->expires_at);
        // Koin tetap di HOLD sampai payout SUCCEEDED.
        $this->assertEquals(2000.0, (float) $user->wallet->koin_ditahan);
        $this->assertEquals(2000.0, (float) $user->wallet->saldo_koin);

        Http::assertSent(fn ($request) => $request->url() === 'https://api.xendit.co/v3/payouts'
            && $request->header('idempotency-key')[0] === $permintaan->xendit_reference_id
            && $request->header('api-version')[0] === '2025-09-01'
            && $request->data()['payout_details']['source_amount'] === 200000);
    }

    public function test_channel_tidak_dikenal_ditolak(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'PAYPAL',
                'nomor' => '081234567890',
                'nama_pemilik' => 'Budi Uji',
            ])
            ->assertStatus(422)
            ->assertSee('Channel payout tidak dikenal');

        $permintaan->refresh();
        $this->assertNull($permintaan->xendit_payout_id);
    }

    public function test_nomor_e_wallet_tidak_valid_ditolak(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'DANA',
                'nomor' => '62812345',
                'nama_pemilik' => 'Budi Uji',
            ])
            ->assertStatus(422)
            ->assertSee('Nomor e-wallet tidak valid');
    }

    public function test_cek_status_succeeded_memotong_koin_dan_idempoten(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);
        $permintaan->update(['xendit_payout_id' => 'po-123']);

        Http::fake([
            'api.xendit.co/v3/payouts/po-123' => Http::response($this->payloadPayout('SUCCEEDED'), 200),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-cek")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.sisa_koin', 0)
            ->assertJsonPath('data.saldo_rupiah', 200000);

        $wallet = $user->wallet->fresh();
        $this->assertEquals(0.0, (float) $wallet->koin_ditahan);
        $this->assertEquals(0.0, (float) $wallet->saldo_koin);
        $this->assertEquals(200000.0, (float) $wallet->saldo_rupiah);
        $this->assertSame('SUCCEEDED', $permintaan->fresh()->xendit_status);
        $this->assertSame('selesai', $permintaan->fresh()->status);

        // Polling ulang tidak memotong koin dua kali.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-cek")
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertEquals(0.0, (float) $user->wallet->fresh()->saldo_koin);
        $this->assertEquals(200000.0, (float) $user->wallet->fresh()->saldo_rupiah);
    }

    public function test_status_gagal_mengembalikan_koin_hold(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);
        $permintaan->update(['xendit_payout_id' => 'po-123']);

        Http::fake([
            'api.xendit.co/v3/payouts/po-123' => Http::response($this->payloadPayout('FAILED'), 200),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-cek")
            ->assertStatus(422);

        $wallet = $user->wallet->fresh();
        $this->assertEquals(0.0, (float) $wallet->koin_ditahan);
        $this->assertEquals(2000.0, (float) $wallet->saldo_koin);
        $this->assertEquals(0.0, (float) $wallet->saldo_rupiah);
        $this->assertSame('dibatalkan', $permintaan->fresh()->status);
    }

    public function test_webhook_token_salah_ditolak(): void
    {
        $this->denganKunci();

        $this->postJson('/api/xendit/webhook', [
            'event' => 'v3_payout.succeeded',
            'data' => $this->payloadPayout('SUCCEEDED'),
        ], ['x-callback-token' => 'salah'])
            ->assertStatus(401);
    }

    public function test_webhook_tanpa_payout_id_diabaikan(): void
    {
        $this->denganKunci();

        // Event lain yang tidak membawa payout_id tidak boleh membuat
        // Xendit retry tanpa akhir.
        $this->postJson('/api/xendit/webhook', [
            'event' => 'invoice.paid',
            'data' => [],
        ], ['x-callback-token' => self::CALLBACK])
            ->assertNoContent();
    }

    public function test_webhook_payout_tidak_dikenal_diabaikan(): void
    {
        $this->denganKunci();

        // Event uji dari dashboard memakai payout yang tidak ada di database.
        // Harus dibalas 204 supaya tombol Tes dan simpan tidak gagal.
        $this->postJson('/api/xendit/webhook', [
            'event' => 'v3_payout.succeeded',
            'data' => [
                'payout_id' => 'po-tidak-ada',
                'status' => 'SUCCEEDED',
            ],
        ], ['x-callback-token' => self::CALLBACK])
            ->assertNoContent();
    }

    public function test_webhook_payload_datar_status_completed_diproses(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);
        $permintaan->update(['xendit_payout_id' => 'po-123']);

        // Format lama mengirim field di root, memakai id dan COMPLETED.
        $this->postJson('/api/xendit/webhook', [
            'event' => 'payout.completed',
            'id' => 'po-123',
            'status' => 'COMPLETED',
        ], ['x-callback-token' => self::CALLBACK])
            ->assertNoContent();

        $this->assertSame('selesai', $permintaan->fresh()->status);
        $this->assertEquals(0.0, (float) $user->wallet->fresh()->koin_ditahan);
        $this->assertEquals(200000.0, (float) $user->wallet->fresh()->saldo_rupiah);
    }

    public function test_webhook_succeeded_menyelesaikan_payout(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);
        $permintaan->update(['xendit_payout_id' => 'po-123']);

        $this->postJson('/api/xendit/webhook', [
            'event' => 'v3_payout.succeeded',
            'data' => $this->payloadPayout('SUCCEEDED'),
        ], ['x-callback-token' => self::CALLBACK])
            ->assertNoContent();

        $this->assertSame('selesai', $permintaan->fresh()->status);
        $this->assertEquals(0.0, (float) $user->wallet->fresh()->koin_ditahan);
        $this->assertEquals(200000.0, (float) $user->wallet->fresh()->saldo_rupiah);

        // Webhook ulang (Xendit retry) tidak beri efek ganda.
        $this->postJson('/api/xendit/webhook', [
            'event' => 'v3_payout.succeeded',
            'data' => $this->payloadPayout('SUCCEEDED'),
        ], ['x-callback-token' => self::CALLBACK])
            ->assertNoContent();

        $this->assertEquals(200000.0, (float) $user->wallet->fresh()->saldo_rupiah);
    }

    public function test_payout_sukses_setelah_kupon_kedaluwarsa_tetap_menyelesaikan(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);
        $permintaan->update([
            'xendit_payout_id' => 'po-123',
            'expires_at' => now()->subMinute(),
        ]);

        // Dana sudah dikirim Xendit. Kupon yang lewat tanggal tidak boleh
        // membatalkan hold, karena itu sama dengan membayar dua kali.
        $this->postJson('/api/xendit/webhook', [
            'event' => 'v3_payout.succeeded',
            'data' => $this->payloadPayout('SUCCEEDED'),
        ], ['x-callback-token' => self::CALLBACK])
            ->assertNoContent();

        $segar = $permintaan->fresh();
        $this->assertSame('selesai', $segar->status);
        $this->assertEquals(0.0, (float) $user->wallet->fresh()->koin_ditahan);
        $this->assertEquals(0.0, (float) $user->wallet->fresh()->saldo_koin);
        $this->assertEquals(200000.0, (float) $user->wallet->fresh()->saldo_rupiah);
    }

    public function test_kunci_idempotensi_unik_dan_disimpan_sebelum_request(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);

        $refSaatRequest = null;
        $headerSaatRequest = null;

        Http::fake(function ($request) use (&$refSaatRequest, &$headerSaatRequest, $permintaan) {
            $refSaatRequest = PermintaanReward::find($permintaan->id)?->xendit_reference_id;
            $headerSaatRequest = $request->header('idempotency-key')[0] ?? null;

            return Http::response($this->payloadPayout(), 200);
        });

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'DANA',
                'nomor' => '081234567890',
                'nama_pemilik' => 'Budi Uji',
            ])
            ->assertOk();

        $referensi = $permintaan->fresh()->xendit_reference_id;

        $this->assertNotNull($referensi);
        $this->assertMatchesRegularExpression('/^LIVORA-PO-\d+-[0-9A-Z]{26}$/', $referensi);
        // Kunci sudah ada di database saat request dikirim.
        $this->assertSame($referensi, $refSaatRequest);
        $this->assertSame($referensi, $headerSaatRequest);
        // Bukan lagi turunan MD5 dari ID, jadi ID yang dipakai ulang aman.
        $this->assertStringNotContainsString(substr(md5($permintaan->id.'xendit'), 0, 8), $referensi);
    }

    public function test_retry_setelah_gagal_server_memakai_kunci_yang_sama(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);

        $kunci = [];
        Http::fake(function ($request) use (&$kunci) {
            $kunci[] = $request->header('idempotency-key')[0] ?? null;

            return count($kunci) === 1
                ? Http::response(['message' => 'upstream timeout'], 500)
                : Http::response($this->payloadPayout(), 200);
        });

        $kirim = fn () => $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'DANA',
                'nomor' => '081234567890',
                'nama_pemilik' => 'Budi Uji',
            ]);

        $kirim()->assertStatus(422);

        $referensi = $permintaan->fresh()->xendit_reference_id;
        $this->assertNotNull($referensi);

        $kirim()->assertOk();

        $this->assertCount(2, $kunci);
        $this->assertSame($referensi, $kunci[0]);
        $this->assertSame($referensi, $kunci[1]);
    }

    public function test_tujuan_berbeda_dengan_kunci_sama_ditolak(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);

        $kunci = [];
        Http::fake(function ($request) use (&$kunci) {
            $kunci[] = $request->header('idempotency-key')[0] ?? null;

            return count($kunci) === 1
                ? Http::response(['message' => 'upstream timeout'], 500)
                : Http::response($this->payloadPayout(), 200);
        });

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'DANA',
                'nomor' => '081234567890',
                'nama_pemilik' => 'Budi Uji',
            ])
            ->assertStatus(422);

        // Nomor tujuan diubah, kunci lama tidak boleh dipakai lagi.
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'DANA',
                'nomor' => '081298765432',
                'nama_pemilik' => 'Budi Uji',
            ])
            ->assertStatus(422)
            ->assertSee('Tujuan pencairan berbeda dari percobaan sebelumnya');

        $this->assertCount(1, $kunci);
    }

    public function test_konflik_idempotensi_dari_xendit_memberi_pesan_jelas(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);

        Http::fake([
            'api.xendit.co/v3/payouts' => Http::response([
                'error_code' => 'IDEMPOTENCY_KEY_ALREADY_USED',
                'message' => 'A payment record already exists with the same '
                    .'idempotency key but different request params.',
            ], 409),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'DANA',
                'nomor' => '081234567890',
                'nama_pemilik' => 'Budi Uji',
            ])
            ->assertStatus(422)
            ->assertSee('Hubungi admin Livora')
            ->assertDontSee('different request params');

        // Kunci tetap disimpan supaya admin bisa menelusuri transaksinya.
        $segar = $permintaan->fresh();
        $this->assertNotNull($segar->xendit_reference_id);
        $this->assertSame(409, $segar->xendit_payload['error_terakhir']['status']);
    }

    public function test_percobaan_baru_setelah_payout_gagal_memakai_kunci_baru(): void
    {
        $this->denganKunci();
        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);
        $permintaan->update([
            'xendit_payout_id' => 'po-lama',
            'xendit_status' => 'FAILED',
            'xendit_reference_id' => 'LIVORA-PO-1-kuncilama',
        ]);

        $kunci = [];
        Http::fake(function ($request) use (&$kunci) {
            $kunci[] = $request->header('idempotency-key')[0] ?? null;

            return Http::response($this->payloadPayout('ACCEPTED'), 200);
        });

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'DANA',
                'nomor' => '081234567890',
                'nama_pemilik' => 'Budi Uji',
            ])
            ->assertOk();

        $this->assertNotSame('LIVORA-PO-1-kuncilama', $kunci[0]);
        $this->assertSame($permintaan->fresh()->xendit_reference_id, $kunci[0]);
    }

    public function test_source_of_fund_dan_purpose_code_di_trim(): void
    {
        $this->denganKunci();
        config([
            'services.xendit.source_of_fund' => 'BUSINESS_REVENUE ',
            'services.xendit.purpose_code' => 'OTHER ',
        ]);

        $user = $this->buatUser();
        $permintaan = $this->buatPermintaan($user);

        $terkirim = null;
        Http::fake(function ($request) use (&$terkirim) {
            $terkirim = $request->data();

            return Http::response($this->payloadPayout(), 200);
        });

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/permintaan-reward/{$permintaan->id}/xendit-payout", [
                'channel' => 'DANA',
                'nomor' => '081234567890',
                'nama_pemilik' => 'Budi Uji',
            ])
            ->assertOk();

        $this->assertSame('BUSINESS_REVENUE', $terkirim['source_of_fund']);
        $this->assertSame('OTHER', $terkirim['purpose_code']);
    }
}
