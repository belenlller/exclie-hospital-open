<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Los errores de validación llegan a las pantallas como UN TEXTO por campo (lo que espera
 * `form.errors` de Inertia), no como lista: el login pintaba `[ "Las credenciales…" ]`.
 */
class ValidationErrorsAsTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_error_del_login_llega_como_texto_y_no_como_lista(): void
    {
        $this->from('/login')
            ->post('/login', ['email' => 'nadie@hospital.example', 'password' => 'incorrecta'])
            ->assertRedirect('/login');

        $this->get('/login')->assertInertia(fn (Assert $page) => $page
            ->where('errors.email', fn ($valor) => is_string($valor) && $valor !== ''));
    }

    public function test_sin_errores_la_prop_llega_vacia(): void
    {
        $this->get('/login')->assertInertia(fn (Assert $page) => $page
            ->where('errors', fn ($valor) => collect($valor)->isEmpty()));
    }
}
