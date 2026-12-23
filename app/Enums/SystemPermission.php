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
        ];
    }
}
