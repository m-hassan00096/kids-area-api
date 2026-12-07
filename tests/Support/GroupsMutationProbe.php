<?php

namespace Tests\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Services\ActivityMutation;
use RuntimeException;

final class GroupsMutationProbe
{
    // Registered only by the guarded disposable HTTP test router. This
    // exercises the real coordinator, not group business Actions or API.
    public function handle(Request $request, string $operation): JsonResponse
    {
        $permission = match ($operation) {
            'store' => 'activities.groups.store',
            'update' => 'activities.groups.update',
            'delete' => 'activities.groups.delete',
            'class-store' => 'activities.classes.store',
            'class-sync' => 'activities.classes.synchronize',
        };
        $context = $request->attributes->get('staff_context');
        abort_unless(is_array($context) && in_array($permission, $context['permissions'] ?? [], true), 403);

        $mode = $request->headers->get('X-Identity-Test-Mode');
        $connection = DB::connection();
        $connection->statement('SET SESSION innodb_lock_wait_timeout = 9');
        $calls = 0;
        $readiness = 0;
        $classReadiness = 0;
        $order = [];
        $fault = null;
        $connection->beforeExecuting(static function (string $sql, array $bindings) use (&$order, &$readiness, &$classReadiness): void {
            $sql = strtolower(str_replace(chr(96), '', $sql));
            if (str_contains($sql, 'for update')
                && preg_match('/\bfrom (roles|users|sessions|identity_feature_provisions|activities|activity_groups)\b/', $sql, $match) === 1) {
                $order[] = $match[1];
            }
            if (str_contains($sql, 'from identity_feature_provisions') && in_array('activities.groups.v1', $bindings, true)) {
                $readiness++;
            }
            if (str_contains($sql, 'from identity_feature_provisions') && in_array('activities.classes.v1', $bindings, true)) {
                $classReadiness++;
            }
        });
        if ($mode === 'groups-boundary-revoke') {
            $actor = $request->attributes->get('staff_binding')->auth_user_id;
            $role = DB::table('model_has_roles')->where('model_id', $actor)->value('role_id');
            $definition = DB::table('permissions')->where('name', $permission)->value('id');
            DB::table('role_has_permissions')->where('role_id', $role)->where('permission_id', $definition)->delete();
        }
        if ($mode === 'groups-boundary-session') {
            DB::table('sessions')->where('id', $request->session()->getId())->delete();
        }
        if ($mode === 'groups-boundary-ack') {
            $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
            $connection->setPdo($fault);
        }
        try {
            $result = app(ActivityMutation::class)->execute($request, $permission, static function () use ($operation, $mode, &$calls): ?array {
                $calls++;
                if (DB::transactionLevel() !== 1 || (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value !== 5) {
                    throw new RuntimeException('Synthetic Groups transaction boundary failed.');
                }
                // Test-only real DML. The actual group Actions and scoped
                // employee/contract/class lock sequence belong to T21–T27.
                $parent = DB::table('activities')->orderBy('id')->lockForUpdate()->first(['id']);
                if ($parent === null) {
                    throw new RuntimeException('Synthetic Groups parent missing.');
                }
                $result = null;
                if (in_array($operation, ['class-store', 'class-sync'], true)) {
                    $group = DB::table('activity_groups')->where('activity_id', $parent->id)->orderBy('id')->lockForUpdate()->first(['id']);
                    $schedule = $group === null ? null : DB::table('activity_group_schedules')->where('group_id', $group->id)->orderBy('id')->first(['id', 'slot_key']);
                    if ($schedule === null) {
                        throw new RuntimeException('Synthetic Classes schedule missing.');
                    }
                    $week = $operation === 'class-store' ? '2027-01-03' : '2027-01-10';
                    // Probe-only DML, not a substitute for the real class Actions.
                    $id = DB::table('activity_classes')->insertGetId([
                        'group_id' => $group->id, 'schedule_id' => $schedule->id, 'slot_key' => $schedule->slot_key,
                        'occurrence_week' => $week, 'starts_at' => $week.' 06:00:00', 'ends_at' => $week.' 07:00:00',
                    ]);
                    $result = $operation === 'class-store'
                        ? ['id' => $id, 'created' => true]
                        : ['groupId' => (int) $group->id, 'createdCount' => 1];
                } elseif ($operation === 'store') {
                    DB::table('activity_groups')->insert([
                        'activity_id' => $parent->id, 'name' => 'Synthetic boundary group',
                        'start_date' => '2027-01-03', 'capacity' => 10,
                    ]);
                } else {
                    $group = DB::table('activity_groups')->where('activity_id', $parent->id)->orderBy('id')->lockForUpdate()->first(['id']);
                    if ($group === null) {
                        throw new RuntimeException('Synthetic Groups target missing.');
                    }
                    if ($operation === 'update') {
                        DB::table('activity_groups')->where('id', $group->id)->update(['capacity' => 20]);
                    } else {
                        DB::table('activity_groups')->where('id', $group->id)->delete();
                    }
                }
                if ($mode === 'groups-boundary-rollback') {
                    throw new RuntimeException('Synthetic Groups rollback.');
                }
                if ($mode === 'groups-boundary-deadlock-code') {
                    DB::statement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Synthetic deadlock mapping'");
                }

                return $result;
            });
        } finally {
            $request->attributes->set('_test_groups_calls', $calls);
            $request->attributes->set('_test_groups_readiness', $readiness);
            $request->attributes->set('_test_classes_readiness', $classReadiness);
            $request->attributes->set('_test_groups_order', implode(',', $order));
            $request->attributes->set('_test_groups_commits', $fault?->commits ?? 0);
            if ($request->attributes->get('activities_outcome') !== 'unknown') {
                $request->attributes->set('_test_groups_wait', (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value);
            }
        }

        if ($result !== null) {
            if (DB::transactionLevel() !== 0 || $request->attributes->get('activities_outcome') !== 'committed') {
                throw new RuntimeException('Synthetic result escaped before known commit.');
            }

            return response()->json(['success' => true, 'data' => $result]);
        }

        return response()->json(['success' => true]);
    }
}
