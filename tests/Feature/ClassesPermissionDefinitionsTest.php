<?php

namespace Tests\Feature;

use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Services\ActivitiesClassesActivation;
use Modules\Identity\Services\ActivitiesGroupsActivation;
use Modules\Identity\Support\PermissionCatalogue;
use PHPUnit\Framework\TestCase;

final class ClassesPermissionDefinitionsTest extends TestCase
{
    public function test_four_independent_class_definitions_and_fixed_reception_defaults(): void
    {
        $expected = [
            'activities.classes.index' => 'عرض قائمة حصص الأنشطة',
            'activities.classes.show' => 'عرض تفاصيل حصة النشاط',
            'activities.classes.store' => 'تسجيل حصة نشاط مجدولة',
            'activities.classes.synchronize' => 'مزامنة حصص مجموعة النشاط',
        ];

        $this->assertSame($expected, ActivityPermissions::CLASS_CATALOGUE);
        $this->assertCount(52, PermissionCatalogue::definitions(includeClassExceptions: false));
        $this->assertSame($expected, array_intersect_key(PermissionCatalogue::definitions(includeClassExceptions: false), $expected));
        $this->assertSame(array_keys($expected), ActivityPermissions::classKeys());
        $this->assertSame(array_keys($expected), ActivityPermissions::CLASS_RECEPTION);
        $this->assertSame([], array_intersect(ActivityPermissions::classKeys(), [...ActivityPermissions::keys(), ...ActivityPermissions::groupKeys()]));
        $this->assertSame('activities.classes.v1', ActivitiesClassesActivation::FEATURE_KEY);
        $this->assertNotSame(ActivitiesGroupsActivation::FEATURE_KEY, ActivitiesClassesActivation::FEATURE_KEY);
    }
}
