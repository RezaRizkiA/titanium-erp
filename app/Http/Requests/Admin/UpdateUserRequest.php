<?php

namespace App\Http\Requests\Admin;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(SystemPermission::UsersUpdate->value) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->email)) {
            $this->merge([
                'email' => mb_strtolower(trim($this->email)),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $targetUser = $this->route('user');
        $targetModel = $targetUser instanceof User ? $targetUser : null;
        $targetId = $targetModel !== null ? $targetModel->id : $targetUser;
        $requiresWarehouses = $this->requiresSpecificWarehouses($targetModel);

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique(User::class, 'email')->ignore($targetId)],
            'phone' => ['nullable', 'string', 'max:30'],
            'position' => ['nullable', 'string', 'max:100'],
            'role' => ['required', 'string', Rule::exists('roles', 'name')->where('guard_name', 'web')],
            'has_all_warehouse_access' => ['sometimes', 'boolean'],
            'warehouse_ids' => $requiresWarehouses ? ['required', 'array', 'min:1'] : ['sometimes', 'nullable', 'array'],
        ];

        if ($requiresWarehouses) {
            $rules['warehouse_ids.*'] = ['bail', 'integer', 'distinct', Rule::exists(Warehouse::class, 'id')];
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $targetUser = $this->route('user');
            $targetModel = $targetUser instanceof User ? $targetUser : null;

            if (! $this->requiresSpecificWarehouses($targetModel)) {
                return;
            }

            $rawIds = $this->input('warehouse_ids');
            if (! is_array($rawIds) || $rawIds === []) {
                return;
            }

            $ids = array_values(array_unique(array_map(
                'intval',
                array_filter($rawIds, static fn (mixed $id): bool => filter_var($id, FILTER_VALIDATE_INT) !== false),
            )));

            if ($ids === []) {
                return;
            }

            $existingIds = $targetModel !== null
                ? $targetModel->warehouses()
                    ->pluck('warehouses.id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all()
                : [];

            $warehouses = Warehouse::query()
                ->whereIn('id', $ids)
                ->get(['id', 'code', 'is_active'])
                ->keyBy('id');

            $actor = $this->user();

            foreach ($ids as $id) {
                $warehouse = $warehouses->get($id);

                if ($warehouse !== null && ! $warehouse->is_active && ! in_array($id, $existingIds, true)) {
                    if ($actor !== null && ! $actor->canAccessWarehouse($id)) {
                        continue;
                    }

                    $validator->errors()->add(
                        'warehouse_ids',
                        "Warehouse {$warehouse->code} is inactive and cannot be newly assigned.",
                    );
                }
            }
        });
    }

    private function requiresSpecificWarehouses(?User $targetUser): bool
    {
        if ($this->input('role') === SystemRole::SuperAdmin->value) {
            return false;
        }

        if ($this->has('has_all_warehouse_access')) {
            return filter_var($this->input('has_all_warehouse_access'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false;
        }

        return $this->has('warehouse_ids') && $targetUser !== null && ! $targetUser->hasAllWarehouseAccess();
    }
}
