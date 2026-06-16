<?php

namespace App\Repositories;

use App\Models\User;

interface AuthRepositoryInterface
{
    /**
     * Create a new user with an automatically associated wallet.
     *
     * @param array $data
     * @return User
     */
    public function create(array $data): User;

    /**
     * Find a user by their email address.
     *
     * @param string $email
     * @return User|null
     */
    public function findByEmail(string $email): ?User;
}
