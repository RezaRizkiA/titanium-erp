<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

class AuditLogController extends Controller
{
    /** @var list<string> */
    private const CATEGORIES = [
        'User',
        'Role',
        'CompanyProfile',
        'Auth',
        'Warehouse',
        'Category',
        'Uom',
        'Product',
        'Supplier',
        'Customer',
        'StockTransfer',
        'StockOpname',
        'PurchaseOrder',
        'GoodsReceipt',
        'SupplierInvoice',
        'SupplierInvoicePayment',
        'SalesOrder',
        'DeliveryOrder',
        'SalesInvoice',
        'CustomerPayment',
    ];

    public function index(Request $request): Response
    {
        abort_unless($request->user()?->hasAllWarehouseAccess(), 403, 'Audit logs are restricted to users with all-warehouses access.');

        $causerId = trim((string) $request->query('causer_id', ''));
        $category = trim((string) $request->query('category', ''));
        $event = trim((string) $request->query('event', ''));
        $dateFrom = $this->normalizeDateFilter((string) $request->query('date_from', ''));
        $dateTo = $this->normalizeDateFilter((string) $request->query('date_to', ''));

        $logs = Activity::query()
            ->with('causer')
            ->latest('id')
            ->when($causerId !== '' && ctype_digit($causerId), function ($query) use ($causerId): void {
                $query->where('causer_type', User::class)
                    ->where('causer_id', (int) $causerId);
            })
            ->when($category !== '', fn ($query) => $query->where('log_name', $category))
            ->when($event !== '', fn ($query) => $query->where('event', $event))
            ->when($dateFrom !== '', fn ($query) => $query->whereDate('created_at', '>=', $dateFrom))
            ->when($dateTo !== '', fn ($query) => $query->whereDate('created_at', '<=', $dateTo))
            ->paginate(20)
            ->withQueryString()
            ->through(function (Activity $log): array {
                $properties = $log->properties?->toArray() ?? [];
                $changes = $log->attribute_changes?->toArray() ?? [];
                $causer = $log->causer;

                return [
                    'id' => $log->id,
                    'created_at' => $log->created_at?->toIso8601String(),
                    'log_name' => $log->log_name,
                    'event' => $log->event,
                    'description' => $log->description,
                    'causer_name' => $causer !== null && isset($causer->name) ? (string) $causer->name : 'System',
                    'ip_address' => isset($properties['ip_address']) ? (string) $properties['ip_address'] : null,
                    'user_agent' => isset($properties['user_agent']) ? (string) $properties['user_agent'] : null,
                    'old' => is_array($changes['old'] ?? null) ? $changes['old'] : [],
                    'attributes' => is_array($changes['attributes'] ?? null) ? $changes['attributes'] : [],
                ];
            });

        $users = User::query()
            ->whereIn(
                'id',
                Activity::query()
                    ->where('causer_type', User::class)
                    ->whereNotNull('causer_id')
                    ->select('causer_id')
                    ->distinct(),
            )
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
            ])
            ->values()
            ->all();

        $events = Activity::query()
            ->whereNotNull('event')
            ->distinct()
            ->orderBy('event')
            ->pluck('event')
            ->values()
            ->all();

        return Inertia::render('admin/audit-logs/Index', [
            'logs' => $logs,
            'users' => $users,
            'categories' => self::CATEGORIES,
            'events' => $events,
            'filters' => [
                'causer_id' => $causerId,
                'category' => $category,
                'event' => $event,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }

    private function normalizeDateFilter(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return '';
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);

        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed || (int) $parsed->format('Y') < 1) {
            return '';
        }

        return $trimmed;
    }
}
