<?php

return [
    'employee_referenced' => 'لا يمكن حذف الموظف لوجود حساب دخول مرتبط به.',
    'job_created' => 'تم إضافة الوظيفة بنجاح.',
    'job_updated' => 'تم تعديل الوظيفة بنجاح.',
    'job_deleted' => 'تم حذف الوظيفة بنجاح.',
    'employee_created' => 'تم إضافة الموظف بنجاح.',
    'employee_updated' => 'تم تعديل الموظف بنجاح.',
    'employee_deleted' => 'تم حذف الموظف بنجاح.',
    'job_referenced' => 'لا يمكن تعطيل الوظيفة أو حذفها لوجود موظفين مرتبطين بها.',
    'state_changed' => 'تغيرت بيانات الموظف. حدّث البيانات قبل إعادة المحاولة.',
    'inactive_account' => 'لا يمكن إنشاء أو تفعيل حساب دخول لموظف غير نشط.',
    'account_created' => 'تم إنشاء حساب الدخول بنجاح.',
    'account_updated' => 'تم تعديل حساب الدخول بنجاح.',
    'account_already_exists' => 'يوجد حساب دخول مرتبط بهذا الموظف بالفعل.',
    'enums' => [
        'compensation_type' => [
            'fixed_monthly' => 'راتب شهري ثابت',
            'per_class' => 'أجر بالحصة',
            'fixed_plus_class' => 'راتب ثابت + أجر بالحصة',
        ],
        'contract_status' => [
            'upcoming' => 'مستقبلي',
            'active' => 'ساري',
            'expired' => 'منتهي',
        ],
        'job_status' => [
            'inactive' => 'غير نشط',
            'active' => 'نشط',
        ],
        'employee_status' => [
            'inactive' => 'غير نشط',
            'active' => 'نشط',
        ],
        'attendance_type' => [
            'shift' => 'شيفت',
            'class' => 'حصص',
        ],
    ],
];
