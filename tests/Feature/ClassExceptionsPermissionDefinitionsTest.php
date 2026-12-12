<?php

namespace Tests\Feature;

use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Services\ActivitiesClassesActivation;
use Modules\Identity\Services\ActivitiesClassExceptionsActivation;
use Modules\Identity\Services\ActivitiesGroupsActivation;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Support\PermissionCatalogue;
use PHPUnit\Framework\TestCase;

final class ClassExceptionsPermissionDefinitionsTest extends TestCase
{
    public function test_four_independent_exception_definitions_extend_only_the_full_catalogue(): void
    {
        $expected = [
            'activities.classes.store_exceptional' => 'إضافة حصة نشاط استثنائية',
            'activities.classes.reschedule' => 'تغيير موعد حصة النشاط',
            'activities.classes.substitute' => 'تغيير مدربي حصة النشاط',
            'activities.classes.cancel' => 'إلغاء حصة النشاط',
        ];
        $legacy = PermissionCatalogue::definitions(includeClassExceptions: false);
        $full = PermissionCatalogue::definitions(includeClassExceptions: true);

        $this->assertCount(52, $legacy);
        $this->assertCount(56, $full);
        $this->assertSame($full, PermissionCatalogue::definitions());
        $this->assertSame(array_keys($full), PermissionCatalogue::keys());
        $this->assertSame($expected, ActivityPermissions::EXCEPTION_CATALOGUE);
        $this->assertSame(array_keys($expected), ActivityPermissions::exceptionKeys());
        $this->assertSame($legacy + $expected, $full);
        $this->assertSame(array_keys($full), PermissionCatalogue::keys(includeClassExceptions: true));
        $this->assertSame([], array_intersect(ActivityPermissions::exceptionKeys(), [...ActivityPermissions::keys(), ...ActivityPermissions::groupKeys(), ...ActivityPermissions::classKeys(), ...ActivityPermissions::CLASS_RECEPTION]));
        $this->assertCount(4, ActivityPermissions::classKeys());
        $this->assertCount(4, ActivityPermissions::CLASS_RECEPTION);
        $this->assertCount(9, EmployeesActivation::targetEssential());
        $this->assertSame([], array_intersect(ActivityPermissions::exceptionKeys(), EmployeesActivation::targetEssential()));
        $this->assertSame('activities.class-exceptions.v1', ActivitiesClassExceptionsActivation::FEATURE_KEY);
        $this->assertNotSame(ActivitiesClassesActivation::FEATURE_KEY, ActivitiesClassExceptionsActivation::FEATURE_KEY);
        $this->assertNotSame(ActivitiesGroupsActivation::FEATURE_KEY, ActivitiesClassExceptionsActivation::FEATURE_KEY);
    }
}
