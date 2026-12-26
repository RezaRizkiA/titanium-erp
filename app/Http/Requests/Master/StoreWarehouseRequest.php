<?php

namespace App\Http\Requests\Master;

use App\Enums\SystemPermission;
use App\Models\Warehouse;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreWarehouseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && $user->can(SystemPermission::WarehousesCreate->value)
            && $user->hasAllWarehouseAccess();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'code' => is_string($this->code) ? mb_strtoupper(trim($this->code)) : $this->code,
            'name' => is_string($this->name) ? trim($this->name) : $this->name,
            'address' => $this->normalizeNullableString($this->address),
            'phone' => $this->normalizeNullableString($this->phone),
            'pic_name' => $this->normalizeNullableString($this->pic_name),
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
                'max:30',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = Warehouse::query()
                        ->whereRaw('LOWER(code) = ?', [mb_strtolower($value)])
                        ->exists();

                    if ($exists) {
                        $fail('The warehouse code has already been taken.');
                    }
                },
            ],
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:30'],
            'pic_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    private function normalizeNullableString(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
