<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AuthRepository implements AuthRepositoryInterface
{
    /**
     * Create a new user and automatically associate their wallet inside a transaction.
     *
     * @param array $data
     * @return User
     */
    public function create(array $data): User
    {
        return DB::transaction(function () use ($data) {
            // Split incoming "name" field to match first_name/last_name database schema
            $parts = explode(' ', trim($data['name']), 2);
            $firstName = $parts[0];
            $lastName = $parts[1] ?? '';

            // 1. Create the user
            $user = User::create([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $data['email'],
                'password' => $data['password'], // Automatically hashed by the Model cast
                'status' => 'ACTIVE',
            ]);

            // 2. Automatically create user's wallet
            $user->wallet()->create([
                'type' => 'USER',
                'balance' => 0.0000,
                'currency' => 'USD',
                'status' => 'ACTIVE',
            ]);

            return $user;
        });
    }

    /**
     * Find user by email.
     *
     * @param string $email
     * @return User|null
     */
    public function findByEmail(string $email): ?User
    {
        return User::where('email', $email)->first();
    }
}
