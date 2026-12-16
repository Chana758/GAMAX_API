<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    // constructor 
    public function __construct(protected AuthService $authService)
    {
    }
    public function register(RegisterRequest $request):JsonResponse{

        [$user, $token] = $this->authService->register($request->validated());
        if(method_exists($user,'roles')){
            $user->load('roles');
        }
        return response()->json([
            'success' => true,
            'message' => 'Registered successfully.',
            'data'    => [
                        'user'  => new UserResource($user),
                        'token' => $token,
                    ],
        ],201);
    }

    public function login(LoginRequest $request):JsonResponse{
        
        [$user, $token] = $this->authService->login($request->validated());
 
        if (method_exists($user, 'roles')) {
            $user->load('roles');
        }
 
        return response()->json([
            'success' => true,
            'message' => 'Logged in successfully.',
            'data'    => [
                'user'  => new UserResource($user),
                'token' => $token,
            ],
        ]);
    }
    public function me(Request $request):JsonResponse{
        $user = $request->user();
         if (method_exists($user, 'roles')) {
            $user->load('roles');
        }
 
        return response()->json([
            'success' => true,
            'data'    => new UserResource($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request->user());
 
        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
    }

    // Always the same answer, whether or not the email has an account
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->authService->sendResetLink($request->validated('email'));

        return response()->json([
            'success' => true,
            'message' => 'If an account exists for this email, a reset link has been sent.',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $this->authService->resetPassword($request->validated());

        return response()->json([
            'success' => true,
            'message' => 'Your password has been reset. Please log in.',
        ]);
    }
}
