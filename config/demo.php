<?php

return [
    'enabled' => filter_var(env('DEMO_MODE', false), FILTER_VALIDATE_BOOL),

    'reset_time' => (string) env('DEMO_RESET_TIME', '03:00'),

    'reset_timezone' => (string) env('DEMO_RESET_TIMEZONE', 'Asia/Jakarta'),

    'protected_emails' => [
        'admin@titanium-erp.test',
        'manager@titanium-erp.test',
        'purchasing@titanium-erp.test',
        'warehouse@titanium-erp.test',
        'sales@titanium-erp.test',
        'finance@titanium-erp.test',
        'newstaff@titanium-erp.test',
        'inactive@titanium-erp.test',
    ],

    'protected_master_codes' => [
        'warehouses' => ['WH-JKT-01', 'WH-SBY-01'],
        'categories' => ['CAT-ELK', 'CAT-FST', 'CAT-LUB', 'CAT-PPE'],
        'uoms' => ['PCS', 'BOX', 'DRUM', 'ROLL', 'SET'],
        'products' => [
            'ELK-CBL-NYM315',
            'ELK-CBL-NYY425',
            'ELK-MCB-1P16',
            'FST-BLT-M12SS',
            'FST-ANC-M10ZN',
            'LUB-HYD-ISO46',
            'LUB-GRS-EP2',
            'PPE-HLM-IND',
            'PPE-KIT-STD',
        ],
        'suppliers' => ['SUP-001', 'SUP-002', 'SUP-003'],
        'customers' => ['CUST-001', 'CUST-002', 'CUST-003', 'CUST-004'],
    ],

    'quotas' => [
        'warehouses' => 15,
        'products' => 200,
    ],

    'accounts' => [
        [
            'label' => 'Super Admin',
            'role' => 'Super Admin',
            'email' => 'admin@titanium-erp.test',
            'password' => 'password',
            'note' => 'Full system & executive access',
        ],
        [
            'label' => 'Operational Manager',
            'role' => 'Operational Manager',
            'email' => 'manager@titanium-erp.test',
            'password' => 'password',
            'note' => 'Approvals & cancellations',
        ],
        [
            'label' => 'Purchasing Lead',
            'role' => 'Purchasing',
            'email' => 'purchasing@titanium-erp.test',
            'password' => 'password',
            'note' => 'PO & master catalog',
        ],
        [
            'label' => 'Warehouse Supervisor',
            'role' => 'Warehouse',
            'email' => 'warehouse@titanium-erp.test',
            'password' => 'password',
            'note' => 'Scoped to WH-JKT-01',
        ],
        [
            'label' => 'Sales Executive',
            'role' => 'Sales',
            'email' => 'sales@titanium-erp.test',
            'password' => 'password',
            'note' => 'B2B sales orders',
        ],
        [
            'label' => 'Finance Officer',
            'role' => 'Finance',
            'email' => 'finance@titanium-erp.test',
            'password' => 'password',
            'note' => 'Credit terms, invoices & AR/AP',
        ],
        [
            'label' => 'New Staff',
            'role' => 'Sales',
            'email' => 'newstaff@titanium-erp.test',
            'password' => 'password',
            'note' => 'Temp Password Banner',
        ],
        [
            'label' => 'Inactive Staff',
            'role' => 'Warehouse',
            'email' => 'inactive@titanium-erp.test',
            'password' => 'password',
            'note' => 'Blocked Login Demo',
        ],
    ],
];
