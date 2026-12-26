<?php

namespace App\Http\Requests\Master;

use App\Enums\SystemPermission;
use App\Models\Category;
use App\Models\Product;
use App\Models\Uom;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $product = $this->route('product');

        return $user !== null
            && $product instanceof Product
            && $user->can(SystemPermission::ProductsUpdate->value);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'sku' => is_string($this->sku) ? mb_strtoupper(trim($this->sku)) : $this->sku,
            'name' => is_string($this->name) ? trim($this->name) : $this->name,
            'description' => $this->normalizeNullableString($this->description),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Product $product */
        $product = $this->route('product');

        return [
            'sku' => [
                'required',
                'string',
                'max:50',
                function (string $attribute, mixed $value, Closure $fail) use ($product): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $exists = Product::query()
                        ->whereRaw('LOWER(sku) = ?', [mb_strtolower($value)])
                        ->whereKeyNot($product->id)
                        ->exists();

                    if ($exists) {
                        $fail('The product SKU has already been taken.');
                    }
                },
            ],
            'name' => ['required', 'string', 'max:200'],
            'category_id' => [
                'bail',
                'required',
                'integer',
                function (string $attribute, mixed $value, Closure $fail) use ($product): void {
                    if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                        return;
                    }

                    $exists = Category::query()
                        ->whereKey($value)
                        ->where(fn ($query) => $query
                            ->where('is_active', true)
                            ->orWhere('id', $product->category_id))
                        ->exists();

                    if (! $exists) {
                        $fail('The selected category must be active.');
                    }
                },
            ],
            'uom_id' => [
                'bail',
                'required',
                'integer',
                function (string $attribute, mixed $value, Closure $fail) use ($product): void {
                    if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                        return;
                    }

                    $exists = Uom::query()
                        ->whereKey($value)
                        ->where(fn ($query) => $query
                            ->where('is_active', true)
                            ->orWhere('id', $product->uom_id))
                        ->exists();

                    if (! $exists) {
                        $fail('The selected unit of measure must be active.');
                    }
                },
            ],
            'purchase_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
            'selling_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
            'min_stock' => ['required', 'integer', 'min:0', 'max:2147483647'],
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
