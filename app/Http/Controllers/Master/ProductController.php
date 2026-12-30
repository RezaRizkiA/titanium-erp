<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\StoreProductRequest;
use App\Http\Requests\Master\UpdateProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\Uom;
use App\Support\DemoMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $categoryId = trim((string) $request->query('category_id', ''));
        $uomId = trim((string) $request->query('uom_id', ''));
        $status = trim((string) $request->query('status', ''));

        $products = Product::query()
            ->with([
                'category:id,code,name,is_active',
                'uom:id,code,name,is_active',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $needle = '%'.mb_strtolower($search).'%';
                $query->where(function ($subQuery) use ($needle): void {
                    $subQuery->whereRaw('LOWER(sku) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(name) LIKE ?', [$needle]);
                });
            })
            ->when(ctype_digit($categoryId), fn ($query) => $query->where('category_id', (int) $categoryId))
            ->when(ctype_digit($uomId), fn ($query) => $query->where('uom_id', (int) $uomId))
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('sku')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Product $product): array => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'category_id' => $product->category_id,
                'uom_id' => $product->uom_id,
                'category' => $product->category ? [
                    'id' => $product->category->id,
                    'code' => $product->category->code,
                    'name' => $product->category->name,
                    'is_active' => $product->category->is_active,
                ] : null,
                'uom' => $product->uom ? [
                    'id' => $product->uom->id,
                    'code' => $product->uom->code,
                    'name' => $product->uom->name,
                    'is_active' => $product->uom->is_active,
                ] : null,
                'purchase_price' => $product->purchase_price,
                'selling_price' => $product->selling_price,
                'min_stock' => $product->min_stock,
                'description' => $product->description,
                'is_active' => $product->is_active,
            ]);

        $categories = Category::query()
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'is_active']);

        $uoms = Uom::query()
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'is_active']);

        return Inertia::render('master/products/Index', [
            'products' => $products,
            'categories' => $categories,
            'uoms' => $uoms,
            'filters' => [
                'search' => $search,
                'category_id' => $categoryId,
                'uom_id' => $uomId,
                'status' => $status,
            ],
        ]);
    }

    public function store(StoreProductRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $limit = DemoMode::quotaLimit('products');

        if ($limit !== null) {
            DB::transaction(function () use ($validated, $limit): void {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['demo-quota:products']);
                }

                if (Product::query()->count() >= $limit) {
                    throw ValidationException::withMessages([
                        'sku' => DemoMode::quotaExceededMessage('products', $limit),
                    ]);
                }

                Product::query()->create($validated);
            });
        } else {
            Product::query()->create($validated);
        }

        return redirect()->route('master.products.index')
            ->with('success', 'Product created successfully.');
    }

    public function update(UpdateProductRequest $request, Product $product): RedirectResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($product, $validated): void {
            $lockedProduct = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            if (
                DemoMode::isProtectedMasterCode('products', $lockedProduct->sku)
                && mb_strtoupper(trim($lockedProduct->sku)) !== mb_strtoupper(trim((string) $validated['sku']))
            ) {
                throw ValidationException::withMessages([
                    'sku' => DemoMode::PROTECTED_MASTER_CODE_MESSAGE,
                ]);
            }

            $lockedProduct->update($validated);
        });

        return redirect()->route('master.products.index')
            ->with('success', 'Product updated successfully.');
    }

    public function toggleStatus(Product $product): RedirectResponse
    {
        $nextState = DB::transaction(function () use ($product): bool {
            if (DemoMode::isEnabled() && DB::getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['demo-active:products']);
            }

            $lockedProduct = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            if (DemoMode::isEnabled() && $lockedProduct->is_active) {
                if (DemoMode::isProtectedMasterCode('products', $lockedProduct->sku)) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::PROTECTED_MASTER_DEACTIVATE_MESSAGE,
                    ]);
                }

                if (Product::query()->where('is_active', true)->orderBy('id')->limit(2)->lockForUpdate()->get(['id'])->count() <= 1) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::lastActiveMessage('product'),
                    ]);
                }
            }

            $nextState = ! $lockedProduct->is_active;
            $lockedProduct->update(['is_active' => $nextState]);

            return $nextState;
        });

        return redirect()->route('master.products.index')
            ->with('success', $nextState ? 'Product activated.' : 'Product deactivated.');
    }
}
