<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransferRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole(User::ROLE_SUPER_ADMIN) === true
            && $this->user()->is_active;
    }

    public function rules(): array
    {
        return [
            'role' => ['required', Rule::in([User::ROLE_ADMINISTRATOR, User::ROLE_SUPER_ADMIN])],
            'target_user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'outgoing_action' => ['nullable', Rule::in([User::ROLE_STAFF, 'inactive'])],
            'password' => ['required', 'string'],
        ];
    }
}
