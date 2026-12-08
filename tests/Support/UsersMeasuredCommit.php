<?php

namespace Tests\Support;

use PDO;
use SensitiveParameter;

/**
 * Observe real commit acknowledgement in the guarded HTTP test process.
 * No simulated error, SQL, bindings or credential data are emitted.
 */
final class UsersMeasuredCommit
{
    public function __construct(#[SensitiveParameter] private readonly PDO $pdo) {}

    public function __call(string $name, #[SensitiveParameter] array $arguments): mixed
    {
        return $this->pdo->{$name}(...$arguments);
    }

    public function beginTransaction(): bool
    {
        $result = $this->pdo->beginTransaction();
        if ($result && (request()->attributes->get('_test_classes_write_performance') === true
            || in_array(request()->headers->get('X-Identity-Test-Mode'), ['family-real-performance', 'family-real-performance-hold-update', 'employees-real-performance', 'employees-real-performance-hold-update'], true))) {
            request()->attributes->set('_test_users_transaction_started_ns', hrtime(true));
        }

        return $result;
    }

    public function rollBack(): bool
    {
        $started = hrtime(true);
        $result = $this->pdo->rollBack();
        $acquired = request()->attributes->get('_test_users_lock_acquired_ns');
        $transaction = request()->attributes->get('_test_users_transaction_started_ns');
        if ($result && request()->attributes->get('_test_classes_write_performance') === true
            && is_int($transaction) && ! request()->attributes->has('_test_users_transaction_ms')) {
            request()->attributes->set('_test_classes_rollback_ms', (hrtime(true) - $started) / 1000000);
            if (is_int($acquired)) {
                request()->attributes->set('_test_users_lock_span_ms', (hrtime(true) - $acquired) / 1000000);
            }
            request()->attributes->set('_test_users_transaction_ms', (hrtime(true) - $transaction) / 1000000);
        }

        return $result;
    }

    public function commit(): bool
    {
        $started = hrtime(true);
        $result = $this->pdo->commit();
        $acquired = request()->attributes->get('_test_users_lock_acquired_ns');
        if ($result && is_int($acquired) && ! request()->attributes->has('_test_users_transaction_ms')) {
            request()->attributes->set('_test_users_commit_ms', (hrtime(true) - $started) / 1000000);
            request()->attributes->set('_test_users_lock_span_ms', (hrtime(true) - $acquired) / 1000000);
            $transaction = request()->attributes->get('_test_users_transaction_started_ns');
            if (is_int($transaction)) {
                request()->attributes->set('_test_users_transaction_ms', (hrtime(true) - $transaction) / 1000000);
            }
        }

        return $result;
    }
}
