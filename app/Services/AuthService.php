<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class AuthService
{
    public function login(array $credentials)
    {
        if (! $token = auth()->attempt($credentials)) {
            return null;
        }

        $user = auth()->user();

        Log::info('User login', [
            'action' => 'User Login',
            'tenant_id' => $user->tenant_id,
            'user_id' => $user->id,
        ]);

        return [
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $user,
        ];
    }

    public function register(array $data)
    {
        return User::create([
            'tenant_id' => $data['tenant_id'],
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $data['role'],
        ]);
    }

    public function me()
    {
        return auth()->user();
    }

    public function logout()
    {
        $user = auth()->user();

        Log::info('User logout', [
            'action' => 'User Logout',
            'tenant_id' => $user->tenant_id,
            'user_id' => $user->id,
        ]);

        auth()->logout();
    }

    public function refresh()
    {
        return auth()->refresh();
    }
}
