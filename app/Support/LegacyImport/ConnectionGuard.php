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
            foreach (['url', 'read', 'write', 'unix_socket', 'options'] as $key) {
                if (! empty($configuration[$key])) {
                    throw new ImportFailure('ambiguous_connection_config');
                }
            }
            if (isset($configuration['timezone']) && $configuration['timezone'] !== '+00:00') {
                throw new ImportFailure('conflicting_session_timezone');
            }
            if (! in_array($configuration['driver'] ?? null, ['mysql', 'mariadb'], true)
                || ! is_string($configuration['host'] ?? null) || filter_var($configuration['host'], FILTER_VALIDATE_IP) === false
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
        $identity = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, @@hostname AS hostname, @@port AS port');
        if ($identity->db !== $approval['database'] || $identity->principal !== $approval['principal']
            || $identity->hostname !== $approval['server_hostname'] || (string) $identity->port !== $approval['server_port']) {
            throw new ImportFailure('effective_connection_identity_mismatch');
        }
        foreach ($connection->select('SHOW GRANTS FOR CURRENT_USER') as $grantRow) {
            $grant = (string) array_values((array) $grantRow)[0];
            // Deny roles, proxies, global privileges, grant options and unreviewed privilege sets.
            if (preg_match('/^GRANT USAGE ON \*\.\* TO /i', $grant) && ! preg_match('/WITH GRANT OPTION/i', $grant)) {
                continue;
            }
            $database = preg_quote($approval['database'], '/');
            if ($source) {
                $valid = preg_match('/^GRANT SELECT ON `'.$database.'`\.\* TO /i', $grant);
            } else {
                $valid = preg_match('/^GRANT ([A-Z, ]+) ON `'.$database.'`\.\* TO /i', $grant, $matches);
                if ($valid) {
                    $privileges = explode(', ', $matches[1]);
                    $valid = ! array_diff($privileges, ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'ALTER', 'REFERENCES', 'INDEX', 'CREATE', 'DROP']);
                }
            }
            if (! $valid || preg_match('/WITH GRANT OPTION/i', $grant)) {
                throw new ImportFailure('unapproved_database_privileges');
            }
        }
    }
}
