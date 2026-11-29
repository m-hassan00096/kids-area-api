<?php

namespace Modules\People\Support;

final class FamilyPermissions
{
    public const CATALOGUE = [
        'people.children.index' => 'عرض قائمة الأطفال',
        'people.children.show' => 'عرض تفاصيل الطفل',
        'people.children.store' => 'تسجيل طفل',
        'people.children.update' => 'تعديل بيانات الطفل',
        'people.children.delete' => 'حذف طفل',
        'people.children.change_status' => 'تغيير حالة الطفل',
        'people.children.change_guardian' => 'تغيير ولي أمر الطفل',
        'people.guardians.update' => 'تعديل بيانات ولي الأمر',
        'people.guardians.change_status' => 'تغيير حالة ولي الأمر',
    ];

    public const RECEPTION = [
        'people.children.index',
        'people.children.show',
        'people.children.store',
        'people.children.update',
        'people.guardians.update',
    ];

    public static function keys(): array
    {
        return array_keys(self::CATALOGUE);
    }
}
