<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('Employment Contracts schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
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
            throw new RuntimeException('Employment Contracts schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
        }

        // Exact preflight-verified DDL. One CREATE; no data or grant writes.
        $connection->statement(<<<'SQL'
            CREATE TABLE employment_contracts (
             id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
             employee_id BIGINT UNSIGNED NOT NULL,
             compensation_type TINYINT UNSIGNED NOT NULL,
             monthly_salary DECIMAL(12,2) NULL,
             class_rate DECIMAL(12,2) NULL,
             start_date DATE NOT NULL,
             end_date DATE NULL,
             notes TEXT NULL,
             termination_reason TEXT NULL,
             version INT UNSIGNED NOT NULL DEFAULT 1,
             created_by_user_id BIGINT UNSIGNED NOT NULL,
             updated_by_user_id BIGINT UNSIGNED NULL,
             created_at TIMESTAMP NOT NULL,
             updated_at TIMESTAMP NOT NULL,
             PRIMARY KEY (id),
             UNIQUE KEY uq_contracts_employee_start (employee_id,start_date),
             KEY ix_contracts_created_by (created_by_user_id),
             KEY ix_contracts_updated_by (updated_by_user_id),
             CONSTRAINT fk_contracts_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT fk_contracts_created_by FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT fk_contracts_updated_by FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
             CONSTRAINT chk_contracts_type CHECK (compensation_type IN (1,2,3)),
             CONSTRAINT chk_contracts_dates CHECK (end_date IS NULL OR end_date >= start_date),
             CONSTRAINT chk_contracts_compensation CHECK (
              (compensation_type=1 AND monthly_salary IS NOT NULL AND monthly_salary>0 AND class_rate IS NULL)
              OR (compensation_type=2 AND monthly_salary IS NULL AND class_rate IS NOT NULL AND class_rate>0)
              OR (compensation_type=3 AND monthly_salary IS NOT NULL AND monthly_salary>0 AND class_rate IS NOT NULL AND class_rate>0)
             ),
             CONSTRAINT chk_contracts_version CHECK (version>0),
             CONSTRAINT chk_contracts_notes_length CHECK (notes IS NULL OR CHAR_LENGTH(notes)<=2000),
             CONSTRAINT chk_contracts_reason CHECK (termination_reason IS NULL OR (CHAR_LENGTH(TRIM(termination_reason))>0 AND CHAR_LENGTH(termination_reason)<=2000))
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Contract removal needs a separately reviewed data-preserving rollback.');
    }
};
