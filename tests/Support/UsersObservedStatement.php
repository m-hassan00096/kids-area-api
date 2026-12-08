<?php

namespace Tests\Support;

use PDOException;
use PDOStatement;
use SensitiveParameter;

/**
 * Test-only native PDO statement subclass. Record actual server error 1213
 * without exposing SQL, bindings, or exception messages. No synthetic error.
 */
class UsersObservedStatement extends PDOStatement
{
    protected function __construct() {}

    public function execute(#[SensitiveParameter] ?array $params = null): bool
    {
        $sql = strtolower(str_replace(chr(96), '', $this->queryString));
        $measure = (request()->attributes->get('_test_classes_write_performance') === true
            || in_array(request()->headers->get('X-Identity-Test-Mode'), ['users-performance', 'roles-performance', 'activity-performance', 'activity-performance-hold-update', 'customer-performance', 'customer-performance-hold-update', 'family-real-performance', 'family-real-performance-hold-update', 'employees-real-performance', 'employees-real-performance-hold-update'], true))
            && ! request()->attributes->has('_test_users_lock_acquired_ns')
            && str_contains($sql, 'from roles') && str_contains($sql, 'for update');
        $started = $measure ? hrtime(true) : null;
        try {
            $result = parent::execute($params);
            if ($result && $started !== null) {
                $acquired = hrtime(true);
                request()->attributes->set('_test_users_lock_acquired_ns', $acquired);
                request()->attributes->set('_test_users_lock_wait_ms', ($acquired - $started) / 1000000);
            }

            return $result;
        } catch (PDOException $exception) {
            $code = (int) ($exception->errorInfo[1] ?? 0);
            if ($started !== null && $code === 1205 && request()->attributes->get('_test_classes_write_performance') === true) {
                request()->attributes->set('_test_classes_failed_manager_wait_ms', (hrtime(true) - $started) / 1000000);
                request()->attributes->set('_test_classes_failed_manager_attempts', 1 + (int) request()->attributes->get('_test_classes_failed_manager_attempts', 0));
            }
            if (in_array(request()->headers->get('X-Identity-Test-Mode'), ['roles-action-deadlock', 'roles-action-duplicate', 'roles-action-timeout-restore'], true)
                && in_array($code, [1062, 1205, 1213], true)) {
                request()->attributes->set('_test_roles_mysql_code', $code);
                request()->attributes->set('_test_roles_mysql_count', 1 + (int) request()->attributes->get('_test_roles_mysql_count', 0));
            }
            if (in_array(request()->headers->get('X-Identity-Test-Mode'), ['activity-observe-mysql', 'activity-timeout-restore', 'groups-fault-native-unique', 'groups-fault-native-fk', 'classes-fault-occurrence-unique', 'classes-fault-link-unique', 'classes-fault-native-fk'], true)
                && in_array($code, [1062, 1205, 1213, 1452], true)) {
                request()->attributes->set('_test_activity_mysql_code', $code);
                request()->attributes->set('_test_activity_mysql_count', 1 + (int) request()->attributes->get('_test_activity_mysql_count', 0));
                if ($code === 1062 && str_starts_with((string) request()->headers->get('X-Identity-Test-Mode'), 'classes-fault-')
                    && preg_match("/ for key '([^']+)'\\z/", (string) ($exception->errorInfo[2] ?? ''), $match) === 1) {
                    // Allowlisted labels only; never echo native messages.
                    $key = match ($match[1]) {
                        'uq_ac_occurrence', 'activity_classes.uq_ac_occurrence' => 'occurrence',
                        'uq_act_class_employee', 'activity_class_trainers.uq_act_class_employee' => 'trainer-link',
                        default => 'other',
                    };
                    request()->attributes->set('_test_classes_constraint', $key);
                }
            }
            if (in_array(request()->headers->get('X-Identity-Test-Mode'), ['customer-observe-mysql', 'customer-timeout-restore', 'customer-fault-other-constraint'], true)
                && in_array($code, [1062, 1205, 1213, 3819], true)) {
                request()->attributes->set('_test_customer_mysql_code', $code);
                request()->attributes->set('_test_customer_mysql_count', 1 + (int) request()->attributes->get('_test_customer_mysql_count', 0));
            }
            if (in_array(request()->headers->get('X-Identity-Test-Mode'), ['family-real-observe', 'family-real-timeout-restore', 'family-real-fault-check'], true)
                && in_array($code, [1062, 1205, 1213, 3819], true)) {
                request()->attributes->set('_test_family_mysql_code', $code);
                request()->attributes->set('_test_family_mysql_count', 1 + (int) request()->attributes->get('_test_family_mysql_count', 0));
            }
            if (in_array(request()->headers->get('X-Identity-Test-Mode'), ['employees-real-observe', 'employees-real-timeout-restore'], true)
                && in_array($code, [1062, 1205, 1213, 1451, 1452, 3819], true)) {
                request()->attributes->set('_test_employees_mysql_code', $code);
                request()->attributes->set('_test_employees_mysql_count', 1 + (int) request()->attributes->get('_test_employees_mysql_count', 0));
            }
            if ($code === 1213) {
                request()->attributes->set('_test_users_deadlock_code', 1213);
                request()->attributes->set('_test_users_deadlock_count', 1 + (int) request()->attributes->get('_test_users_deadlock_count', 0));
            }

            throw $exception;
        }
    }
}
