<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Test successful registration.
     */
    public function test_user_registration_succeeds_and_creates_wallet(): void
    {
        $email = 'register_test_' . Str::random(5) . '@example.com';

        $response = $this->postJson('/api/register', [
            'name' => 'John Doe',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => ['id', 'name', 'first_name', 'last_name', 'email', 'status', 'created_at', 'updated_at'],
                    'token',
                ],
            ]);

        // Verify User was created
        $user = User::where('email', $email)->first();
        $this->assertNotNull($user);
        $this->assertEquals('John', $user->first_name);
        $this->assertEquals('Doe', $user->last_name);

        // Verify Wallet was automatically created
        $wallet = Wallet::where('user_id', $user->id)->first();
        $this->assertNotNull($wallet);
        $this->assertEquals(0.0000, $wallet->balance);
        $this->assertEquals('USD', $wallet->currency);
        $this->assertEquals('ACTIVE', $wallet->status->value ?? $wallet->status);
    }

    /**
     * Test registration fails with invalid data.
     */
    public function test_user_registration_fails_on_validation_errors(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => '',
            'email' => 'invalid-email',
            'password' => '123',
            'password_confirmation' => '456',
        ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'success',
                'message',
                'errors' => ['name', 'email', 'password'],
            ])
            ->assertJson([
                'success' => false,
                'message' => 'Validation failed',
            ]);
    }

    /**
     * Test successful login.
     */
    public function test_user_login_succeeds_with_correct_credentials(): void
    {
        $email = 'login_test_' . Str::random(5) . '@example.com';
        $user = User::create([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => $email,
            'password' => 'securepassword',
            'status' => 'ACTIVE',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $email,
            'password' => 'securepassword',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => ['id', 'name', 'email'],
                    'token',
                ],
            ]);
    }

    /**
     * Test login fails with incorrect credentials.
     */
    public function test_user_login_fails_with_incorrect_credentials(): void
    {
        $email = 'login_fail_' . Str::random(5) . '@example.com';
        User::create([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => $email,
            'password' => 'securepassword',
            'status' => 'ACTIVE',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => $email,
            'password' => 'wrongpassword',
        ]);

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'message' => 'Invalid email or password',
            ]);
    }

    /**
     * Test get authenticated user profile.
     */
    public function test_authenticated_user_can_retrieve_profile(): void
    {
        $email = 'me_test_' . Str::random(5) . '@example.com';
        $user = User::create([
            'first_name' => 'John',
            'last_name' => 'Smith',
            'email' => $email,
            'password' => 'password123',
            'status' => 'ACTIVE',
        ]);

        $token = $user->createToken('test_token')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer $token")
            ->getJson('/api/me');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Profile retrieved successfully',
                'data' => [
                    'email' => $email,
                    'name' => 'John Smith',
                ],
            ]);
    }

    /**
     * Test access is denied when unauthenticated.
     */
    public function test_unauthenticated_request_is_denied(): void
    {
        $response = $this->getJson('/api/me');

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'message' => 'Unauthenticated.',
            ]);
    }

    /**
     * Test successful logout revokes token.
     */
    public function test_logout_revokes_token_and_blocks_access(): void
    {
        $email = 'logout_test_' . Str::random(5) . '@example.com';
        $user = User::create([
            'first_name' => 'Alice',
            'last_name' => 'Cooper',
            'email' => $email,
            'password' => 'password123',
            'status' => 'ACTIVE',
        ]);

        $token = $user->createToken('test_token')->plainTextToken;

        // Verify we can access profile first
        $this->withHeader('Authorization', "Bearer $token")
            ->getJson('/api/me')
            ->assertStatus(200);

        // Perform logout
        $logoutResponse = $this->withHeader('Authorization', "Bearer $token")
            ->postJson('/api/logout');

        $logoutResponse->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Logged out successfully',
            ]);

        // Forget the Sanctum guard state in the testing container so it is forced to re-authenticate
        $this->app['auth']->forgetGuards();

        // Verify we can no longer access profile
        $this->withHeader('Authorization', "Bearer $token")
            ->getJson('/api/me')
            ->assertStatus(401);
    }
}
