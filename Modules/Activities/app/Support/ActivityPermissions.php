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

    public const CLASS_CATALOGUE = [
        'activities.classes.index' => 'عرض قائمة حصص الأنشطة',
        'activities.classes.show' => 'عرض تفاصيل حصة النشاط',
        'activities.classes.store' => 'تسجيل حصة نشاط مجدولة',
        'activities.classes.synchronize' => 'مزامنة حصص مجموعة النشاط',
    ];

    public const CLASS_RECEPTION = [
        'activities.classes.index',
        'activities.classes.show',
        'activities.classes.store',
        'activities.classes.synchronize',
    ];

    public const EXCEPTION_CATALOGUE = [
        'activities.classes.store_exceptional' => 'إضافة حصة نشاط استثنائية',
        'activities.classes.reschedule' => 'تغيير موعد حصة النشاط',
        'activities.classes.substitute' => 'تغيير مدربي حصة النشاط',
        'activities.classes.cancel' => 'إلغاء حصة النشاط',
    ];

    public static function exceptionKeys(): array
    {
        return array_keys(self::EXCEPTION_CATALOGUE);
    }

    public static function classKeys(): array
    {
        return array_keys(self::CLASS_CATALOGUE);
    }

    public static function groupKeys(): array
    {
        return array_keys(self::GROUP_CATALOGUE);
    }

    public static function keys(): array
    {
        return array_keys(self::CATALOGUE);
    }
}
