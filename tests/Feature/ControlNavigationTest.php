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
}
