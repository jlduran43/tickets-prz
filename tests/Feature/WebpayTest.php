<?php

namespace Tests\Feature;

use App\Mail\TicketCompradoMail;
use App\Models\User;
use App\Models\Venta;
use App\Services\WebpayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
use Transbank\Webpay\WebpayPlus\Responses\TransactionCommitResponse;
use Transbank\Webpay\WebpayPlus\Responses\TransactionCreateResponse;
use Transbank\Webpay\WebpayPlus\Responses\TransactionStatusResponse;
use Transbank\Webpay\WebpayPlus\Transaction;

class WebpayTest extends TestCase
{
    use RefreshDatabase;

    public function test_consulta_un_intento_pendiente_antes_de_crear_otro(): void
    {
        $venta = $this->ventaPendiente();
        $webpay = $this->mock(Transaction::class);
        $this->mock(WebpayService::class)->shouldReceive('transaction')->andReturn($webpay);
        $webpay->shouldReceive('status')->with('token-original')->once()->andReturn(
            $this->estadoWebpay('INITIALIZED'),
        );
        $webpay->shouldNotReceive('create');
        $webpay->shouldNotReceive('commit');

        $this->get(route('webpay.iniciar', $venta))->assertRedirect(route('webpay.fallo', $venta));

        $this->assertSame('token-original', $venta->refresh()->webpay_token);
        $this->assertSame('PENDIENTE_PAGO', $venta->estado);
    }

    public function test_concilia_un_pago_autorizado_y_la_ruta_de_exito_muestra_la_venta(): void
    {
        Mail::fake();
        $venta = $this->ventaPendiente();
        $webpay = $this->mock(Transaction::class);
        $this->mock(WebpayService::class)->shouldReceive('transaction')->once()->andReturn($webpay);
        $webpay->shouldReceive('status')->with('token-original')->once()->andReturn(
            $this->estadoWebpay('AUTHORIZED', 0),
        );
        $webpay->shouldNotReceive('create');

        $this->get(route('webpay.iniciar', $venta))->assertRedirect(route('ventas.show', $venta));
        $this->assertSame('PAGADA', $venta->refresh()->estado);
        $this->assertNotEmpty($venta->token_ticket);
        $this->get(route('webpay.exito', $venta))->assertOk()->assertViewIs('ventas.show');
    }

    public function test_un_retorno_repetido_conserva_el_ticket_y_envia_un_solo_correo(): void
    {
        Mail::fake();
        $venta = $this->ventaPendiente();
        $webpay = $this->mock(Transaction::class);
        $this->mock(WebpayService::class)->shouldReceive('transaction')->once()->andReturn($webpay);
        $webpay->shouldReceive('commit')->with('token-original')->once()->andReturn(
            new TransactionCommitResponse([
                'status' => 'AUTHORIZED',
                'amount' => 1000,
                'buy_order' => 'orden-original',
                'response_code' => 0,
            ]),
        );

        $retorno = route('webpay.retorno', ['token_ws' => 'token-original']);
        $this->get($retorno)->assertRedirect(route('ventas.show', $venta));
        $ticket = $venta->refresh()->token_ticket;
        $this->assertNotEmpty($ticket);

        $this->get($retorno)->assertRedirect(route('ventas.show', $venta));
        $this->assertSame($ticket, $venta->refresh()->token_ticket);
        Mail::assertSent(TicketCompradoMail::class, 1);
    }

    public function test_archiva_el_intento_rechazado_cuando_crea_otro(): void
    {
        $venta = $this->ventaPendiente();
        $webpay = $this->mock(Transaction::class);
        $this->mock(WebpayService::class)->shouldReceive('transaction')->andReturn($webpay);
        $webpay->shouldReceive('status')->with('token-original')->once()->andReturn(
            $this->estadoWebpay('FAILED', -1),
        );
        $webpay->shouldReceive('create')->once()->andReturn(new TransactionCreateResponse([
            'token' => 'token-nuevo',
            'url' => 'https://webpay.example.test',
        ]));

        $this->get(route('webpay.iniciar', $venta))->assertRedirect(route('webpay.fallo', $venta));
        $this->assertSame('FALLIDA', $venta->refresh()->estado);
        $this->get(route('webpay.iniciar', $venta))->assertOk()->assertViewIs('webpay.redirect');

        $this->assertSame('token-nuevo', $venta->refresh()->webpay_token);
        $this->assertSame('token-original', $venta->webpay_intentos_anteriores[0]['token']);
    }

    private function ventaPendiente(): Venta
    {
        $usuario = User::factory()->create(['rol' => 'CLIENTE']);
        $cliente = $usuario->cliente()->create(['rut' => '12345678-5']);
        $this->actingAs($usuario);

        return Venta::create([
            'folio' => 'PRUEBA-WEBPAY',
            'cliente_id' => $cliente->id,
            'correo' => $usuario->email,
            'medio_pago' => 'WEBPAY',
            'fecha' => today(),
            'subtotal' => 1000,
            'total' => 1000,
            'estado' => 'PENDIENTE_PAGO',
            'webpay_token' => 'token-original',
            'webpay_buy_order' => 'orden-original',
        ]);
    }

    private function estadoWebpay(string $estado, ?int $codigo = null): TransactionStatusResponse
    {
        return new TransactionStatusResponse([
            'status' => $estado,
            'amount' => 1000,
            'buy_order' => 'orden-original',
            'response_code' => $codigo,
        ]);
    }
}
