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
            CREATE TABLE activity_class_change_trainers (
             id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
             change_id BIGINT UNSIGNED NOT NULL,
             employee_id BIGINT UNSIGNED NOT NULL,
             was_assigned TINYINT UNSIGNED NOT NULL,
             is_assigned TINYINT UNSIGNED NOT NULL,
             PRIMARY KEY (id),
             UNIQUE KEY uq_acct_change_employee (change_id,employee_id),
             KEY ix_acct_employee (employee_id,change_id),
             CONSTRAINT fk_acct_change FOREIGN KEY (change_id)
               REFERENCES activity_class_changes(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT fk_acct_employee FOREIGN KEY (employee_id)
               REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT chk_acct_membership CHECK (
               was_assigned IN (0,1) AND is_assigned IN (0,1)
               AND (was_assigned=1 OR is_assigned=1)
             )
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Class Exceptions removal needs a separately reviewed data-preserving rollback.');
    }
};
