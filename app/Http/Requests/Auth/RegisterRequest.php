<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Validates public user registration.
 *
 * SECURITY: This request intentionally only exposes name/email/password.
 * It never reads or validates a "role", "roles", or "permission" field, so a
 * visitor cannot grant themselves elevated privileges via crafted form input —
 * role assignment happens server-side in the controller.
 */
class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Public endpoint — anyone (guest) may attempt to register.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'confirmed', Password::defaults()],
            'password_confirmation' => ['required'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Please enter your full name.',
            'email.required' => 'Please enter your email address.',
            'email.email' => 'Please enter a valid email address.',
            'email.unique' => 'An account with this email address already exists.',
            'password.required' => 'Please choose a password.',
            'password.confirmed' => 'The password confirmation does not match.',
            'password_confirmation.required' => 'Please confirm your password.',
        ];
    }

    /**
     * Normalise the email to lowercase before validation so the unique check
     * and later login are case-insensitive on the local part handling.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('email') && is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }
}
