<?php

namespace App\Http\Requests\Master;

use App\Enums\SystemPermission;
use App\Models\Category;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $category = $this->route('category');

        return $user !== null
            && $category instanceof Category
            && $user->can(SystemPermission::CategoriesUpdate->value);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'code' => is_string($this->code) ? mb_strtoupper(trim($this->code)) : $this->code,
            'name' => is_string($this->name) ? trim($this->name) : $this->name,
            'description' => $this->normalizeNullableString($this->description),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $category = $this->route('category');
        $categoryId = $category instanceof Category ? $category->id : $category;

        return [
            'code' => [
                'required',
                'string',
                'max:30',
                function (string $attribute, mixed $value, Closure $fail) use ($categoryId): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = Category::query()
                        ->whereRaw('LOWER(code) = ?', [mb_strtolower($value)])
                        ->when($categoryId !== null, fn ($query) => $query->whereKeyNot($categoryId))
                        ->exists();

                    if ($exists) {
                        $fail('The category code has already been taken.');
                    }
                },
            ],
            'name' => [
                'required',
                'string',
                'max:100',
                function (string $attribute, mixed $value, Closure $fail) use ($categoryId): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = Category::query()
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower($value)])
                        ->when($categoryId !== null, fn ($query) => $query->whereKeyNot($categoryId))
                        ->exists();

                    if ($exists) {
                        $fail('The category name has already been taken.');
                    }
                },
            ],
            'description' => ['nullable', 'string', 'max:1000'],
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
