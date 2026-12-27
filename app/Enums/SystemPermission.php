<?php

namespace App\Enums;

enum SystemPermission: string
{
    case UsersView = 'users.view';
    case UsersCreate = 'users.create';
    case UsersUpdate = 'users.update';

    case RolesView = 'roles.view';
    case RolesManage = 'roles.manage';
    case CompanyProfileView = 'company-profile.view';
    case CompanyProfileUpdate = 'company-profile.update';
    case AuditLogsView = 'audit-logs.view';

    case WarehousesView = 'warehouses.view';
    case WarehousesCreate = 'warehouses.create';
    case WarehousesUpdate = 'warehouses.update';

    case CategoriesView = 'categories.view';
    case CategoriesCreate = 'categories.create';
    case CategoriesUpdate = 'categories.update';

    case UomsView = 'uoms.view';
    case UomsCreate = 'uoms.create';
    case UomsUpdate = 'uoms.update';

    case ProductsView = 'products.view';
    case ProductsCreate = 'products.create';
    case ProductsUpdate = 'products.update';

    case SuppliersView = 'suppliers.view';
    case SuppliersCreate = 'suppliers.create';
    case SuppliersUpdate = 'suppliers.update';

    case CustomersView = 'customers.view';
    case CustomersCreate = 'customers.create';
    case CustomersUpdate = 'customers.update';
    case CustomersManageCredit = 'customers.manage-credit';

    case InventoryStocksView = 'inventory-stocks.view';
    case StockMovementsView = 'stock-movements.view';

    case StockTransfersView = 'stock-transfers.view';
    case StockTransfersCreate = 'stock-transfers.create';
    case StockTransfersShip = 'stock-transfers.ship';
    case StockTransfersReceive = 'stock-transfers.receive';
    case StockTransfersCancelInTransit = 'stock-transfers.cancel-in-transit';

    case StockOpnamesView = 'stock-opnames.view';
    case StockOpnamesCreate = 'stock-opnames.create';
    case StockOpnamesApprove = 'stock-opnames.approve';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return array<string, list<array{name: string, label: string}>> */
    public static function grouped(): array
    {
        return [
            'Users' => [
                ['name' => self::UsersView->value, 'label' => 'View Staff'],
                ['name' => self::UsersCreate->value, 'label' => 'Create Staff'],
                ['name' => self::UsersUpdate->value, 'label' => 'Update Staff & Reset Password'],
            ],
            'Roles' => [
                ['name' => self::RolesView->value, 'label' => 'View Roles'],
                ['name' => self::RolesManage->value, 'label' => 'Manage Roles & Permissions'],
            ],
            'Company Profile' => [
                ['name' => self::CompanyProfileView->value, 'label' => 'View Company Profile'],
                ['name' => self::CompanyProfileUpdate->value, 'label' => 'Update Company Profile'],
            ],
            'Audit Logs' => [
                ['name' => self::AuditLogsView->value, 'label' => 'View Audit Logs'],
            ],
            'Warehouses' => [
                ['name' => self::WarehousesView->value, 'label' => 'View Warehouses'],
                ['name' => self::WarehousesCreate->value, 'label' => 'Create Warehouses'],
                ['name' => self::WarehousesUpdate->value, 'label' => 'Update Warehouses & Toggle Status'],
            ],
            'Categories' => [
                ['name' => self::CategoriesView->value, 'label' => 'View Categories'],
                ['name' => self::CategoriesCreate->value, 'label' => 'Create Categories'],
                ['name' => self::CategoriesUpdate->value, 'label' => 'Update Categories & Toggle Status'],
            ],
            'Units of Measure' => [
                ['name' => self::UomsView->value, 'label' => 'View Units of Measure'],
                ['name' => self::UomsCreate->value, 'label' => 'Create Units of Measure'],
                ['name' => self::UomsUpdate->value, 'label' => 'Update Units of Measure & Toggle Status'],
            ],
            'Products' => [
                ['name' => self::ProductsView->value, 'label' => 'View Products'],
                ['name' => self::ProductsCreate->value, 'label' => 'Create Products'],
                ['name' => self::ProductsUpdate->value, 'label' => 'Update Products & Toggle Status'],
            ],
            'Suppliers' => [
                ['name' => self::SuppliersView->value, 'label' => 'View Suppliers'],
                ['name' => self::SuppliersCreate->value, 'label' => 'Create Suppliers'],
                ['name' => self::SuppliersUpdate->value, 'label' => 'Update Suppliers & Toggle Status'],
            ],
            'Customers' => [
                ['name' => self::CustomersView->value, 'label' => 'View Customers'],
                ['name' => self::CustomersCreate->value, 'label' => 'Create Customers'],
                ['name' => self::CustomersUpdate->value, 'label' => 'Update Customer Basic Profile & Toggle Status'],
                ['name' => self::CustomersManageCredit->value, 'label' => 'Manage Customer Credit Limit & Payment Terms'],
            ],
            'Inventory Stocks' => [
                ['name' => self::InventoryStocksView->value, 'label' => 'View Stock Balances & Valuation'],
            ],
            'Stock Movements' => [
                ['name' => self::StockMovementsView->value, 'label' => 'View Stock Card (Movements)'],
            ],
            'Stock Transfers' => [
                ['name' => self::StockTransfersView->value, 'label' => 'View Stock Transfers'],
                ['name' => self::StockTransfersCreate->value, 'label' => 'Create, Edit & Cancel Draft Transfers'],
                ['name' => self::StockTransfersShip->value, 'label' => 'Ship Stock Transfers'],
                ['name' => self::StockTransfersReceive->value, 'label' => 'Receive Stock Transfers'],
                ['name' => self::StockTransfersCancelInTransit->value, 'label' => 'Cancel In-Transit Stock Transfers'],
            ],
            'Stock Opnames' => [
                ['name' => self::StockOpnamesView->value, 'label' => 'View Stock Opnames'],
                ['name' => self::StockOpnamesCreate->value, 'label' => 'Create, Edit, Cancel & Submit Stock Opnames'],
                ['name' => self::StockOpnamesApprove->value, 'label' => 'Approve & Reject Stock Opnames'],
            ],
        ];
    }
}
