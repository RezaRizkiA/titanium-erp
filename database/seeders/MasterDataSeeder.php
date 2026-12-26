<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

class MasterDataSeeder extends Seeder
{
    public function run(): void
    {
        $warehouses = $this->seedWarehouses();
        $categories = $this->seedCategories();
        $uoms = $this->seedUoms();

        $this->seedProducts($categories, $uoms);
        $this->seedSuppliers();
        $this->seedCustomers();
        $this->syncDemoUserWarehouseScopes($warehouses);
    }

    /**
     * @return array<string, Warehouse>
     */
    private function seedWarehouses(): array
    {
        $rows = [
            [
                'code' => 'WH-JKT-01',
                'name' => 'Jakarta Central Warehouse',
                'address' => 'Jl. Raya Industri Pulogadung Kav. 12, Jakarta Timur 13920',
                'phone' => '021-5550101',
                'pic_name' => 'Andi Wijaya',
                'is_active' => true,
            ],
            [
                'code' => 'WH-SBY-01',
                'name' => 'Surabaya Branch Warehouse',
                'address' => 'Jl. Rungkut Industri III No. 45, Surabaya 60293',
                'phone' => '031-8430202',
                'pic_name' => 'Bagus Santoso',
                'is_active' => true,
            ],
            [
                'code' => 'WH-BDG-01',
                'name' => 'Bandung Transit Warehouse',
                'address' => 'Jl. Soekarno-Hatta No. 712, Bandung 40292',
                'phone' => '022-7560303',
                'pic_name' => 'Dedi Kurniawan',
                'is_active' => false,
            ],
        ];

        $result = [];

        foreach ($rows as $row) {
            $result[$row['code']] = Warehouse::query()->updateOrCreate(
                ['code' => $row['code']],
                $row,
            );
        }

        return $result;
    }

    /**
     * @return array<string, Category>
     */
    private function seedCategories(): array
    {
        $rows = [
            [
                'code' => 'CAT-ELK',
                'name' => 'Electrical & Cables',
                'description' => 'Industrial power cables, conduit accessories, and panel components.',
                'is_active' => true,
            ],
            [
                'code' => 'CAT-FST',
                'name' => 'Industrial Fasteners',
                'description' => 'Bolts, nuts, anchors, and stainless steel hardware supplies.',
                'is_active' => true,
            ],
            [
                'code' => 'CAT-LUB',
                'name' => 'Lubricants & Chemicals',
                'description' => 'Hydraulic oils, greases, degreasers, and maintenance chemicals.',
                'is_active' => true,
            ],
            [
                'code' => 'CAT-PPE',
                'name' => 'Safety Equipment',
                'description' => 'Personal protective equipment for manufacturing and construction sites.',
                'is_active' => true,
            ],
            [
                'code' => 'CAT-PLB',
                'name' => 'Plumbing & Valves',
                'description' => 'Legacy industrial piping and brass valve product line (discontinued).',
                'is_active' => false,
            ],
        ];

        $result = [];

        foreach ($rows as $row) {
            $result[$row['code']] = Category::query()->updateOrCreate(
                ['code' => $row['code']],
                $row,
            );
        }

        return $result;
    }

    /**
     * @return array<string, Uom>
     */
    private function seedUoms(): array
    {
        $rows = [
            ['code' => 'PCS', 'name' => 'Pieces', 'is_active' => true],
            ['code' => 'BOX', 'name' => 'Box', 'is_active' => true],
            ['code' => 'DRUM', 'name' => 'Drum', 'is_active' => true],
            ['code' => 'ROLL', 'name' => 'Roll', 'is_active' => true],
            ['code' => 'SET', 'name' => 'Set', 'is_active' => true],
        ];

        $result = [];

        foreach ($rows as $row) {
            $result[$row['code']] = Uom::query()->updateOrCreate(
                ['code' => $row['code']],
                $row,
            );
        }

        return $result;
    }

