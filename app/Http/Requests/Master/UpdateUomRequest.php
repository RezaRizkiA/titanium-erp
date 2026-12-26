<?php

namespace App\Http\Requests\Master;

use App\Enums\SystemPermission;
use App\Models\Uom;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class UpdateUomRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $uom = $this->route('uom');

        return $user !== null
            && $uom instanceof Uom
            && $user->can(SystemPermission::UomsUpdate->value);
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
        $uom = $this->route('uom');
        $uomId = $uom instanceof Uom ? $uom->id : $uom;

        return [
            'code' => [
                'required',
                'string',
                'max:20',
                function (string $attribute, mixed $value, Closure $fail) use ($uomId): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = Uom::query()
                        ->whereRaw('LOWER(code) = ?', [mb_strtolower($value)])
                        ->when($uomId !== null, fn ($query) => $query->whereKeyNot($uomId))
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
