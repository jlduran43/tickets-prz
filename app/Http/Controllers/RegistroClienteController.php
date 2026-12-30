<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Cliente;
use App\Models\Region;
use Illuminate\Http\Request;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Rules\RutChileno;
use Illuminate\Auth\Events\Registered;

class RegistroClienteController extends Controller
{
    public function create()
    {
        $regiones = Region::orderBy('nombre')->get();

        return view('auth.registro-cliente', compact('regiones'));
    }

    public function store(Request $request): RedirectResponse
    {
        // LIMPIAR TELÉFONO CHILENO

        $telefono = preg_replace(
            '/[\s-]+/',
            '',
            (string) $request->input('telefono', '')
        );

        $request->merge(['telefono' => $telefono]);

        $request->validate(
            [
                'name' => [
                    'required',
                    'string',
                    'max:255',
                ],

                'rut' => [
                    'required',
                    'string',
                    'max:20',
                    new RutChileno(),
                ],

                'email' => [
                    'required',
                    'email',
                    'max:255',
                ],

                'telefono' => [
                    'required',
                    'string',
                    'regex:/^(?:\+?56)?9[0-9]{8}$/',
                ],

                'region_id' => [
                    'required',
                    'exists:regiones,id',
                ],

                'comuna_id' => [
                    'required',
                    'exists:comunas,id',
                ],

                'password' => [
                    'required',
                    'string',
                    'min:8',
                    'confirmed',
                ]
            ],
            [
                'rut.required' => 'El RUT es obligatorio.',

                'email.required' => 'El correo electrónico es obligatorio.',
                'email.email' => 'Ingresa un correo electrónico válido.',

                'password.required' => 'La contraseña es obligatoria.',
                'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
                'password.confirmed' => 'Las contraseñas no coinciden.',

                'telefono.required' => 'El teléfono es obligatorio.',
                'telefono.regex' => 'Ingresa un celular chileno válido de 9 dígitos, comenzando con 9.',
            ]
        );

        // NORMALIZAR TELÉFONO AL FORMATO +569XXXXXXXX

        $telefono = $request->telefono;

        if (str_starts_with($telefono, '+56')) 
        {
            $telefonoNormalizado = $telefono;
        } elseif (str_starts_with($telefono, '56')) 
        {
            $telefonoNormalizado = '+' . $telefono;
        } else {
            $telefonoNormalizado = '+56' . $telefono;
        }

        try {
            $user = DB::transaction(function () use ($request, $telefonoNormalizado) {
                $user = User::create([
                    'name' => $request->name,
                    'email' => $request->email,
                    'password' => Hash::make($request->password),
                    'rol' => 'CLIENTE',
                ]);

                Cliente::create([
                    'user_id' => $user->id,
                    'rut' => $request->rut,
                    'telefono' => $telefonoNormalizado,
                    'region_id' => $request->region_id,
                    'comuna_id' => $request->comuna_id,
                ]);

                return $user;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! User::where('email', $request->email)->exists() && ! Cliente::where('rut', $request->rut)->exists()) {
                throw $exception;
            }

            return $this->respuestaRegistro();
        }

        event(new Registered($user));

        return $this->respuestaRegistro();
    }

    private function respuestaRegistro(): RedirectResponse
    {
        return redirect()->route('login')->with('registro_recibido', true)->with(
            'status',
            'Si se creó tu cuenta, recibirás un correo de verificación. Si ya tienes una cuenta, inicia sesión o recupera tu contraseña.'
        );
    }
}
