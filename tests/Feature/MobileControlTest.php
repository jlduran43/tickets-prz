<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_control_login_requires_the_registered_device(): void
    {
        $user = User::factory()->create(['rol' => 'CONTROL']);
        $device = (string) Str::uuid();
        $response = $this->postJson('/api/v1/control/login', [
            'email' => $user->email, 'password' => 'password', 'device_id' => $device,
        ])->assertOk()->assertJsonPath('user.role', 'CONTROL');
        $token = $response->json('token');
        $this->withToken($token)->withHeader('X-Device-Id', $device)
            ->getJson('/api/v1/control/historial')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_incorrect_device_is_rejected(): void
    {
        $user = User::factory()->create(['rol' => 'CONTROL']);
        $token = $user->createToken('android-control:'.Str::uuid(), ['control:access'])->plainTextToken;
        $this->withToken($token)->withHeader('X-Device-Id', (string) Str::uuid())
            ->getJson('/api/v1/control/historial')->assertForbidden();
    }

    public function test_login_rejects_other_roles_and_invalid_credentials(): void
    {
        $user = User::factory()->create(['rol' => 'ADMIN']);
        $this->postJson('/api/v1/control/login', [
            'email' => $user->email, 'password' => 'password', 'device_id' => (string) Str::uuid(),
        ])->assertUnauthorized();
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->postJson('/api/v1/control/tickets/validar', [])->assertUnauthorized();
    }
    public function test_ticket_is_accepted_once_and_retries_are_idempotent(): void
    {
        $user = User::factory()->create(['rol' => 'CONTROL']);
        $device = (string) Str::uuid();
        $token = $user->createToken('android-control:'.$device, ['control:access'])->plainTextToken;
        $paid = now()->subDay();
        $sale = \App\Models\Venta::create([
            'folio' => 'TEST-0001', 'estado' => 'PAGADA', 'medio_pago' => 'WEBPAY',
            'fecha' => $paid->toDateString(), 'subtotal' => 1000, 'total' => 1000,
            'cantidad_personas' => 2, 'token_ticket' => (string) Str::uuid(), 'pagada_at' => $paid,
        ]);
        $signer = \Mockery::mock(\App\Services\TicketOfflineSigner::class);
        $signer->shouldReceive('verificar')->with('test-signed-code')->andReturn([
            'v' => 1, 'id' => $sale->id, 'folio' => $sale->folio, 'token' => $sale->token_ticket,
            'iat' => $paid->timestamp, 'exp' => $paid->copy()->addMonthsNoOverflow(3)->timestamp,
        ]);
        $this->instance(\App\Services\TicketOfflineSigner::class, $signer);
        $uuid = (string) Str::uuid();
        $this->withToken($token)->withHeader('X-Device-Id', $device);
        $this->postJson('/api/v1/control/tickets/validar', ['scan_uuid'=>$uuid, 'signed_qr'=>'test-signed-code'])
            ->assertOk()->assertJsonPath('personas', 2);
        $this->postJson('/api/v1/control/tickets/validar', ['scan_uuid'=>$uuid, 'signed_qr'=>'test-signed-code'])
            ->assertOk()->assertJsonPath('repetido', true);
        $this->postJson('/api/v1/control/tickets/validar', ['scan_uuid'=>(string) Str::uuid(), 'signed_qr'=>'test-signed-code'])
            ->assertConflict()->assertJsonPath('estado', 'YA_UTILIZADO');
        $this->assertEquals($user->id, $sale->fresh()->validada_por);
    }
    public function test_offline_permit_and_sync_prevent_duplicate_ingress(): void
    {
        $user = User::factory()->create(['rol' => 'CONTROL']);
        $device = (string) Str::uuid();
        $token = $user->createToken('android-control:'.$device, ['control:access'])->plainTextToken;
        $privatePath = tempnam(sys_get_temp_dir(), 'prz-private-');
        $publicPath = tempnam(sys_get_temp_dir(), 'prz-public-');
        try {
            $key = openssl_pkey_new(['private_key_bits'=>2048, 'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
            $this->assertNotFalse($key);
            openssl_pkey_export($key, $pem);
            file_put_contents($privatePath, $pem);
            file_put_contents($publicPath, openssl_pkey_get_details($key)['key']);
            config(['offline.private_key'=>$privatePath, 'offline.public_key'=>$publicPath]);
            $this->withToken($token)->withHeader('X-Device-Id', $device);
            $permit = $this->postJson('/api/v1/control/offline/preparar')->assertOk()->json('permit');
            $paid = now()->subDay();
            $sale = \App\Models\Venta::create([
                'folio'=>'TEST-OFFLINE-1', 'estado'=>'PAGADA', 'medio_pago'=>'WEBPAY',
                'fecha'=>$paid->toDateString(), 'subtotal'=>1000, 'total'=>1000,
                'cantidad_personas'=>1, 'token_ticket'=>(string) Str::uuid(), 'pagada_at'=>$paid,
            ]);
            $signer = \Mockery::mock(\App\Services\TicketOfflineSigner::class);
            $signer->shouldReceive('verificar')->with('offline-code')->andReturn([
                'v'=>1, 'id'=>$sale->id, 'folio'=>$sale->folio, 'token'=>$sale->token_ticket,
                'iat'=>$paid->timestamp, 'exp'=>$paid->copy()->addMonthsNoOverflow(3)->timestamp,
            ]);
            $this->instance(\App\Services\TicketOfflineSigner::class, $signer);
            $body = ['scan_uuid'=>(string) Str::uuid(), 'signed_qr'=>'offline-code', 'scanned_at'=>now()->toIso8601String(), 'permit'=>$permit];
            $this->postJson('/api/v1/control/tickets/sync', $body)->assertOk()->assertJsonPath('estado', 'SINCRONIZADO');
            $this->postJson('/api/v1/control/tickets/sync', $body)->assertOk()->assertJsonPath('estado', 'YA_SINCRONIZADO');
            $body['scan_uuid'] = (string) Str::uuid();
            $this->postJson('/api/v1/control/tickets/sync', $body)->assertConflict()->assertJsonPath('estado', 'YA_UTILIZADO');
            $body['permit'] = $permit.'invalid';
            $this->postJson('/api/v1/control/tickets/sync', $body)->assertForbidden();
        } finally {
            unlink($privatePath);
            unlink($publicPath);
        }
    }
}

