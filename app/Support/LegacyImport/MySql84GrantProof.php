<?php

namespace App\Support\LegacyImport;

final class MySql84GrantProof
{
    public static function supports(string $version, string $comment): bool
    {
        return preg_match('/\A8\.4\.[0-9]+\z/D', $version) === 1
            && $comment === 'MySQL Community Server - GPL';
    }

    /** @param list<string> $statements */
    public static function verify(array $statements, string $database, string $principal, bool $source): void
    {
        if (! preg_match('/\A[A-Za-z][A-Za-z0-9_]{1,63}\z/D', $database)
            || ! preg_match('/\A([A-Za-z][A-Za-z0-9_]{1,31})@([A-Za-z0-9_.:%-]+)\z/D', $principal, $parts)) {
            throw new ImportFailure('mysql_privilege_proof_identity');
        }
        $account = '`'.$parts[1].'`@`'.$parts[2].'`';
        $schema = str_replace('_', '\\_', $database);
        $usage = 'GRANT USAGE ON *.* TO '.$account;
        $schemaGrant = '/\AGRANT ([A-Z ,]+) ON `'.preg_quote($schema, '/').'`\.\* TO '.preg_quote($account, '/').'\z/D';
        $allowed = $source ? ['SELECT'] : ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'ALTER', 'REFERENCES', 'INDEX', 'CREATE', 'DROP'];
        $seenUsage = false;
        $seenSchema = false;
        foreach ($statements as $statement) {
            if ($statement === $usage && ! $seenUsage) {
                $seenUsage = true;

                continue;
            }
            // The complete statement must match. No roles (including mandatory/inactive),
            // proxy/global/routine/object grants, grant options or account properties.
            if ($seenSchema || ! preg_match($schemaGrant, $statement, $matches)) {
                throw new ImportFailure('unapproved_mysql_privilege_statement');
            }
            $privileges = explode(', ', $matches[1]);
            if (array_diff($privileges, $allowed) || ! in_array('SELECT', $privileges, true)
                || count(array_unique($privileges)) !== count($privileges)) {
                throw new ImportFailure('unapproved_mysql_privilege_statement');
            }
            $seenSchema = true;
        }
        if (! $seenUsage || ! $seenSchema) {
            throw new ImportFailure('incomplete_mysql_privilege_proof');
        }
    }
}
