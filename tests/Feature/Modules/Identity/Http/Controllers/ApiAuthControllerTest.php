<?php

namespace Tests\Feature\Modules\Identity\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Identity\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiAuthControllerTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('loginRoles')]
    public function test_all_roles_can_login_and_catalog_access_remains_role_restricted(string $role): void
    {
        $user = $this->createUser($role);

        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password',
            'device_name' => 'flutter-device',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.role', $role);

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_type' => $user->getMorphClass(),
            'tokenable_id' => $user->id,
            'name' => 'flutter-device',
        ]);

        $catalogResponse = $this->withHeader('Authorization', 'Bearer '.$response->json('data.token'))
            ->getJson('/api/equipments');

        if (in_array($role, ['customer', 'admin'], true)) {
            $catalogResponse->assertOk();
        } else {
            $catalogResponse
                ->assertForbidden()
                ->assertJsonPath('success', false);
        }
    }

    public static function loginRoles(): array
    {
        return [
            'customer' => ['customer'],
            'admin' => ['admin'],
            'guide' => ['guide'],
            'rental' => ['rental'],
        ];
    }

    public function test_invalid_credentials_return_401_without_issuing_a_token(): void
    {
        $user = $this->createUser('customer');

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Email atau password salah.');

        $this->assertDatabaseEmpty('personal_access_tokens');
    }

    public function test_logout_revokes_the_current_token(): void
    {
        $user = $this->createUser('customer');
        $token = $user->createToken('flutter-device');

        $this->withHeader('Authorization', 'Bearer '.$token->plainTextToken)
            ->postJson('/api/logout')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $token->accessToken->id,
        ]);
    }

    public function test_invalid_login_payload_returns_422_with_errors(): void
    {
        $this->postJson('/api/login', [])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['email', 'password']]);
    }

    public function test_logout_returns_401_without_a_token(): void
    {
        $this->post('/api/logout')
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    private function createUser(string $role): User
    {
        return User::query()->create([
            'nama' => 'Test User',
            'email' => $role.'-'.Str::uuid().'@example.test',
            'password' => Hash::make('password'),
            'peran' => $role,
        ]);
    }
}
