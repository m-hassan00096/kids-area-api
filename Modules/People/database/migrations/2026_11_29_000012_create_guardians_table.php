<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            throw new RuntimeException('Family schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
        }

        $server = $connection->selectOne('SELECT VERSION() AS version, DATABASE() AS db, @@default_storage_engine AS engine, @@SESSION.sql_mode AS sql_mode, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset');
        if (preg_match('/\A8\.[0-9]+\.[0-9]+/', $server->version, $version) !== 1
            || version_compare($version[0], '8.0.16', '<')
            || $server->db !== $connection->getDatabaseName()
            || $server->engine !== 'InnoDB'
            || (! str_contains($server->sql_mode, 'STRICT_TRANS_TABLES') && ! str_contains($server->sql_mode, 'STRICT_ALL_TABLES'))
            || $server->utc_offset !== '00:00:00') {
            throw new RuntimeException('Family schema requires reviewed MySQL 8, InnoDB, strict mode and UTC.');
        }

        // Exact preflight-verified DDL. One CREATE; no data or grant writes.
        $connection->statement(<<<'SQL'
            CREATE TABLE guardians (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(255) NOT NULL,
                phone VARCHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                address VARCHAR(500) NULL DEFAULT NULL,
                is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
                created_at TIMESTAMP NULL,
                updated_at TIMESTAMP NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_guardians_phone (phone),
                CONSTRAINT chk_guardians_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
                CONSTRAINT chk_guardians_phone CHECK (
                    CHAR_LENGTH(phone) = 11 AND phone NOT REGEXP '[^0-9]'
                ),
                CONSTRAINT chk_guardians_status CHECK (is_active IN (0, 1))
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Guardians removal needs a separately reviewed data-preserving rollback.');
    }
};
