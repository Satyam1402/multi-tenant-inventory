<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

class AuthService
{
    public function login(array $credentials)
    {
        if (!$token = auth()->attempt($credentials)) {
            return null;
        }

        return [
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'user'         => auth()->user(),
        ];
    }

    public function register(array $data)
    {
        return User::create([
            'tenant_id' => $data['tenant_id'],
            'name'      => $data['name'],
            'email'     => $data['email'],
            'password'  => Hash::make($data['password']),
            'role'      => $data['role'],
        ]);
    }

    public function me()
    {
        return auth()->user();
    }

    public function logout()
    {
        auth()->logout();
    }

    public function refresh()
    {
        return auth()->refresh();
    }
}