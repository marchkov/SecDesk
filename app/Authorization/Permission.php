<?php

declare(strict_types=1);

namespace SecDesk\Authorization;

/**
 * Permission catalogue for current and future modules.
 * Unfinished modules keep permissions defined but UI/routes stay unpublished.
 */
final class Permission
{
    public const DASHBOARD_VIEW = 'dashboard.view';
    public const PROFILE_MANAGE = 'profile.manage';

    public const ADMIN_USERS_MANAGE = 'admin.users.manage';
    public const ADMIN_SETTINGS_MANAGE = 'admin.settings.manage';
    public const ADMIN_AUDIT_READ = 'admin.audit.read';
    public const ADMIN_DATABASE_READ = 'admin.database.read';
    public const ADMIN_UPDATES_MANAGE = 'admin.updates.manage';

    // Future roadmap modules (not exposed in 0.1.0 UI)
    public const SCANS_IMPORT = 'scans.import';
    public const FINDINGS_MANAGE = 'findings.manage';
    public const FINDINGS_READ = 'findings.read';
    public const TASKS_MANAGE = 'tasks.manage';
    public const REPORTS_EXPORT = 'reports.export';
    public const INTEGRATIONS_MANAGE = 'integrations.manage';

    /**
     * @return array<string, list<string>>
     */
    public static function map(): array
    {
        $readOps = [
            self::DASHBOARD_VIEW,
            self::PROFILE_MANAGE,
            self::FINDINGS_READ,
            self::REPORTS_EXPORT,
        ];

        $techOps = array_merge($readOps, [
            self::SCANS_IMPORT,
            self::FINDINGS_MANAGE,
            self::TASKS_MANAGE,
        ]);

        $adminOps = array_merge($techOps, [
            self::ADMIN_USERS_MANAGE,
            self::ADMIN_SETTINGS_MANAGE,
            self::ADMIN_AUDIT_READ,
            self::ADMIN_DATABASE_READ,
            self::ADMIN_UPDATES_MANAGE,
            self::INTEGRATIONS_MANAGE,
        ]);

        return [
            Role::ADMIN => $adminOps,
            Role::TECHNICIAN => $techOps,
            Role::VIEWER => $readOps,
        ];
    }
}
