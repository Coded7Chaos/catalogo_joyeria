<?php

namespace Tests\Feature;

use App\Models\Cliente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ContrasenasTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): Cliente
    {
        $admin = Cliente::factory()->create();
        $admin->role = 'admin';
        $admin->save();

        return $admin;
    }

    // ── Cambio de la contraseña propia (Mi cuenta) ──

    public function test_usuario_cambia_su_contrasena(): void
    {
        $cliente = Cliente::factory()->create();

        $this->actingAs($cliente)
            ->from('/mi-cuenta')
            ->put('/password', [
                'current_password' => 'password',
                'password' => 'nueva-clave-123',
                'password_confirmation' => 'nueva-clave-123',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Contraseña actualizada correctamente.')
            ->assertRedirect('/mi-cuenta');

        $this->assertTrue(Hash::check('nueva-clave-123', $cliente->refresh()->password));
    }

    public function test_cambio_rechazado_si_la_contrasena_actual_es_incorrecta(): void
    {
        $cliente = Cliente::factory()->create();

        $this->actingAs($cliente)
            ->from('/mi-cuenta')
            ->put('/password', [
                'current_password' => 'no-es-la-mia',
                'password' => 'nueva-clave-123',
                'password_confirmation' => 'nueva-clave-123',
            ])
            ->assertSessionHasErrors(['current_password' => 'La contraseña actual no es correcta.'])
            ->assertRedirect('/mi-cuenta');

        $this->assertTrue(Hash::check('password', $cliente->refresh()->password));
    }

    public function test_cambio_rechazado_si_la_confirmacion_no_coincide(): void
    {
        $cliente = Cliente::factory()->create();

        $this->actingAs($cliente)
            ->from('/mi-cuenta')
            ->put('/password', [
                'current_password' => 'password',
                'password' => 'nueva-clave-123',
                'password_confirmation' => 'otra-cosa-456',
            ])
            ->assertSessionHasErrors(['password' => 'Las contraseñas no coinciden.']);

        $this->assertTrue(Hash::check('password', $cliente->refresh()->password));
    }

    public function test_invitado_no_puede_cambiar_contrasena(): void
    {
        $this->put('/password', [
            'current_password' => 'password',
            'password' => 'nueva-clave-123',
            'password_confirmation' => 'nueva-clave-123',
        ])->assertRedirect('/login');
    }

    // ── Reinicio de contraseña por un administrador ──

    public function test_admin_restablece_la_contrasena_de_otro_usuario(): void
    {
        $admin = $this->admin();
        $cliente = Cliente::factory()->create();
        $tokenAnterior = $cliente->remember_token;

        $this->actingAs($admin)
            ->from('/admin/usuarios')
            ->put("/admin/usuarios/{$cliente->id}/password", [
                'password' => 'clave-temporal-1',
                'password_confirmation' => 'clave-temporal-1',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status')
            ->assertRedirect('/admin/usuarios');

        $cliente->refresh();
        $this->assertTrue(Hash::check('clave-temporal-1', $cliente->password));
        $this->assertNotSame($tokenAnterior, $cliente->remember_token);

        // Y puede iniciar sesión con la contraseña nueva.
        auth()->logout();
        $this->post('/login', ['email' => $cliente->email, 'password' => 'clave-temporal-1']);
        $this->assertAuthenticatedAs($cliente);
    }

    public function test_reinicio_por_admin_usa_las_reglas_de_contrasena(): void
    {
        $admin = $this->admin();
        $cliente = Cliente::factory()->create();

        $this->actingAs($admin)
            ->from('/admin/usuarios')
            ->put("/admin/usuarios/{$cliente->id}/password", [
                'password' => 'corta',
                'password_confirmation' => 'corta',
            ])
            ->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $cliente->refresh()->password));
    }

    public function test_admin_no_restablece_su_propia_contrasena_desde_el_panel(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->from('/admin/usuarios')
            ->put("/admin/usuarios/{$admin->id}/password", [
                'password' => 'clave-temporal-1',
                'password_confirmation' => 'clave-temporal-1',
            ])
            ->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $admin->refresh()->password));
    }

    public function test_quien_no_es_admin_no_puede_restablecer_contrasenas(): void
    {
        $cliente = Cliente::factory()->create();
        $otro = Cliente::factory()->create();

        $this->actingAs($cliente)
            ->put("/admin/usuarios/{$otro->id}/password", [
                'password' => 'clave-temporal-1',
                'password_confirmation' => 'clave-temporal-1',
            ])
            ->assertRedirect('/');

        $this->assertTrue(Hash::check('password', $otro->refresh()->password));
    }

    public function test_invitado_no_puede_restablecer_contrasenas(): void
    {
        $otro = Cliente::factory()->create();

        $this->put("/admin/usuarios/{$otro->id}/password", [
            'password' => 'clave-temporal-1',
            'password_confirmation' => 'clave-temporal-1',
        ])->assertRedirect('/login');

        $this->assertTrue(Hash::check('password', $otro->refresh()->password));
    }
}
