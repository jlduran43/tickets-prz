<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmailPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_recuperacion_muestra_el_mismo_mensaje_para_cualquier_correo(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $message = 'Si el correo está registrado, recibirás un enlace para restablecer tu contraseña.';

        foreach ([$user->email, 'ausente@example.test', $user->email] as $email) {
            $this->from(route('password.request'))->post(route('password.email'), ['email' => $email])
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('status', $message)
                ->assertSessionHasNoErrors();
        }

        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
        $this->get('/validar-email?email=ausente@example.test')->assertNotFound();
    }

    public function test_registro_no_distingue_un_correo_nuevo_de_uno_existente(): void
    {
        Notification::fake();
        $region = DB::table('regiones')->insertGetId(['codigo' => '08', 'nombre' => 'Biobío']);
        $comuna = DB::table('comunas')->insertGetId([
            'region_id' => $region, 'codigo' => '08112', 'nombre' => 'Hualpén',
        ]);
        $data = [
            'name' => 'Visitante',
            'email' => 'visitante@example.test',
            'rut' => '12345678-5',
            'telefono' => '912345678',
            'region_id' => $region,
            'comuna_id' => $comuna,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ];

        $this->post(route('registro.store'), $data)->assertRedirect(route('login'))->assertSessionHas('status');
        $message = session('status');
        $user = User::where('email', $data['email'])->firstOrFail();
        $this->assertGuest();
        $data['rut'] = '11111111-1';
        $this->post(route('registro.store'), $data)->assertRedirect(route('login'))
            ->assertSessionHas('status', $message)->assertSessionHasNoErrors();
        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('clientes', 1);
        Notification::assertSentToTimes($user, VerifyEmail::class, 1);
        $notification = Notification::sent($user, VerifyEmail::class)->first();
        $link = $notification->toMail($user)->viewData['url'];
        $this->get($link)->assertRedirect(route('login'));
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => $data['password'],
        ])->assertRedirect($link);
        $this->get($link)->assertRedirect(route('verification.success'));
        $this->assertTrue($user->refresh()->hasVerifiedEmail());
    }
}
