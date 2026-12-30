<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\StoreProductRequest;
use App\Http\Requests\Master\UpdateProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\Uom;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        Product::query()->create($request->validated());

        return redirect()->route('master.products.index')
            ->with('success', 'Product created successfully.');
    }

    public function update(UpdateProductRequest $request, Product $product): RedirectResponse
    {
        $product->update($request->validated());

        return redirect()->route('master.products.index')
            ->with('success', 'Product updated successfully.');
    }

    public function toggleStatus(Product $product): RedirectResponse
    {
        $nextState = DB::transaction(function () use ($product): bool {
            $lockedProduct = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $nextState = ! $lockedProduct->is_active;
            $lockedProduct->update(['is_active' => $nextState]);

            return $nextState;
        });

        return redirect()->route('master.products.index')
            ->with('success', $nextState ? 'Product activated.' : 'Product deactivated.');
    }
}
