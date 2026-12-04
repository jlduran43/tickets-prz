<?php

namespace App\Http\Controllers;

use App\Models\Venta;
use App\Services\WebpayService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use App\Mail\TicketCompradoMail;
use Illuminate\Support\Facades\Mail;

class WebpayController extends Controller
{
    public function iniciar(Venta $venta, WebpayService $webpayService): RedirectResponse|View
    {
        abort_unless($venta->cliente_id === auth()->user()->cliente?->id, 403);

        try {
            $response = DB::transaction(function () use ($venta, $webpayService) {
                $venta->refreshForUpdate();

                if ($venta->estado === 'PAGADA' ||
                    ($venta->estado === 'PENDIENTE_PAGO' && filled($venta->webpay_token))) {
                    return null;
                }

                if (!in_array($venta->estado, ['PENDIENTE_PAGO', 'FALLIDA'], true)) {
                    return redirect()->route('webpay.fallo', $venta)
                        ->with('error', 'Esta venta no puede iniciar un nuevo intento de pago.');
                }

                $intentos = $venta->webpay_intentos_anteriores ?? [];
                if (filled($venta->webpay_token)) {
                    $intentos[] = [
                        'token' => $venta->webpay_token,
                        'orden' => $venta->webpay_buy_order,
                        'sesion' => $venta->webpay_session_id,
                        'codigo_respuesta' => $venta->webpay_response_code,
                    ];
                }

                $orden = 'TCK-' . Str::random(22);
                $sesion = 'SES-' . $venta->id . '-' . Str::random(8);
                $response = $webpayService->transaction()->create(
                    $orden,
                    $sesion,
                    $venta->total,
                    route('webpay.retorno'),
                );

                $venta->update([
                    'estado' => 'PENDIENTE_PAGO',
                    'webpay_buy_order' => $orden,
                    'webpay_session_id' => $sesion,
                    'webpay_token' => $response->getToken(),
                    'webpay_intentos_anteriores' => $intentos,
                    'webpay_authorization_code' => null,
                    'webpay_response_code' => null,
                    'webpay_payment_type_code' => null,
                    'webpay_card_number' => null,
                ]);

                return view('webpay.redirect', [
                    'url' => $response->getUrl(),
                    'token' => $response->getToken(),
                ]);
            });
        } catch (\Throwable $e) {
            Log::error('Error iniciando Webpay', [
                'venta_id' => $venta->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->route('webpay.fallo', $venta)
                ->with('error', 'No fue posible iniciar el pago.');
        }

        if ($response !== null) {
            return $response;
        }

        if ($venta->estado === 'PAGADA') {
            return redirect()->route('ventas.show', $venta);
        }

        return $this->procesarRetorno($venta, $venta->webpay_token, $webpayService, confirmar: false);
    }

    public function retorno(Request $request, WebpayService $webpayService): RedirectResponse
    {
        $tokenConfirmacion = $request->input('token_ws');
        $token = $tokenConfirmacion ?? $request->input('TBK_TOKEN');
        if (!is_string($token) || $token === '')
        {
            return redirect()
                ->route('ventas.create')
                ->with('error', 'El pago fue cancelado o interrumpido.');
        }

        $venta = Venta::where('webpay_token', $token)->first();

        if (!$venta) 
        {
            return redirect()
                ->route('ventas.create')
                ->with('error', 'No encontramos la venta asociada al pago.');
        }

        return $this->procesarRetorno($venta, $token, $webpayService, confirmar: $token === $tokenConfirmacion);
    }

    private function procesarRetorno(
        Venta $venta,
        string $token,
        WebpayService $webpayService,
        bool $confirmar,
    ): RedirectResponse {
        if ($venta->estado === 'PAGADA') 
        {
            return redirect()->route('ventas.show', $venta);
        }

        $transaccion = $webpayService->transaction();

        /*
        * 1. Intentar confirmar con Webpay.
        */

        try 
        {
            $response = $confirmar ? $transaccion->commit($token) : $transaccion->status($token);
        } catch (\Throwable $e) 
        {
            Log::error('Webpay: no fue posible recuperar estado', [
                'venta_id' => $venta->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->route('webpay.fallo', $venta)
                ->with('error', 'No fue posible verificar el resultado de tu pago. '
                    . 'Contacta a soporte con el folio ' . $venta->folio
                    . ' antes de intentar pagar nuevamente.');
        }

        /*
        * 3. Verificar que la respuesta pertenece
        *    exactamente a esta venta.
        */

        $responseCode = $response->getResponseCode();
        $status = $response->getStatus();
        $ordenCoincide = $response->getBuyOrder() === $venta->webpay_buy_order;

        $montoCoincide =
            (int) round((float) $response->getAmount())
            === (int) round((float) $venta->total);

        if (!$ordenCoincide || !$montoCoincide) 
        {
            Log::error('Webpay: orden o monto no coinciden', [
                'venta_id' => $venta->id,
                'orden_coincide' => $ordenCoincide,
                'monto_coincide' => $montoCoincide,
            ]);

            return redirect()
                ->route('ventas.create')
                ->with(
                    'error',
                    'No fue posible validar los datos del pago. '
                        . 'Contacta a soporte con el folio '
                        . $venta->folio . '.'
                );
        }

        /*
        * 4. Pago autorizado por Transbank.
        */

        if ($status === 'AUTHORIZED' && $responseCode === 0) 
        {
            $cardDetail = $response->getCardDetail();
            $cardNumber = null;

            if (is_array($cardDetail)) 
            {
                $cardNumber = $cardDetail['card_number'] ?? null;
            }

            /*
            * Evitar que dos retornos simultáneos
            * confirmen nuevamente la misma venta.
            */

            $actualizada = DB::transaction(
                function () use ($venta, $token, $response, $cardNumber) {

                    $registro = Venta::whereKey($venta->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($registro->webpay_token !== $token ||
                        !in_array($registro->estado, ['PENDIENTE_PAGO', 'FALLIDA'], true)) {
                        return false;
                    }

                    $registro->update([
                        'estado' => 'PAGADA',   
                        'webpay_authorization_code' => $response->getAuthorizationCode(),
                        'webpay_response_code' => 0,
                        'webpay_payment_type_code' => $response->getPaymentTypeCode(),
                        'webpay_card_number' => $cardNumber,
                        'pagada_at' => $registro->pagada_at ?? now(),
                        'token_ticket' => $registro->token_ticket ?? (string) \Illuminate\Support\Str::uuid(),
                    ]);

                    return true;
                }
            );

            $venta->refresh();

            if (!$actualizada) 
            {
                return $venta->estado === 'PAGADA'
                    ? redirect()->route('ventas.show', $venta)
                    : redirect()->route('webpay.fallo', $venta);
            }

            /*
            * 5. Enviar ticket por correo.
            *   Un error de correo no revierte el pago.
            */
            try 
            {
                Mail::to($venta->correo) ->send(new TicketCompradoMail($venta));

                $venta->update([
                    'ticket_enviado_at' => now(),
                ]);

                return redirect()
                    ->route('ventas.show', $venta)
                    ->with(
                        'success',
                        'Pago confirmado correctamente. '
                            . 'Hemos enviado tu ticket al correo '
                            . $venta->correo . '.'
                    );
            } catch (\Throwable $e) 
            {
                Log::error('Error enviando ticket', [
                    'venta_id' => $venta->id,
                    'error' => $e->getMessage(),
                ]);

                return redirect()
                    ->route('ventas.show', $venta)
                    ->with(
                        'warning',
                        'Pago confirmado, pero no fue posible '
                            . 'enviar el correo con tu ticket.'
                    );
            }
        }

        /*
        * 6. Solo marcar FALLIDA cuando Webpay
        *    informe expresamente FAILED.
        *
        * INITIALIZED u otros estados no concluyentes
        * no deben interpretarse como pagos rechazados.
        */
        if ($status === 'FAILED') 
        {
            Venta::whereKey($venta->id)
                ->where('webpay_token', $token)
                ->where('estado', 'PENDIENTE_PAGO')
                ->update([
                    'estado' => 'FALLIDA',
                    'webpay_response_code' => $responseCode,
                ]);

            $venta->refresh();
            if ($venta->estado === 'PAGADA') {
                return redirect()->route('ventas.show', $venta);
            }

            return redirect()
                ->route('webpay.fallo', $venta)
                ->with('error', 'El pago fue rechazado.');
        }

        Log::warning('Webpay: estado no confirmado', [
            'venta_id' => $venta->id,
            'status' => $status,
            'response_code' => $responseCode,
        ]);

        return redirect()
            ->route('webpay.fallo', $venta)
            ->with(
                'error',
                'El pago no pudo confirmarse. '
                    . 'Antes de intentar nuevamente, consulta '
                    . 'con soporte e indica el folio '
                    . $venta->folio . '.'
            );
    }

    public function fallo(?Venta $venta = null): View
    {
        abort_if($venta?->exists && $venta->cliente_id !== auth()->user()->cliente?->id, 403);

        return view('webpay.fallo', compact('venta'));
    }
}