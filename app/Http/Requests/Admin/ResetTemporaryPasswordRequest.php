<?php

namespace App\Http\Requests\Admin;

use App\Enums\SystemPermission;
use Illuminate\Foundation\Http\FormRequest;

class ResetTemporaryPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(SystemPermission::UsersUpdate->value) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ];
    }
}
