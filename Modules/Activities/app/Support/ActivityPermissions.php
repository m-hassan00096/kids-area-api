<?php

namespace Modules\Activities\Support;

final class ActivityPermissions
{
    public const CATALOGUE = [
        'activities.index' => 'عرض قائمة الأنشطة',
        'activities.show' => 'عرض تفاصيل النشاط',
        'activities.store' => 'إضافة نشاط',
        'activities.update' => 'تعديل نشاط',
        'activities.delete' => 'حذف نشاط',
    ];

    public const RECEPTION = ['activities.index', 'activities.show'];

    public const GROUP_CATALOGUE = [
        'activities.groups.index' => 'عرض مجموعات الأنشطة',
        'activities.groups.show' => 'تفاصيل مجموعة النشاط',
        'activities.groups.store' => 'إنشاء مجموعة نشاط',
        'activities.groups.update' => 'تعديل مجموعة نشاط',
        'activities.groups.delete' => 'حذف مجموعة نشاط',
    ];

    public const GROUP_RECEPTION = ['activities.groups.index', 'activities.groups.show'];

    public static function groupKeys(): array
    {
        return array_keys(self::GROUP_CATALOGUE);
    }

    public static function keys(): array
    {
        return array_keys(self::CATALOGUE);
    }
}
