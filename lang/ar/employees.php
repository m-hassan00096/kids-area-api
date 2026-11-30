<?php

return [
    'job_referenced' => 'لا يمكن تعطيل الوظيفة أو حذفها لوجود موظفين مرتبطين بها.',
    'state_changed' => 'تغيرت بيانات الموظف. حدّث البيانات قبل إعادة المحاولة.',
    'inactive_account' => 'لا يمكن إنشاء أو تفعيل حساب دخول لموظف غير نشط.',
    'account_already_exists' => 'يوجد حساب دخول مرتبط بهذا الموظف بالفعل.',
    'enums' => [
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
