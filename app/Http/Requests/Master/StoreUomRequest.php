<?php

namespace App\Http\Requests\Master;

use App\Enums\SystemPermission;
use App\Models\Uom;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreUomRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can(SystemPermission::UomsCreate->value);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'code' => is_string($this->code) ? mb_strtoupper(trim($this->code)) : $this->code,
            'name' => is_string($this->name) ? trim($this->name) : $this->name,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => [
                'required',
                'string',
                'max:20',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = Uom::query()
                        ->whereRaw('LOWER(code) = ?', [mb_strtolower($value)])
                        ->exists();

                    if ($exists) {
                        $fail('The unit code has already been taken.');
                    }
                },
            ],
            'name' => ['required', 'string', 'max:100'],
        ];
    }
}
