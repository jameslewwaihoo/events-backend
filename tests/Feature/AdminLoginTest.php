<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_failed_logins_are_temporarily_limited(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $wrongCredentials = ['email' => $admin->email, 'password' => 'incorrect'];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/login', $wrongCredentials)->assertRedirect()->assertSessionHasErrors('email');
        }

        $credentials = ['email' => $admin->email, 'password' => 'password'];
        $this->postJson('/login', $credentials)->assertStatus(429)->assertJsonValidationErrors('email');
        $this->assertGuest();

        $this->travel(61)->seconds();
        $this->postJson('/login', $credentials)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin);
    }

    public function test_public_registration_is_closed(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register')->assertNotFound();
        $this->get('/login')->assertOk();
    }
}
