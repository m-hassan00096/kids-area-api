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
    'contract_overlap' => 'يوجد عقد آخر متداخل مع فترة العقد المطلوبة.',
    'contract_confirmation_required' => 'يلزم تأكيد إنهاء العقد الحالي قبل إضافة العقد الجديد.',
    'contract_version_conflict' => 'تغيرت بيانات العقد. حدّث البيانات قبل إعادة المحاولة.',
    'contract_state_changed' => 'حالة العقد الحالية لا تسمح بهذه العملية.',
    'contract_employee_inactive' => 'لا يمكن إضافة عقد لموظف غير نشط أو تغيير شروط عقده.',
    'contract_employee_referenced' => 'لا يمكن حذف الموظف لوجود عقود مرتبطة به.',
    'contract_created' => 'تم إضافة العقد بنجاح.',
    'contract_updated' => 'تم تعديل العقد بنجاح.',
    'contract_terminated' => 'تم إنهاء العقد بنجاح.',
    'contract_deleted' => 'تم حذف العقد بنجاح.',
    'trainer_not_eligible' => 'أحد المدربين المحددين غير مؤهل للعمل بنظام الحصص أو ليس لديه عقد ساري أو مستقبلي.',
    'trainer_contract_not_covered' => 'عقد أحد المدربين المحددين لا يغطي تاريخ إحدى الحصص المطلوبة.',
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