    /**
     * @param  array<string, Category>  $categories
     * @param  array<string, Uom>  $uoms
     */
    private function seedProducts(array $categories, array $uoms): void
    {
        $rows = [
            [
                'sku' => 'ELK-CBL-NYM315',
                'name' => 'NYM Cable 3x1.5 mm (100m)',
                'category' => 'CAT-ELK',
                'uom' => 'ROLL',
                'purchase_price' => 685000.00,
                'selling_price' => 815000.00,
                'min_stock' => 25,
                'description' => 'Copper conductor power cable suitable for dry and damp industrial installations.',
                'is_active' => true,
            ],
            [
                'sku' => 'ELK-CBL-NYY425',
                'name' => 'NYY Cable 4x2.5 mm (100m)',
                'category' => 'CAT-ELK',
                'uom' => 'ROLL',
                'purchase_price' => 1450000.00,
                'selling_price' => 1720000.00,
                'min_stock' => 15,
                'description' => 'Heavy-duty PVC insulated underground power cable.',
                'is_active' => true,
            ],
            [
                'sku' => 'ELK-MCB-1P16',
                'name' => 'Miniature Circuit Breaker 1P 16A',
                'category' => 'CAT-ELK',
                'uom' => 'PCS',
                'purchase_price' => 42000.00,
                'selling_price' => 58000.00,
                'min_stock' => 100,
                'description' => 'DIN rail mounted thermal-magnetic circuit breaker, 6kA breaking capacity.',
                'is_active' => true,
            ],
            [
                'sku' => 'FST-BLT-M12SS',
                'name' => 'Hex Bolt M12x50 Stainless 304 (100 pcs)',
                'category' => 'CAT-FST',
                'uom' => 'BOX',
                'purchase_price' => 285000.00,
                'selling_price' => 345000.00,
                'min_stock' => 30,
                'description' => 'Corrosion-resistant metric hex bolts for outdoor structural assemblies.',
                'is_active' => true,
            ],
            [
                'sku' => 'FST-ANC-M10ZN',
                'name' => 'Expansion Anchor Bolt M10x100 (50 pcs)',
                'category' => 'CAT-FST',
                'uom' => 'BOX',
                'purchase_price' => 165000.00,
                'selling_price' => 210000.00,
                'min_stock' => 40,
                'description' => 'Zinc-plated steel wedge anchors for concrete mounting.',
                'is_active' => true,
            ],
            [
                'sku' => 'LUB-HYD-ISO46',
                'name' => 'Hydraulic Oil ISO VG 46 (200L)',
                'category' => 'CAT-LUB',
                'uom' => 'DRUM',
                'purchase_price' => 4850000.00,
                'selling_price' => 5650000.00,
                'min_stock' => 8,
                'description' => 'Anti-wear hydraulic fluid formulated for industrial presses and excavators.',
                'is_active' => true,
            ],
            [
                'sku' => 'LUB-GRS-EP2',
                'name' => 'Multi-Purpose Lithium Grease EP2 (180kg)',
                'category' => 'CAT-LUB',
                'uom' => 'DRUM',
                'purchase_price' => 5200000.00,
                'selling_price' => 6100000.00,
                'min_stock' => 5,
                'description' => 'Extreme-pressure bearing grease for high-load machinery.',
                'is_active' => true,
            ],
            [
                'sku' => 'PPE-HLM-IND',
                'name' => 'Industrial Safety Helmet V-Gard',
                'category' => 'CAT-PPE',
                'uom' => 'PCS',
                'purchase_price' => 62000.00,
                'selling_price' => 89000.00,
                'min_stock' => 80,
                'description' => 'HDPE shell safety helmet with ratchet suspension harness.',
                'is_active' => true,
            ],
            [
                'sku' => 'PPE-KIT-STD',
                'name' => 'Standard Site Safety Kit (Helmet, Vest, Gloves)',
                'category' => 'CAT-PPE',
                'uom' => 'SET',
                'purchase_price' => 145000.00,
                'selling_price' => 195000.00,
                'min_stock' => 35,
                'description' => 'Bundled PPE starter set for project contractors and field technicians.',
                'is_active' => true,
            ],
            [
                'sku' => 'PLB-VLV-BRS25',
                'name' => 'Brass Gate Valve 1 Inch (Discontinued)',
                'category' => 'CAT-PLB',
                'uom' => 'PCS',
                'purchase_price' => 118000.00,
                'selling_price' => 152000.00,
                'min_stock' => 0,
                'description' => 'Legacy brass gate valve retained inactive for historical catalog reference.',
                'is_active' => false,
            ],
        ];

        foreach ($rows as $row) {
            Product::query()->updateOrCreate(
                ['sku' => $row['sku']],
                [
                    'name' => $row['name'],
                    'category_id' => $categories[$row['category']]->id,
                    'uom_id' => $uoms[$row['uom']]->id,
                    'purchase_price' => $row['purchase_price'],
                    'selling_price' => $row['selling_price'],
                    'min_stock' => $row['min_stock'],
                    'description' => $row['description'],
                    'is_active' => $row['is_active'],
                ],
            );
        }
    }

