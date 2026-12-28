<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\AuditLogger;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AuditLogViewerTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_log_viewer_enforces_permissions_filters_and_strict_read_only(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $finance = User::factory()->create(['is_active' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        Activity::query()->delete();

        AuditLogger::record(
            logName: 'User',
            event: 'updated',
            description: 'Updated staff profile',
            properties: [
                'ip_address' => '10.10.20.30',
                'user_agent' => 'TitaniumAuditBrowser/2.0',
            ],
            causer: $superAdmin,
            attributeChanges: [
                'old' => ['name' => 'Old Staff'],
                'attributes' => ['name' => 'New Staff'],
            ],
        );
        $targetLog = Activity::query()->where('description', 'Updated staff profile')->firstOrFail();
        Activity::query()->whereKey($targetLog->id)->update(['created_at' => '2026-12-15 10:00:00']);

        AuditLogger::record(
            logName: 'Role',
            event: 'created',
            description: 'Created auditor role',
            properties: [
                'ip_address' => '10.10.20.31',
                'user_agent' => 'ManagerAgent/1.0',
            ],
            causer: $manager,
            attributeChanges: [
                'old' => [],
                'attributes' => ['name' => 'Auditor'],
            ],
        );
        $roleLog = Activity::query()->where('description', 'Created auditor role')->firstOrFail();
        Activity::query()->whereKey($roleLog->id)->update(['created_at' => '2026-12-10 08:00:00']);

        AuditLogger::record(
            logName: 'Auth',
            event: 'login_blocked_inactive',
            description: 'Blocked inactive login',
            properties: [
                'ip_address' => '10.10.20.32',
                'user_agent' => 'SystemAgent/1.0',
            ],
        );
        $systemLog = Activity::query()->where('description', 'Blocked inactive login')->firstOrFail();
        Activity::query()->whereKey($systemLog->id)->update(['created_at' => '2026-12-20 14:30:00']);

        $this->actingAs($manager)
            ->get('/admin/audit-logs')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/audit-logs/Index')
                ->has('logs.data', 3)
                ->has('users')
                ->where('categories', ['User', 'Role', 'CompanyProfile', 'Auth', 'Warehouse', 'Category', 'Uom', 'Product', 'Supplier', 'Customer', 'StockTransfer', 'StockOpname', 'PurchaseOrder', 'GoodsReceipt', 'SupplierInvoice', 'SupplierInvoicePayment', 'SalesOrder', 'DeliveryOrder', 'SalesInvoice', 'CustomerPayment'])
                ->where('logs.data.0.causer_name', 'System')
            );

        $this->actingAs($manager)
            ->get("/admin/audit-logs?category=User&causer_id={$superAdmin->id}&event=updated&date_from=2026-12-14&date_to=2026-12-16")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/audit-logs/Index')
                ->has('logs.data', 1)
                ->where('logs.data.0.id', $targetLog->id)
                ->where('logs.data.0.log_name', 'User')
                ->where('logs.data.0.event', 'updated')
                ->where('logs.data.0.description', 'Updated staff profile')
                ->where('logs.data.0.causer_name', $superAdmin->name)
                ->where('logs.data.0.ip_address', '10.10.20.30')
                ->where('logs.data.0.user_agent', 'TitaniumAuditBrowser/2.0')
                ->where('logs.data.0.old', ['name' => 'Old Staff'])
                ->where('logs.data.0.attributes', ['name' => 'New Staff'])
                ->where('filters.category', 'User')
                ->where('filters.causer_id', (string) $superAdmin->id)
                ->where('filters.event', 'updated')
                ->where('filters.date_from', '2026-12-14')
                ->where('filters.date_to', '2026-12-16')
            );

        $this->actingAs($finance)
            ->get('/admin/audit-logs')
            ->assertForbidden();

        $deleteStatus = $this->actingAs($superAdmin)
            ->delete("/admin/audit-logs/{$targetLog->id}")
            ->status();
        $this->assertContains($deleteStatus, [404, 405]);

        $putStatus = $this->actingAs($superAdmin)
            ->put("/admin/audit-logs/{$targetLog->id}", [
                'description' => 'Tampered description',
            ])
            ->status();
        $this->assertContains($putStatus, [404, 405]);

        $this->assertDatabaseHas('activity_log', [
            'id' => $targetLog->id,
            'description' => 'Updated staff profile',
        ]);
    }

    public function test_invalid_date_filters_do_not_crash_audit_log_viewer(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        Activity::query()->delete();

        AuditLogger::record(
            logName: 'User',
            event: 'updated',
            description: 'Updated staff profile',
            causer: $manager,
        );
        $log = Activity::query()->where('description', 'Updated staff profile')->firstOrFail();
        Activity::query()->whereKey($log->id)->update(['created_at' => '2026-12-15 10:00:00']);

        $this->actingAs($manager)
            ->get('/admin/audit-logs?date_from=not-a-date&date_to=2026-99-99')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/audit-logs/Index')
                ->has('logs.data', 1)
                ->where('filters.date_from', '')
                ->where('filters.date_to', '')
            );

        $this->actingAs($manager)
            ->get('/admin/audit-logs?date_from=2026-02-31&date_to=2026-12-31')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/audit-logs/Index')
                ->has('logs.data', 1)
                ->where('filters.date_from', '')
                ->where('filters.date_to', '2026-12-31')
            );

        $this->actingAs($manager)
            ->get('/admin/audit-logs?date_from=0000-01-01&date_to=0000-01-01')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/audit-logs/Index')
                ->has('logs.data', 1)
                ->where('filters.date_from', '')
                ->where('filters.date_to', '')
            );
    }
}
