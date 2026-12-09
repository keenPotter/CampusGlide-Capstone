<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && $user->hasRole('super_admin')
            && $user->is_active;
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100', 'regex:/^[\p{L}\p{M}]+(?:[ .’\'-][\p{L}\p{M}]+)*$/u'],
            'last_name' => ['required', 'string', 'max:100', 'regex:/^[\p{L}\p{M}]+(?:[ .’\'-][\p{L}\p{M}]+)*$/u'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'role' => ['required', Rule::in(['faculty', 'staff', 'driver'])],
            'driver_id' => [
                Rule::requiredIf(fn () => $this->input('role') === 'driver'),
                'nullable',
                'integer',
                Rule::exists('drivers', 'id')->where('is_active', true),
                'unique:users,driver_id',
            ],
            // The position is printed on the vehicle request form.
            'position' => ['nullable', 'string', 'max:255'],
            'phone_number' => ['nullable', 'string', 'max:20', 'regex:/^(?=(?:[^0-9]*[0-9]){7})[0-9+(). -]{7,20}$/'],
        ];
    }
}