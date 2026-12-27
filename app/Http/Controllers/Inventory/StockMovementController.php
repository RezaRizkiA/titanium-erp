<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StockMovementController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $search = $this->queryString($request, 'search');
        $selectedWarehouseId = $this->parsePositiveBigint($this->queryString($request, 'warehouse_id'));
        $selectedProductId = $this->parsePositiveBigint($this->queryString($request, 'product_id'));
        $rawMovementType = $this->queryString($request, 'movement_type');
        $movementType = StockMovementType::tryFrom($rawMovementType);

        if ($selectedWarehouseId !== null && ! $user->canAccessWarehouse($selectedWarehouseId)) {
            abort(403);
        }

        [$dateFrom, $dateTo] = $this->validateDateRange($request);

        $query = StockMovement::query()
            ->with([
                'warehouse:id,code,name',
                'product:id,sku,name,uom_id',
                'product.uom:id,code',
                'actor:id,name',
            ]);

        $accessibleWarehouseIds = $user->accessibleWarehouseIds();
        if ($accessibleWarehouseIds !== null) {
            $query->whereIn('stock_movements.warehouse_id', $accessibleWarehouseIds);
        }

        if ($selectedWarehouseId !== null) {
            $query->where('stock_movements.warehouse_id', $selectedWarehouseId);
        }

        if ($selectedProductId !== null) {
            $query->where('stock_movements.product_id', $selectedProductId);
        }

        if ($movementType !== null) {
            $query->where('stock_movements.movement_type', $movementType->value);
        }

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $needle = "%{$escaped}%";

            $query->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw("LOWER(stock_movements.reference_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereHas('product', function ($productQuery) use ($needle): void {
                        $productQuery->whereRaw("LOWER(products.sku) LIKE ? ESCAPE '\\'", [$needle])
                            ->orWhereRaw("LOWER(products.name) LIKE ? ESCAPE '\\'", [$needle]);
                    });
            });
        }

        if ($dateFrom !== '') {
            $query->where('stock_movements.occurred_at', '>=', $dateFrom.' 00:00:00');
        }

        if ($dateTo !== '') {
            $query->where('stock_movements.occurred_at', '<=', $dateTo.' 23:59:59');
        }

        $movements = $query
            ->orderByDesc('stock_movements.occurred_at')
            ->orderByDesc('stock_movements.id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (StockMovement $movement): array {
                $type = $movement->movement_type;

                return [
                    'id' => $movement->id,
                    'occurred_at' => $movement->occurred_at?->toIso8601String(),
                    'warehouse_id' => $movement->warehouse_id,
                    'warehouse_code' => $movement->warehouse?->code ?? '',
                    'warehouse_name' => $movement->warehouse?->name ?? '',
                    'product_id' => $movement->product_id,
                    'sku' => $movement->product?->sku ?? '',
                    'product_name' => $movement->product?->name ?? '',
                    'uom_code' => $movement->product?->uom?->code ?? '',
                    'movement_type' => $type->value,
                    'movement_type_label' => $type->label(),
                    'is_inbound' => $type->isInbound(),
                    'quantity_delta' => (int) $movement->quantity_delta,
                    'balance_before' => (int) $movement->balance_before,
                    'balance_after' => (int) $movement->balance_after,
                    'unit_cost' => bcadd((string) $movement->unit_cost, '0', 2),
                    'average_cost_after' => bcadd((string) $movement->average_cost_after, '0', 2),
                    'reference_type' => (string) $movement->reference_type,
                    'reference_id' => (int) $movement->reference_id,
                    'reference_number' => (string) $movement->reference_number,
                    'notes' => $movement->notes,
                    'actor_name' => $movement->actor?->name ?? 'System',
                ];
            });

        $movementTypes = array_map(
            static fn (StockMovementType $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
            ],
            StockMovementType::cases(),
        );

        return Inertia::render('inventory/stock-movements/Index', [
            'movements' => $movements,
            'warehouses' => Warehouse::query()
                ->accessibleBy($user)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active']),
            'products' => Product::query()
                ->orderBy('sku')
                ->get(['id', 'sku', 'name', 'is_active']),
            'movementTypes' => $movementTypes,
            'filters' => [
                'search' => $search,
                'warehouse_id' => $selectedWarehouseId !== null ? (string) $selectedWarehouseId : '',
                'product_id' => $selectedProductId !== null ? (string) $selectedProductId : '',
                'movement_type' => $movementType?->value ?? '',
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }

    /**
     * Validate optional YYYY-MM-DD date filters strictly to prevent PostgreSQL cast errors.
     *
     * @return array{0: string, 1: string}
     */
    private function validateDateRange(Request $request): array
    {
        $errors = [];

        [$dateFrom, $parsedFrom] = $this->parseDateQueryParam(
            $request->query('date_from'),
            'date_from',
            'The start date must be a valid date (YYYY-MM-DD).',
            $errors,
        );

        [$dateTo, $parsedTo] = $this->parseDateQueryParam(
            $request->query('date_to'),
            'date_to',
            'The end date must be a valid date (YYYY-MM-DD).',
            $errors,
        );

        if ($parsedFrom !== null && $parsedTo !== null && $parsedTo < $parsedFrom) {
            $errors['date_to'] = ['The end date must be on or after the start date.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$dateFrom, $dateTo];
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @return array{0: string, 1: ?DateTimeImmutable}
     */
    private function parseDateQueryParam(mixed $raw, string $field, string $invalidMessage, array &$errors): array
    {
        if ($raw === null) {
            return ['', null];
        }

        if (! is_string($raw)) {
            $errors[$field] = [$invalidMessage];

            return ['', null];
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return ['', null];
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
        $year = $parsed !== false ? (int) $parsed->format('Y') : 0;

        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed || $year < 1900 || $year > 9999) {
            $errors[$field] = [$invalidMessage];

            return ['', null];
        }

        return [$trimmed, $parsed];
    }

    private function queryString(Request $request, string $key, string $default = ''): string
    {
        $value = $request->query($key, $default);

        return is_string($value) ? trim($value) : $default;
    }

    private function parsePositiveBigint(string $value): ?int
    {
        $trimmed = trim($value);

        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return null;
        }

        if (bccomp($trimmed, '1', 0) < 0 || bccomp($trimmed, '9223372036854775807', 0) > 0) {
            return null;
        }

        return (int) $trimmed;
    }
}
