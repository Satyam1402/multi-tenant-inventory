<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\AuthService;

class AuthController extends Controller
{
    protected AuthService $authService;

    public function __construct(AuthService $authService)
    {
        $this->authService = $authService;
    }

    /**
     * Register User
     */
    public function register(Request $request)
    {
        $data = $request->validate([
            'tenant_id' => 'required|exists:tenants,id',
            'name'      => 'required|string|max:255',
            'email'     => 'required|email|unique:users,email',
            'password'  => 'required|min:6',
            'role'      => 'required|in:Admin,Staff',
        ]);

        $user = $this->authService->register($data);

        return response()->json([
            'success' => true,
            'message' => 'User registered successfully.',
            'data'    => $user
        ], 201);
    }

    /**
     * Login
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        $result = $this->authService->login($credentials);

        if (!$result) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials.',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data'    => $result
        ]);
    }

    /**
     * Logged in User
     */
    public function me()
    {
        return response()->json([
            'success' => true,
            'data' => $this->authService->me()
        ]);
    }

    /**
     * Logout
     */
    public function logout()
    {
        $this->authService->logout();

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.'
        ]);
    }

    /**
     * Refresh Token
     */
    public function refresh()
    {
        return response()->json([
            'success' => true,
            'data' => [
                'access_token' => $this->authService->refresh(),
                'token_type'   => 'Bearer'
            ]
        ]);
    }
}