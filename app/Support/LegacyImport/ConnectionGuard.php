<?php

namespace App\Support\LegacyImport;

use Illuminate\Database\Connection;

final class ConnectionGuard
{
    /** Validate EFFECTIVE configurations before any source/target connection query.
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $approval
     */
    public function configurations(string $sourceName, array $source, string $targetName, array $target, array $approval): void
    {
        if (app()->configurationIsCached() || $sourceName === $targetName
            || $sourceName === config('database.default') || $targetName === config('database.default')) {
            throw new ImportFailure('explicit_uncached_connections_required');
        }
        foreach (['source' => $source, 'target' => $target] as $role => $configuration) {
            foreach (['url', 'read', 'write', 'direct', 'unix_socket', 'options'] as $key) {
                if (! empty($configuration[$key])) {
                    throw new ImportFailure('ambiguous_connection_config');
                }
            }
            if (isset($configuration['timezone']) && $configuration['timezone'] !== '+00:00') {
                throw new ImportFailure('conflicting_session_timezone');
            }
            if (! empty($configuration['modes']) || (isset($configuration['engine']) && $configuration['engine'] !== 'InnoDB')) {
                throw new ImportFailure('unreviewed_connection_storage_profile');
            }
            if (! in_array($configuration['driver'] ?? null, ['mysql', 'mariadb'], true)
                || ! is_string($configuration['host'] ?? null) || ! in_array($configuration['host'], ['127.0.0.1', '::1'], true)
                || ! preg_match('/^[0-9]{1,5}$/D', (string) ($configuration['port'] ?? ''))
                || (int) $configuration['port'] < 1 || (int) $configuration['port'] > 65535
                || ! is_string($configuration['database'] ?? null) || ! preg_match('/^[A-Za-z][A-Za-z0-9_]{1,63}$/D', $configuration['database'])
                || ! is_string($configuration['username'] ?? null) || ! preg_match('/^[A-Za-z][A-Za-z0-9_]{1,31}$/D', $configuration['username'])
                || in_array(strtolower($configuration['username']), ['root', 'admin', 'administrator', 'mysql', 'mariadb', 'superuser', 'dba'], true)
                || ($configuration['charset'] ?? null) !== 'utf8mb4' || ($configuration['collation'] ?? null) !== 'utf8mb4_unicode_ci'
                || ($configuration['strict'] ?? null) !== true || ($configuration['prefix'] ?? '') !== '') {
                throw new ImportFailure('unsafe_connection_identity');
            }
            $expected = $approval[$role] ?? null;
            if (! is_array($expected) || array_diff(array_keys($expected), ['host', 'port', 'database', 'username', 'server_hostname', 'server_port', 'principal'])) {
                throw new ImportFailure('connection_approval_missing');
            }
            foreach (['host', 'port', 'database', 'username'] as $key) {
                if (! isset($expected[$key]) || (string) $configuration[$key] !== (string) $expected[$key]) {
                    throw new ImportFailure('connection_not_allowlisted');
                }
            }
            foreach (['server_hostname', 'server_port', 'principal'] as $key) {
                if (! isset($expected[$key]) || ! is_string($expected[$key]) || $expected[$key] === '') {
                    throw new ImportFailure('effective_identity_approval_missing');
                }
            }
        }
        // Different IP aliases may still be the same server: never allow the same schema name.
        if (strtolower($source['database']) === strtolower($target['database'])) {
            throw new ImportFailure('source_target_alias_ambiguity');
        }
    }

