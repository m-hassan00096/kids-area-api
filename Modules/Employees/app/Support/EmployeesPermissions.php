<?php

namespace Modules\Employees\Support;

final class EmployeesPermissions
{
    public const CATALOGUE = [
        'employees.jobs.index' => 'عرض قائمة الوظائف',
        'employees.jobs.show' => 'عرض تفاصيل الوظيفة',
        'employees.jobs.store' => 'إضافة وظيفة',
        'employees.jobs.update' => 'تعديل وظيفة',
        'employees.jobs.delete' => 'حذف وظيفة',
        'employees.employees.index' => 'عرض قائمة الموظفين',
        'employees.employees.show' => 'عرض تفاصيل الموظف',
        'employees.employees.store' => 'إضافة موظف',
        'employees.employees.update' => 'تعديل بيانات الموظف',
        'employees.employees.delete' => 'حذف موظف',
    ];

    // Keep the original Core grant set independent of contract activation.
    public const CONTRACT_CATALOGUE = [
        'employees.contracts.index' => 'عرض قائمة عقود الموظفين',
        'employees.contracts.show' => 'عرض تفاصيل عقد الموظف',
        'employees.contracts.store' => 'إضافة عقد موظف',
        'employees.contracts.update' => 'تعديل عقد موظف',
        'employees.contracts.delete' => 'حذف عقد موظف',
        'employees.contracts.terminate' => 'إنهاء عقد موظف',
    ];

    public const ESSENTIAL = [
        'employees.employees.index',
        'employees.employees.show',
        'employees.employees.store',
    ];

    public static function keys(): array
    {
        return array_keys(self::CATALOGUE);
    }

    public static function contractKeys(): array
    {
        return array_keys(self::CONTRACT_CATALOGUE);
    }
}
