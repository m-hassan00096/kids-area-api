<?php

return [
    'created' => 'تم إضافة النشاط بنجاح.',
    'updated' => 'تم تعديل النشاط بنجاح.',
    'deleted' => 'تم حذف النشاط بنجاح.',
    'name_duplicate' => 'اسم النشاط مستخدم بالفعل.',
    'group_local_time_conflict' => 'يتعذر تحديد وقت الحصة بدقة بسبب تغيير التوقيت المحلي. يرجى اختيار وقت آخر.',
    'group_effective_date_conflict' => 'لا يمكن تعديل الجدول في التاريخ المحدد دون التأثير على حصص سابقة أو بدأت. يرجى اختيار تاريخ مناسب.',
    'group_schedule_limit' => 'تجاوز الجدول الحد المسموح به للتغييرات المستقبلية.',
    'group_schedule_conflict' => 'يوجد تعارض بين مواعيد حصص المجموعة.',
    'trainer_schedule_conflict' => 'أحد المدربين المحددين مرتبط بحصة أخرى في نفس الوقت.',
    'group_generation_limit' => 'تجاوز عدد الحصص أو التعيينات الحد المسموح به للعملية.',
    'enums' => [
        'day_of_week' => [
            'sunday' => 'الأحد',
            'monday' => 'الاثنين',
            'tuesday' => 'الثلاثاء',
            'wednesday' => 'الأربعاء',
            'thursday' => 'الخميس',
            'friday' => 'الجمعة',
            'saturday' => 'السبت',
        ],
        'class_status' => [
            'scheduled' => 'مجدولة',
            'completed' => 'مكتملة',
            'cancelled' => 'ملغاة',
        ],
    ],
];
