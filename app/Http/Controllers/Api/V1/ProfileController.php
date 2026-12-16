<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

// Settings > General Profile and Security & Password (the logged-in customer's own account)
class ProfileController extends Controller
{
    /** PUT /profile  { name, email, phone?, current_password? (needed to change the email) } */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }

        $data = $request->validate([
            'name'             => ['required', 'string', 'max:255'],
            'email'            => ['required', 'string', 'email', 'max:255', function (string $attribute, mixed $value, \Closure $fail) use ($user) {
                if (is_string($value) && User::whereRaw('LOWER(email) = ?', [$value])->whereKeyNot($user->id)->exists()) {
                    $fail('This email is already in use.');
                }
            }],
            'phone'            => ['nullable', 'string', 'max:15', Rule::unique('users', 'phone')->ignore($user->id)],
            'current_password' => ['nullable', 'string'],
        ], [
            'phone.unique' => 'This phone number is already in use.',
        ]);

        $emailChanged = strcasecmp($data['email'], $user->email) !== 0;

        // A new email decides where order updates and password resets go: ask for the password
        if ($emailChanged && ! Hash::check((string) ($data['current_password'] ?? ''), $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Enter your current password to change your email.',
            ]);
        }

        $user->fill([
            'name'  => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
        ]);

        if ($emailChanged) {
            $user->email_verified_at = null; // the new address has to be confirmed again
        }

        $user->save();

        if ($emailChanged && method_exists($user, 'sendEmailVerificationNotification')) {
            $user->sendEmailVerificationNotification();
        }

        return response()->json([
            'success' => true,
            'message' => 'Profile saved.',
            'data'    => new UserResource($user->fresh()->load('roles')),
        ]);
    }

    /** PUT /profile/password  { current_password, password, password_confirmation } */
    public function password(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'password'         => ['required', 'confirmed', 'different:current_password', Password::min(8)->letters()->numbers()],
        ], [
            'current_password.current_password' => 'Your current password is not correct.',
            'password.confirmed'                => 'The new passwords do not match.',
            'password.different'                => 'The new password must be different from the current one.',
        ]);

        $user = $request->user();
        $user->forceFill(['password' => Hash::make($request->string('password'))])->save();

        // Sign out every other device; this one stays signed in
        $current = $user->currentAccessToken();
        $user->tokens()
            ->when($current && isset($current->id), fn ($q) => $q->where('id', '!=', $current->id))
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Password changed. Other devices were signed out.',
        ]);
    }
}
