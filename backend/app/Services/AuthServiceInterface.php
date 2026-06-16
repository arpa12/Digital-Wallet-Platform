<?php

namespace App\Services;

use App\Models\User;

interface AuthServiceInterface
{
    /**
     * Register a new user and generate a Sanctum access token.
     *
     * @param array $data
     * @return array Contains 'user' and 'token'
     */
    public function register(array $data): array;

    /**
     * Authenticate a user and generate a Sanctum access token.
     *
     * @param array $data
     * @return array|null Contains 'user' and 'token', or null on failure
     */
    public function login(array $data): ?array;

    /**
     * Revoke the current access token for the authenticated user.
     *
     * @param User $user
     * @return void
     */
    public function logout(User $user): void;
}
