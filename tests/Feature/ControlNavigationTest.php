<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ControlNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_control_entra_al_escaner_y_puede_abrir_el_panel_y_el_historial(): void
    {
        $usuario = User::factory()->create(['rol' => 'CONTROL']);

        $this->post(route('login.store'), [
            'email' => $usuario->email,
            'password' => 'password',
        ])->assertRedirect(route('control.scanner'));

        $this->get('/')->assertRedirect(route('control.scanner'));
        $this->get(route('control.scanner'))->assertOk()->assertViewIs('control.scanner');
        $this->get(route('control.index'))->assertOk()->assertViewIs('control.index');
        $this->get(route('control.historial'))->assertOk()->assertViewIs('control.historial');
    }

    public function test_cuenta_desactivada_pierde_acceso_con_sesion_abierta(): void
    {
        $usuario = User::factory()->create(['rol' => 'CONTROL']);
        $this->actingAs($usuario)->get(route('control.historial'))->assertOk();

        $usuario->forceFill(['activo' => false])->save();

        $this->get(route('control.historial'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_desactivar_revoca_sesiones_y_tokens_del_funcionario(): void
    {
        config(['session.driver' => 'database']);
        $admin = User::factory()->create(['rol' => 'ADMIN']);
        $control = User::factory()->create(['rol' => 'CONTROL']);
        $control->createToken('android-control', ['control:access']);
        $control->setRememberToken('recordatorio');
        $control->save();
        \Illuminate\Support\Facades\DB::table('sessions')->insert([
            'id' => 'sesion-control',
            'user_id' => $control->id,
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($admin)->patch(route('admin.usuarios.estado', $control))
            ->assertRedirect(route('admin.usuarios.index'));

        $this->assertFalse((bool) $control->refresh()->activo);
        $this->assertNull($control->remember_token);
        $this->assertDatabaseMissing('sessions', ['user_id' => $control->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $control->id]);
        $this->assertAuthenticatedAs($admin);
    }
}
