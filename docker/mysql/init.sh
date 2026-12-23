#!/bin/bash
(
set -euo pipefail

app_db="${DB_DATABASE:-absensi_web}"
test_db="${DB_DATABASE_TEST:-absensi_web_test}"
migrator_user="${DB_MIGRATOR_USER:-absensi_migrator}"
migrator_password="${DB_MIGRATOR_PASSWORD:?DB_MIGRATOR_PASSWORD wajib diisi}"
app_user="${DB_USERNAME:-absensi_user}"
app_password="${DB_PASSWORD:?DB_PASSWORD wajib diisi}"

escape_sql() {
    printf '%s' "$1" | sed "s/\\\\/\\\\\\\\/g; s/'/''/g"
}

migrator_password_sql="$(escape_sql "$migrator_password")"
app_password_sql="$(escape_sql "$app_password")"

MYSQL_PWD="${MYSQL_ROOT_PASSWORD}" mysql --protocol=socket -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \`${app_db}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS \`${test_db}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER IF NOT EXISTS '${migrator_user}'@'%' IDENTIFIED BY '${migrator_password_sql}';
CREATE USER IF NOT EXISTS '${app_user}'@'%' IDENTIFIED BY '${app_password_sql}';

GRANT ALL PRIVILEGES ON \`${app_db}\`.* TO '${migrator_user}'@'%';
GRANT ALL PRIVILEGES ON \`${test_db}\`.* TO '${migrator_user}'@'%';

-- MySQL 8.4 cannot revoke a table privilege out of a database-wide grant.
-- Grant DML explicitly per table so audit_logs stays SELECT + INSERT only.
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`cache\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`cache_locks\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`jobs\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`job_batches\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`failed_jobs\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`sessions\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`password_reset_tokens\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`users\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`locations\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`shifts\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`shift_patterns\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`user_shift_schedules\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`attendance_logs\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`sales_visits\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`leave_requests\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`leave_request_days\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`leave_balances\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`holidays\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`activity_categories\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`export_mappings\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`notifications\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`divisions\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`attendance_requests\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${app_db}\`.\`ganti_hari_requests\` TO '${app_user}'@'%';
GRANT SELECT, INSERT ON \`${app_db}\`.\`audit_logs\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${app_db}\`.\`audit_chain_state\` TO '${app_user}'@'%';
GRANT SELECT ON \`${app_db}\`.\`migrations\` TO '${app_user}'@'%';

GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`cache\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`cache_locks\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`jobs\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`job_batches\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`failed_jobs\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`sessions\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`password_reset_tokens\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`users\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`locations\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`shifts\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`shift_patterns\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`user_shift_schedules\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`attendance_logs\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`sales_visits\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`leave_requests\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`leave_request_days\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`leave_balances\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`holidays\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`activity_categories\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`export_mappings\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`notifications\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`divisions\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`attendance_requests\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${test_db}\`.\`ganti_hari_requests\` TO '${app_user}'@'%';
GRANT SELECT, INSERT ON \`${test_db}\`.\`audit_logs\` TO '${app_user}'@'%';
GRANT SELECT, INSERT, UPDATE ON \`${test_db}\`.\`audit_chain_state\` TO '${app_user}'@'%';
GRANT SELECT ON \`${test_db}\`.\`migrations\` TO '${app_user}'@'%';

FLUSH PRIVILEGES;
SQL
)