    private function seedSuppliers(): void
    {
        $rows = [
            [
                'code' => 'SUP-001',
                'name' => 'PT Kabel Prima Nusantara',
                'contact_person' => 'Antonius Wijaya',
                'email' => 'sales@kabelprima.co.id',
                'phone' => '021-5401122',
                'address' => 'Jl. Daan Mogot Km. 18, Jakarta Barat',
                'tax_id' => '01.345.678.9-032.000',
                'payment_terms_days' => 30,
                'notes' => 'Primary electrical cable manufacturer and distributor.',
                'is_active' => true,
            ],
            [
                'code' => 'SUP-002',
                'name' => 'PT Baut Baja Perkasa',
                'contact_person' => 'Rina Marlina',
                'email' => 'order@bautbajaperkasa.co.id',
                'phone' => '031-7492233',
                'address' => 'Jl. Margomulyo Industri Kav. 8, Surabaya',
                'tax_id' => '02.456.789.0-604.000',
                'payment_terms_days' => 14,
                'notes' => 'Bulk industrial fasteners and anchor bolts.',
                'is_active' => true,
            ],
            [
                'code' => 'SUP-003',
                'name' => 'PT Pelumas Energi Mandiri',
                'contact_person' => 'Yusuf Hakim',
                'email' => 'b2b@pelumasenergi.co.id',
                'phone' => '021-8934455',
                'address' => 'Kawasan Industri Jababeka II, Cikarang, Bekasi',
                'tax_id' => '03.567.890.1-413.000',
                'payment_terms_days' => 45,
                'notes' => 'Contract pricing for hydraulic oils and industrial grease.',
                'is_active' => true,
            ],
            [
                'code' => 'SUP-004',
                'name' => 'CV Proteksi Karya Sentosa',
                'contact_person' => 'Lia Kusmawati',
                'email' => 'admin@proteksikarya.co.id',
                'phone' => '022-6015566',
                'address' => 'Jl. Cibabat No. 114, Cimahi, Jawa Barat',
                'tax_id' => '04.678.901.2-421.000',
                'payment_terms_days' => 0,
                'notes' => 'Inactive spot supplier (cash-on-delivery terms only).',
                'is_active' => false,
            ],
        ];

        foreach ($rows as $row) {
            Supplier::query()->updateOrCreate(
                ['code' => $row['code']],
                $row,
            );
        }
    }

