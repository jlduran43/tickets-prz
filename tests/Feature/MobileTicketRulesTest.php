<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Venta;
use App\Services\TicketOfflineSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use ReflectionProperty;
use Tests\TestCase;

class MobileTicketRulesTest extends TestCase
{
    use RefreshDatabase;

    private TicketOfflineSigner $signer;
    private string $privatePath;
    private string $publicPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->privatePath = tempnam(sys_get_temp_dir(), 'prz-ticket-private-');
        $this->publicPath = tempnam(sys_get_temp_dir(), 'prz-ticket-public-');
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        file_put_contents($this->privatePath, $pem);
        file_put_contents($this->publicPath, openssl_pkey_get_details($key)['key']);

        $this->signer = new TicketOfflineSigner;
        (new ReflectionProperty(TicketOfflineSigner::class, 'privateKeyPath'))->setValue($this->signer, $this->privatePath);
        (new ReflectionProperty(TicketOfflineSigner::class, 'publicKeyPath'))->setValue($this->signer, $this->publicPath);
        $this->instance(TicketOfflineSigner::class, $this->signer);

        $user = User::factory()->create(['rol' => 'CONTROL']);
        $device = (string) Str::uuid();
        $token = $user->createToken('android-control:'.$device, ['control:access'])->plainTextToken;
        $this->withToken($token)->withHeader('X-Device-Id', $device);
    }

    protected function tearDown(): void
    {
        foreach ([$this->privatePath, $this->publicPath] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    private function sale(Carbon $paid): Venta
    {
        return Venta::create([
            'folio' => 'TEST-'.Str::upper(Str::random(12)),
            'estado' => 'PAGADA',
            'medio_pago' => 'WEBPAY',
            'fecha' => $paid->toDateString(),
            'subtotal' => 1000,
            'total' => 1000,
            'cantidad_personas' => 2,
            'token_ticket' => (string) Str::uuid(),
            'pagada_at' => $paid,
        ]);
    }

    private function scan(string $qr): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/control/tickets/validar', [
            'scan_uuid' => (string) Str::uuid(),
            'signed_qr' => $qr,
        ]);
    }

    public function test_real_signed_ticket_is_valid_at_exact_three_month_boundary(): void
    {
        $paid = Carbon::parse('2026-01-31 12:00:00');
        $this->travelTo(Carbon::parse('2026-04-30 12:00:00'));
        $sale = $this->sale($paid);

        $this->scan($this->signer->generarQrFirmado($sale))
            ->assertOk()->assertJsonPath('estado', 'VALIDO')->assertJsonPath('personas', 2);

        $this->assertNotNull($sale->fresh()->validada_at);
    }

    public function test_real_signed_ticket_expires_after_three_calendar_months(): void
    {
        $paid = Carbon::parse('2026-01-31 12:00:00');
        $this->travelTo(Carbon::parse('2026-04-30 12:00:01'));
        $sale = $this->sale($paid);

        $this->scan($this->signer->generarQrFirmado($sale))
            ->assertUnprocessable()->assertJsonPath('estado', 'VENCIDO');

        $this->assertNull($sale->fresh()->validada_at);
    }

    public function test_altered_signature_and_unrelated_qr_never_register_ingress(): void
    {
        $sale = $this->sale(now()->subDay());
        $parts = explode('.', $this->signer->generarQrFirmado($sale));
        $parts[2][0] = $parts[2][0] === 'A' ? 'B' : 'A';

        $this->scan(implode('.', $parts))
            ->assertUnprocessable()->assertJsonPath('estado', 'FIRMA_INVALIDA');
        $this->scan('https://example.test/')
            ->assertUnprocessable()->assertJsonPath('estado', 'FIRMA_INVALIDA');

        $this->assertNull($sale->fresh()->validada_at);
    }

    public function test_signed_ticket_requires_same_paid_sale_and_dates(): void
    {
        $sale = $this->sale(now()->subDay());
        $qr = $this->signer->generarQrFirmado($sale);
        $sale->update(['estado' => 'PENDIENTE']);
        $this->scan($qr)->assertUnprocessable()->assertJsonPath('estado', 'INVALIDO');

        $sale->update(['estado' => 'PAGADA', 'pagada_at' => now()->subDays(2)]);
        $this->scan($qr)->assertUnprocessable()->assertJsonPath('estado', 'DATOS_INVALIDOS');

        $sale->update(['token_ticket' => (string) Str::uuid()]);
        $this->scan($qr)->assertUnprocessable()->assertJsonPath('estado', 'INVALIDO');

        $this->assertNull($sale->fresh()->validada_at);
    }
}
