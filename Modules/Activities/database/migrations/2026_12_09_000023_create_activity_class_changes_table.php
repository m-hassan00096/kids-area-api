<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('Class Exceptions schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
        }

        $server = $connection->selectOne('SELECT VERSION() AS version, DATABASE() AS db, @@default_storage_engine AS engine, @@SESSION.sql_mode AS sql_mode, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset');
        if (preg_match('/\A8\.[0-9]+\.[0-9]+/', $server->version, $version) !== 1
            || version_compare($version[0], '8.0.16', '<')
            || $server->db !== $connection->getDatabaseName()
            || $server->engine !== 'InnoDB'
            || (! str_contains($server->sql_mode, 'STRICT_TRANS_TABLES') && ! str_contains($server->sql_mode, 'STRICT_ALL_TABLES'))
            || ! str_contains($server->sql_mode, 'NO_ZERO_DATE')
            || ! str_contains($server->sql_mode, 'NO_ZERO_IN_DATE')
            || $server->utc_offset !== '00:00:00') {
            throw new RuntimeException('Class Exceptions schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
        }

        // One forward DDL statement; no data rewrite, grant or cleanup.
        $connection->statement(<<<'SQL'
            CREATE TABLE activity_class_changes (
             id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
             class_id BIGINT UNSIGNED NOT NULL,
             actor_user_id BIGINT UNSIGNED NOT NULL,
             operation TINYINT UNSIGNED NOT NULL,
             reason VARCHAR(500) NOT NULL,
             before_revision BIGINT UNSIGNED NULL,
             after_revision BIGINT UNSIGNED NOT NULL,
             before_starts_at DATETIME NULL,
             before_ends_at DATETIME NULL,
             after_starts_at DATETIME NOT NULL,
             after_ends_at DATETIME NOT NULL,
             before_status TINYINT UNSIGNED NULL,
             after_status TINYINT UNSIGNED NOT NULL,
             is_compensable TINYINT UNSIGNED NULL,
             occurred_at DATETIME(6) NOT NULL,
             PRIMARY KEY (id),
             UNIQUE KEY uq_acc_class_revision (class_id,after_revision),
             KEY ix_acc_actor (actor_user_id,id),
             CONSTRAINT fk_acc_class FOREIGN KEY (class_id)
               REFERENCES activity_classes(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT fk_acc_actor FOREIGN KEY (actor_user_id)
               REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT chk_acc_operation CHECK (operation IN (1,2,3,4)),
             CONSTRAINT chk_acc_reason CHECK (CHAR_LENGTH(reason) BETWEEN 1 AND 500),
             CONSTRAINT chk_acc_after_interval CHECK (after_ends_at>after_starts_at),
             CONSTRAINT chk_acc_before_shape CHECK (
               (operation=1 AND before_revision IS NULL AND before_starts_at IS NULL
                AND before_ends_at IS NULL AND before_status IS NULL)
               OR (operation IN (2,3,4) AND before_revision IS NOT NULL
                AND before_starts_at IS NOT NULL AND before_ends_at IS NOT NULL
                AND before_status IS NOT NULL AND before_status=0
                AND before_ends_at>before_starts_at)
             ),
             CONSTRAINT chk_acc_revision CHECK (
               (operation=1 AND before_revision IS NULL AND after_revision=1)
               OR (operation IN (2,3,4) AND before_revision IS NOT NULL
                AND before_revision BETWEEN 1 AND 9007199254740990
                AND after_revision BETWEEN 2 AND 9007199254740991
                AND after_revision=before_revision+1)
             ),
             CONSTRAINT chk_acc_transition CHECK (
               (operation=4 AND after_status=2) OR (operation IN (1,2,3) AND after_status=0)
             ),
             CONSTRAINT chk_acc_compensation CHECK (
               (operation=4 AND is_compensable IS NOT NULL AND is_compensable IN (0,1))
               OR (operation IN (1,2,3) AND is_compensable IS NULL)
             ),
             CONSTRAINT chk_acc_unchanged_interval CHECK (
               operation NOT IN (3,4) OR
               (before_starts_at IS NOT NULL AND before_ends_at IS NOT NULL
                AND before_starts_at=after_starts_at AND before_ends_at=after_ends_at)
             )
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Class Exceptions removal needs a separately reviewed data-preserving rollback.');
    }
};
