<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\StoreCategoryRequest;
use App\Http\Requests\Master\UpdateCategoryRequest;
use App\Models\Category;
use App\Support\DemoMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));

        $categories = Category::query()
            ->withCount('products')
            ->when($search !== '', function ($query) use ($search): void {
                $needle = '%'.mb_strtolower($search).'%';
                $query->where(function ($subQuery) use ($needle): void {
                    $subQuery->whereRaw('LOWER(code) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(name) LIKE ?', [$needle]);
                });
            })
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('code')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Category $category): array => [
                'id' => $category->id,
                'code' => $category->code,
                'name' => $category->name,
                'description' => $category->description,
                'is_active' => $category->is_active,
                'products_count' => (int) ($category->products_count ?? 0),
            ]);

        return Inertia::render('master/categories/Index', [
            'categories' => $categories,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
        ]);
    }

    public function store(StoreCategoryRequest $request): RedirectResponse
    {
        Category::query()->create($request->validated());

        return redirect()->route('master.categories.index')
            ->with('success', 'Category created successfully.');
    }

    public function update(UpdateCategoryRequest $request, Category $category): RedirectResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($category, $validated): void {
            $lockedCategory = Category::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();

            if (
                DemoMode::isProtectedMasterCode('categories', $lockedCategory->code)
                && mb_strtoupper(trim($lockedCategory->code)) !== mb_strtoupper(trim((string) $validated['code']))
            ) {
                throw ValidationException::withMessages([
                    'code' => DemoMode::PROTECTED_MASTER_CODE_MESSAGE,
                ]);
            }

            $lockedCategory->update($validated);
        });

        return redirect()->route('master.categories.index')
            ->with('success', 'Category updated successfully.');
    }

    public function toggleStatus(Category $category): RedirectResponse
    {
        $nextState = DB::transaction(function () use ($category): bool {
            if (DemoMode::isEnabled() && DB::getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['demo-active:categories']);
            }

            $lockedCategory = Category::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();

            if (DemoMode::isEnabled() && $lockedCategory->is_active) {
                if (DemoMode::isProtectedMasterCode('categories', $lockedCategory->code)) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::PROTECTED_MASTER_DEACTIVATE_MESSAGE,
                    ]);
                }

                if (Category::query()->where('is_active', true)->orderBy('id')->limit(2)->lockForUpdate()->get(['id'])->count() <= 1) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::lastActiveMessage('category'),
                    ]);
                }
            }

            $nextState = ! $lockedCategory->is_active;
            $lockedCategory->update(['is_active' => $nextState]);

            return $nextState;
        });

        return redirect()->route('master.categories.index')
            ->with('success', $nextState ? 'Category activated.' : 'Category deactivated.');
    }
}