    private function seedCustomers(): void
    {
        $rows = [
            [
                'code' => 'CUST-001',
                'name' => 'PT Konstruksi Sinar Abadi',
                'contact_person' => 'Irwan Setiawan',
                'email' => 'procurement@sinarabadi.co.id',
                'phone' => '021-5790101',
                'address' => 'Jl. TB Simatupang Kav. 88, Jakarta Selatan',
                'tax_id' => '01.901.234.5-015.000',
                'payment_terms_days' => 60,
                'credit_limit' => 500000000.00,
                'notes' => 'Tier-1 commercial construction contractor.',
                'is_active' => true,
            ],
            [
                'code' => 'CUST-002',
                'name' => 'PT Manufaktur Delta Presisi',
                'contact_person' => 'Maya Puspita',
                'email' => 'purchasing@deltapresisi.co.id',
                'phone' => '021-8980202',
                'address' => 'MM2100 Industrial Town Blok C-5, Bekasi',
                'tax_id' => '02.912.345.6-414.000',
                'payment_terms_days' => 30,
                'credit_limit' => 250000000.00,
                'notes' => 'Recurring monthly orders for lubricants and fasteners.',
                'is_active' => true,
            ],
            [
                'code' => 'CUST-003',
                'name' => 'CV Teknik Surya Gemilang',
                'contact_person' => 'Hadi Susanto',
                'email' => 'orders@suryagemilang.co.id',
                'phone' => '031-5940303',
                'address' => 'Jl. Kenjeran No. 210, Surabaya',
                'tax_id' => '03.923.456.7-609.000',
                'payment_terms_days' => 14,
                'credit_limit' => 75000000.00,
                'notes' => 'Regional electrical reseller in East Java.',
                'is_active' => true,
            ],
            [
                'code' => 'CUST-004',
                'name' => 'UD Karya Teknik Mandiri',
                'contact_person' => 'Eko Prasetyo',
                'email' => 'eko@karyateknik.test',
                'phone' => '021-4680404',
                'address' => 'Jl. Raya Bekasi Km. 21, Jakarta Timur',
                'tax_id' => '04.934.567.8-003.000',
                'payment_terms_days' => 0,
                'credit_limit' => 0.00,
                'notes' => 'Cash-on-delivery (COD) walk-in trade account.',
                'is_active' => true,
            ],
            [
                'code' => 'CUST-005',
                'name' => 'PT Mitra Logistik Cakrawala',
                'contact_person' => 'Surya Darma',
                'email' => 'ap@mitralogistik.co.id',
                'phone' => '022-7300505',
                'address' => 'Jl. Buah Batu No. 165, Bandung',
                'tax_id' => '05.945.678.9-424.000',
                'payment_terms_days' => 30,
                'credit_limit' => 50000000.00,
                'notes' => 'Account suspended pending credit review.',
                'is_active' => false,
            ],
        ];

        foreach ($rows as $row) {
            Customer::query()->updateOrCreate(
                ['code' => $row['code']],
                $row,
            );
        }
    }

    /**
     * @param  array<string, Warehouse>  $warehouses
     */
    private function syncDemoUserWarehouseScopes(array $warehouses): void
    {
        $allAccessEmails = [
            'admin@titanium-erp.test',
            'manager@titanium-erp.test',
            'purchasing@titanium-erp.test',
            'sales@titanium-erp.test',
            'finance@titanium-erp.test',
            'newstaff@titanium-erp.test',
        ];

        foreach ($allAccessEmails as $email) {
            $user = User::query()->where('email', $email)->first();

            if (! $user) {
                continue;
            }

            $user->forceFill(['has_all_warehouse_access' => true])->save();
            $user->warehouses()->sync([]);
        }

        $scopedAssignments = [
            'warehouse@titanium-erp.test' => ['WH-JKT-01'],
            'inactive@titanium-erp.test' => ['WH-SBY-01'],
        ];

        foreach ($scopedAssignments as $email => $codes) {
            $user = User::query()->where('email', $email)->first();

            if (! $user) {
                continue;
            }

            $warehouseIds = collect($codes)
                ->map(fn (string $code): int => $warehouses[$code]->id)
                ->all();

            $user->forceFill(['has_all_warehouse_access' => false])->save();
            $user->warehouses()->sync($warehouseIds);
        }
    }
}
