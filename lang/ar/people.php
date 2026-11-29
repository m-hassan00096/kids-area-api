<?php

return [
    'customers' => [
        'created' => 'تم إضافة العميل بنجاح',
        'updated' => 'تم تعديل بيانات العميل بنجاح',
        'mobile_duplicate' => 'رقم الموبايل مسجل بالفعل.',
    ],
    'children' => [
        'created' => 'تم تسجيل الطفل بنجاح.',
        'updated' => 'تم تعديل بيانات الطفل بنجاح.',
        'deleted' => 'تم حذف الطفل بنجاح.',
        'status_changed' => 'تم تغيير حالة الطفل بنجاح.',
        'guardian_changed' => 'تم تغيير ولي أمر الطفل بنجاح.',
        'name_duplicate' => 'اسم الطفل مسجل بالفعل لنفس ولي الأمر.',
        'has_dependencies' => 'لا يمكن حذف الطفل لوجود ارتباطات مسجلة.',
    ],
    'guardians' => [
        'updated' => 'تم تعديل بيانات ولي الأمر بنجاح.',
        'status_changed' => 'تم تغيير حالة ولي الأمر بنجاح.',
        'phone_duplicate' => 'رقم تليفون ولي الأمر مسجل بالفعل.',
        'inactive' => 'ولي الأمر غير نشط.',
    ],
    'enums' => [
        'child_gender' => [
            'male' => 'ذكر',
            'female' => 'أنثى',
        ],
        'child_status' => [
            'inactive' => 'غير نشط',
            'active' => 'نشط',
        ],
        'guardian_status' => [
            'inactive' => 'غير نشط',
            'active' => 'نشط',
        ],
        'guardian_relationship' => [
            'father' => 'الأب',
            'mother' => 'الأم',
            'grandfather' => 'الجد',
            'grandmother' => 'الجدة',
            'brother' => 'الأخ',
            'sister' => 'الأخت',
            'paternal_uncle' => 'العم',
            'paternal_aunt' => 'العمة',
            'maternal_uncle' => 'الخال',
            'maternal_aunt' => 'الخالة',
            'other' => 'أخرى',
        ],
    ],
];