    /** Only system identity metadata is queried before allowlisted domain SELECTs.
     * @param  array<string, mixed>  $approval
     */
    public function effective(Connection $connection, array $approval, bool $source): void
    {
        $connection->disableQueryLog();
        $identity = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, @@hostname AS hostname, @@port AS port, VERSION() AS server_version, @@version_comment AS server_comment, @@session.sql_mode AS sql_mode');
        if ($identity->db !== $approval['database'] || $identity->principal !== $approval['principal']
            || $identity->hostname !== $approval['server_hostname'] || (string) $identity->port !== $approval['server_port']) {
            throw new ImportFailure('effective_connection_identity_mismatch');
        }
        self::requireStrictMode($identity->sql_mode);
        $mysql84 = MySql84GrantProof::supports($identity->server_version, $identity->server_comment);
        $maria114 = preg_match('/\A11\.4\.[0-9]+-MariaDB(?:-[A-Za-z0-9._+-]+)?\z/D', $identity->server_version) === 1;
        if (! $mysql84 && ! $maria114) {
            throw new ImportFailure('unsupported_server_privilege_profile');
        }
        // The actual server profile, never the configured Laravel driver, chooses proof.
        // MariaDB SHOW GRANTS can disclose hashes and must NEVER be used on that branch.
        $role = $connection->selectOne('SELECT CURRENT_ROLE() AS active_role')->active_role;
        if ($role !== null && $role !== 'NONE') {
            throw new ImportFailure('unapproved_database_role');
        }
        $principal = explode('@', $identity->principal, 2);
        if (count($principal) !== 2 || ! preg_match('/^[A-Za-z0-9_.:%-]+$/D', $principal[1])) {
            throw new ImportFailure('unapproved_database_principal');
        }
        $grantee = "'".$principal[0]."'@'".$principal[1]."'";
        foreach ($connection->select('SELECT PRIVILEGE_TYPE, IS_GRANTABLE FROM information_schema.USER_PRIVILEGES WHERE GRANTEE = ?', [$grantee]) as $privilege) {
            if ($privilege->PRIVILEGE_TYPE !== 'USAGE' || $privilege->IS_GRANTABLE !== 'NO') {
                throw new ImportFailure('unapproved_global_privileges');
            }
        }
        foreach (['TABLE_PRIVILEGES', 'COLUMN_PRIVILEGES'] as $table) {
            if ($connection->selectOne("SELECT COUNT(*) AS total FROM information_schema.{$table} WHERE GRANTEE = ?", [$grantee])->total > 0) {
                throw new ImportFailure('unapproved_object_privileges');
            }
        }
        $allowed = $source ? ['SELECT'] : ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'ALTER', 'REFERENCES', 'INDEX', 'CREATE', 'DROP'];
        $seen = [];
        $schemaPattern = str_replace('_', '\\_', $approval['database']);
        foreach ($connection->select('SELECT TABLE_SCHEMA, PRIVILEGE_TYPE, IS_GRANTABLE FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = ?', [$grantee]) as $privilege) {
            if ($privilege->TABLE_SCHEMA !== $schemaPattern || $privilege->IS_GRANTABLE !== 'NO'
                || ! in_array($privilege->PRIVILEGE_TYPE, $allowed, true)) {
                throw new ImportFailure('unapproved_database_privileges');
            }
            $seen[] = $privilege->PRIVILEGE_TYPE;
        }
        if (! in_array('SELECT', $seen, true)) {
            throw new ImportFailure('source_or_target_select_not_proven');
        }
        if ($mysql84) {
            // Verified MySQL 8.4 SHOW GRANTS is privilege-only; nonprivilege account
            // properties require SHOW CREATE USER, which is never queried here.
            // No FOR clause: mandatory roles must be present and rejected by the parser.
            // https://dev.mysql.com/doc/refman/8.4/en/show-grants.html
            $statements = [];
            foreach ($connection->select('SHOW GRANTS') as $row) {
                $values = array_values((array) $row);
                if (count($values) !== 1 || ! is_string($values[0])) {
                    throw new ImportFailure('mysql_privilege_proof_shape');
                }
                $statements[] = $values[0];
            }
            MySql84GrantProof::verify($statements, $approval['database'], $identity->principal, $source);
        } elseif ($connection->selectOne('SELECT ROUTINE_SCHEMA, ROUTINE_NAME FROM information_schema.ROUTINES LIMIT 1') !== null) {
            // MariaDB lacks the reviewed credential-safe complete grant-output contract.
            // Visibility does not prove a grant: conservatively reject this unsupported
            // profile, never reading definitions, definers or authentication properties.
            throw new ImportFailure('unapproved_visible_routine');
        }
    }

    public static function requireStrictMode(mixed $mode): void
    {
        if (! is_string($mode)) {
            throw new ImportFailure('strict_sql_mode_required');
        }
        $modes = array_map(trim(...), explode(',', strtoupper($mode)));
        if (! in_array('STRICT_TRANS_TABLES', $modes, true) && ! in_array('STRICT_ALL_TABLES', $modes, true)) {
            throw new ImportFailure('strict_sql_mode_required');
        }
    }

    /** @param list<string> $tables */
    public function transactionalTables(Connection $connection, array $tables): void
    {
        if ($tables === [] || count(array_unique($tables)) !== count($tables)
            || array_diff($tables, [...Registry::tables(), 'legacy_import_runs', 'legacy_import_maps', 'legacy_import_exceptions'])) {
            throw new ImportFailure('transactional_table_allowlist');
        }
        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        $metadata = $connection->select(
            'SELECT TABLE_NAME AS table_name, TABLE_TYPE AS table_type, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ('.$placeholders.')',
            [$connection->getDatabaseName(), ...$tables],
        );
        if (count($metadata) !== count($tables)) {
            throw new ImportFailure('transactional_base_tables_required');
        }
        $seen = [];
        foreach ($metadata as $row) {
            if (! in_array($row->table_name, $tables, true) || isset($seen[$row->table_name])
                || $row->table_type !== 'BASE TABLE' || $row->engine !== 'InnoDB') {
                throw new ImportFailure('transactional_base_tables_required');
            }
            $seen[$row->table_name] = true;
        }
    }
}
