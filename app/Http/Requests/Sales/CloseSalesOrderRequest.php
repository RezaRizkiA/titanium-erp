<?php

namespace App\Http\Requests\Sales;

use App\Enums\SystemPermission;
use Illuminate\Foundation\Http\FormRequest;

class CloseSalesOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can(SystemPermission::SalesOrdersClose->value);
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('close_reason');

        if (is_string($reason)) {
            $this->merge([
                'close_reason' => trim($reason),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'close_reason' => ['required', 'string', 'max:500'],
        ];
    }
}
