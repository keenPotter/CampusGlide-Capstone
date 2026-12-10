<?php

namespace App\Http\Requests;

use App\Models\User;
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

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('username'))) {
            $this->merge(['username' => strtolower(trim($this->input('username')))]);
        }
    }

    public function rules(): array
    {
        $isDriver = $this->input('role') === User::ROLE_DRIVER;
        // A Driver account either links an existing driver profile (driver_id)
        // or creates a new one from the license fields below.
        $newDriverProfile = $isDriver && ! $this->filled('driver_id');

        return [
            'first_name' => ['required', 'string', 'max:100', 'regex:/^[\p{L}\p{M}]+(?:[ .’\'-][\p{L}\p{M}]+)*$/u'],
            'last_name' => ['required', 'string', 'max:100', 'regex:/^[\p{L}\p{M}]+(?:[ .’\'-][\p{L}\p{M}]+)*$/u'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:' . User::USERNAME_PATTERN, 'unique:users,username'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'role' => ['required', Rule::in(['faculty', 'staff', 'driver'])],
            'driver_id' => [
                'nullable',
                'integer',
                Rule::exists('drivers', 'id'),
                'unique:users,driver_id',
            ],
            'license_number' => [Rule::requiredIf($newDriverProfile), 'nullable', 'string', 'max:50', 'unique:drivers,license_number'],
            'license_expiry_date' => [Rule::requiredIf($newDriverProfile), 'nullable', 'date_format:Y-m-d'],
            'address' => ['nullable', 'string', 'max:255'],
            // The position is printed on the vehicle request form.
            'position' => ['nullable', 'string', 'max:255'],
            // A driver's number is their contact number on trips, so it must be a mobile number.
            'phone_number' => $newDriverProfile
                ? ['required', 'string', 'regex:/^09\d{9}$/']
                : ['nullable', 'string', 'max:20', 'regex:/^(?=(?:[^0-9]*[0-9]){7})[0-9+(). -]{7,20}$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'username.regex' => 'Use lowercase letters and numbers, separated by single dots, hyphens, or underscores (for example tony.basatan).',
            'phone_number.regex' => $this->input('role') === User::ROLE_DRIVER
                ? 'Enter an 11-digit mobile number starting with 09.'
                : 'Use 7 to 20 digits, spaces, parentheses, plus signs, hyphens, or periods.',
        ];
    }
}
