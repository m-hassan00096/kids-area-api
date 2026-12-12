<?php

namespace Tests\Support;

final class ClassExceptionFixtureMigrations
{
    // Explicit legacy checkpoint until full F04 integration is verified. Never
    // let a historical fixture implicitly migrate through a later feature.
    public const LEGACY = [
        'Modules/Identity/database/migrations/2026_11_25_000001_create_users_table.php',
        'Modules/Identity/database/migrations/2026_11_25_000002_create_permission_tables.php',
        'Modules/Identity/database/migrations/2026_11_25_000003_enforce_single_staff_role.php',
        'Modules/Identity/database/migrations/2026_11_25_000004_add_auth_version_to_users.php',
        'Modules/Identity/database/migrations/2026_11_25_000005_create_sessions_table.php',
        'Modules/Identity/database/migrations/2026_11_25_000006_create_identity_login_throttles_table.php',
        'Modules/Identity/database/migrations/2026_11_25_000007_add_avatar_key_to_users.php',
        'Modules/Identity/database/migrations/2026_11_26_000008_remove_alias_name_from_roles.php',
        'Modules/Identity/database/migrations/2026_11_26_000009_create_identity_feature_provisions_table.php',
        'Modules/Activities/database/migrations/2026_11_26_000010_create_activities_table.php',
        'Modules/People/database/migrations/2026_11_28_000011_create_customers_table.php',
        'Modules/People/database/migrations/2026_11_29_000012_create_guardians_table.php',
        'Modules/People/database/migrations/2026_11_29_000013_create_children_table.php',
        'Modules/Employees/database/migrations/2026_11_30_000014_create_jobs_table.php',
        'Modules/Employees/database/migrations/2026_11_30_000015_create_employees_table.php',
        'Modules/Employees/database/migrations/2026_11_30_000016_create_employment_contracts_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000017_create_activity_groups_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000018_create_activity_group_trainers_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000019_create_activity_group_schedules_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000020_create_activity_classes_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000021_create_activity_class_trainers_table.php',
    ];

    public const EXCEPTIONS = [
        'Modules/Activities/database/migrations/2026_12_09_000022_add_activity_class_revision.php',
        'Modules/Activities/database/migrations/2026_12_09_000023_create_activity_class_changes_table.php',
        'Modules/Activities/database/migrations/2026_12_09_000024_create_activity_class_change_trainers_table.php',
        'Modules/Activities/database/migrations/2026_12_09_000025_create_activity_class_command_receipts_table.php',
    ];

    public const LEGACY_TABLES = [
        'activities',
        'activity_class_trainers',
        'activity_classes',
        'activity_group_schedules',
        'activity_group_trainers',
        'activity_groups',
        'children',
        'customers',
        'employees',
        'employment_contracts',
        'guardians',
        'identity_feature_provisions',
        'identity_login_throttles',
        'jobs',
        'migrations',
        'model_has_permissions',
        'model_has_roles',
        'permissions',
        'role_has_permissions',
        'roles',
        'sessions',
        'users',
    ];

    public const EXCEPTION_TABLES = [
        'activity_class_changes',
        'activity_class_change_trainers',
        'activity_class_command_receipts',
    ];

    public static function full(): array
    {
        return [...self::LEGACY, ...self::EXCEPTIONS];
    }
}
