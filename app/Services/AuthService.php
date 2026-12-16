<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthService {
    // The $data passed to register() must be an array and :array → This method must return an array
    public function register(array $data): array 
    {
        $user = User::create([
            'name'      => $data['name'],
            'email'     => $data['email'],
            'phone'     => $data['phone']?? null,
            'password'  => Hash::make($data['password']),
        ]);
        if(method_exists($user,'assignRole')){
            $user -> assignRole('customer');
        }
        $user->sendEmailVerificationNotification(); // "confirm your email" (queued)
        $token = $user->createToken('auth_token')->plainTextToken;
        return [$user, $token];
    }

    public function login(array $credentails):array
    {
        $user = User::findByEmail($credentails['email']);
        if(! $user || !Hash::check($credentails['password'],$user->password)){
            throw ValidationException::withMessages([
                'email' => ['Incorrect email or password.'],
            ]);
        }
    
        if (! $user->is_active){
            throw ValidationException::withMessages([
                'email' => ['Your account has been suspended. Please contact support.'],
            ]);
        }
        
        $token = $user->createToken('auth_token')->plainTextToken;
        return [$user,$token];

    }

    public function logout(User $user):void{ // no return value
        // Revoke only the token used for this request (other devices stay logged in)
        $user->currentAccessToken()->delete();
    }

    /**
     * Email a password reset link. Nothing tells the caller whether the email has an
     * account, so this form cannot be used to find out who shops here.
     * Laravel waits 60 seconds between two links for the same email (config/auth.php).
     */
    public function sendResetLink(string $email): void
    {
        // The broker compares exactly: give it the email as it is saved
        Password::sendResetLink(['email' => User::findByEmail($email)?->email ?? $email]);
    }

    /**
     * Set the new password from the emailed token, then log the account out on every
     * device (someone else may have been using it). The token works only once.
     *
     * @param array{token: string, email: string, password: string} $data
     */
    public function resetPassword(array $data): void
    {
        $status = Password::reset($data, function (User $user, string $password) {
            $user->forceFill([
                'password'       => $password, // the 'hashed' cast in User hashes it
                'remember_token' => Str::random(60),
            ])->save();

            $user->tokens()->delete();

            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            // e.g. "This password reset token is invalid."
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }
    }
} 