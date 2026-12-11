<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Services\AI\Exceptions\InvalidAiSqlException;

class ReadOnlySqlValidator
{
    public const MAX_ROWS = 100;

    /** @var array<int, string> */
    public const ALLOWED_TABLES = [
        'org_units',
        'org_members',
        'att_attendances',
        'att_policies',
        'att_leave_requests',
        'att_overtime_requests',
    ];

    /** @var array<int, string> */
    private const FORBIDDEN_KEYWORDS = [
        'insert',
        'update',
        'delete',
        'drop',
        'alter',
        'truncate',
        'create',
        'replace',
        'merge',
        'grant',
        'revoke',
        'exec',
        'execute',
        'call',
        'pragma',
        'attach',
        'detach',
        'vacuum',
        'reindex',
        'outfile',
        'dumpfile',
        'load_file',
        'benchmark',
        'sleep',
        'pg_sleep',
        'waitfor',
        'handler',
        'lock',
        'unlock',
        'show',
        'use',
        'set',
        'explain',
        'describe',
        'do',
    ];

    /** @var array<int, string> */
    private const FORBIDDEN_SYSTEM_IDENTIFIERS = [
        'users',
        'sessions',
        'password_reset_tokens',
        'passkeys',
        'cache',
        'jobs',
        'failed_jobs',
        'migrations',
        'information_schema',
        'performance_schema',
        'mysql',
        'pg_catalog',
        'sqlite_master',
        'sqlite_schema',
        'sqlite_temp_master',
    ];

    /** @var array<int, string> */
    private const FORBIDDEN_PREFIXES = [
        'sys_',
        'rbac_',
        'auth_',
        'kiosk_',
        'log_',
        'sqlite_',
    ];

    /** @var array<int, string> */
    private const FORBIDDEN_COLUMNS = [
        'device_fingerprint',
        'offline_payload_signature',
        'password',
        'token_hash',
        'totp_secret',
    ];

    /**
     * Validates that the SQL string is a single read-only SELECT targeting only whitelisted tenant tables
     * and enforces a maximum row limit.
     */
    public function validateAndSanitize(string $rawSql): string
    {
        $sql = trim($rawSql);

        if ($sql === '') {
            throw new InvalidAiSqlException('Query SQL hasil AI kosong.');
        }

        // Strip markdown SQL fences if an external provider wraps the statement.
        if (str_starts_with($sql, '```')) {
            $sql = (string) preg_replace('/^```(?:sql)?\s*/i', '', $sql);
            $sql = (string) preg_replace('/\s*```$/', '', $sql);
            $sql = trim($sql);
        }

        // Allow a single trailing semicolon, then forbid any remaining semicolons.
        $sql = rtrim($sql);
        if (str_ends_with($sql, ';')) {
            $sql = rtrim(substr($sql, 0, -1));
        }

        if ($sql === '') {
            throw new InvalidAiSqlException('Query SQL hasil AI kosong.');
        }

        $masked = $this->maskStringLiterals($sql);

        if (
            str_contains($masked, '--')
            || str_contains($masked, '/*')
            || str_contains($masked, '*/')
            || str_contains($masked, '#')
        ) {
            throw new InvalidAiSqlException('Komentar SQL tidak diizinkan dalam query AI.');
        }

        if (str_contains($masked, ';')) {
            throw new InvalidAiSqlException('Multi-statement SQL tidak diizinkan.');
        }

        if (! preg_match('/^\s*select\b/i', $masked)) {
            throw new InvalidAiSqlException('Hanya satu statement SELECT read-only yang diizinkan.');
        }

        if (preg_match('/\binto\s+(?:outfile|dumpfile)\b/i', $masked)) {
            throw new InvalidAiSqlException('Klausa INTO OUTFILE/DUMPFILE tidak diizinkan.');
        }

        if (preg_match('/\bfor\s+(?:update|share)\b/i', $masked)) {
            throw new InvalidAiSqlException('Klausa locking read (FOR UPDATE/SHARE) tidak diizinkan.');
        }

        foreach (self::FORBIDDEN_KEYWORDS as $keyword) {
            if (preg_match('/\b'.preg_quote($keyword, '/').'\b/i', $masked)) {
                throw new InvalidAiSqlException("Kata kunci SQL terlarang terdeteksi: [{$keyword}].");
            }
        }

        foreach (self::FORBIDDEN_COLUMNS as $column) {
            if (preg_match('/\b'.preg_quote($column, '/').'\b/i', $masked)) {
                throw new InvalidAiSqlException("Kolom sensitif [{$column}] tidak diizinkan diakses melalui AI Command Bar.");
            }
        }

        $this->assertOnlyWhitelistedTables($masked);

        return $this->enforceRowLimit($sql, $masked);
    }

    private function assertOnlyWhitelistedTables(string $maskedSql): void
    {
        foreach (self::FORBIDDEN_SYSTEM_IDENTIFIERS as $forbidden) {
            if (preg_match('/(?<![a-z0-9_])`?"?'.preg_quote($forbidden, '/').'"?`?(?![a-z0-9_])/i', $maskedSql)) {
                throw new InvalidAiSqlException("Akses ke tabel/skema terlarang [{$forbidden}] ditolak.");
            }
        }

        foreach (self::FORBIDDEN_PREFIXES as $prefix) {
            if (preg_match('/(?<![a-z0-9_])`?"?'.preg_quote($prefix, '/').'[a-z0-9_]+"?`?/i', $maskedSql)) {
                throw new InvalidAiSqlException("Akses ke tabel dengan prefix terlarang [{$prefix}*] ditolak.");
            }
        }

        $referencedTables = $this->extractReferencedTables($maskedSql);

        if ($referencedTables === []) {
            throw new InvalidAiSqlException('Query SELECT wajib merujuk minimal satu tabel tenant yang diizinkan.');
        }

        foreach ($referencedTables as $table) {
            if (str_contains($table, '.')) {
                throw new InvalidAiSqlException("Referensi tabel lintas skema/database [{$table}] tidak diizinkan.");
            }

            if (! in_array($table, self::ALLOWED_TABLES, true)) {
                throw new InvalidAiSqlException("Tabel [{$table}] tidak berada dalam daftar tabel tenant yang diizinkan.");
            }
        }
    }

    /**
     * Extracts table identifiers following FROM, JOIN, and comma-separated FROM clauses.
     *
     * @return array<int, string>
     */
    private function extractReferencedTables(string $maskedSql): array
    {
        $tables = [];

        if (preg_match_all('/\b(?:from|join)\s+([`"\[\]a-zA-Z0-9_.]+)/i', $maskedSql, $matches) > 0) {
            foreach ($matches[1] as $rawIdentifier) {
                $clean = $this->cleanIdentifier($rawIdentifier);
                if ($clean !== '' && $clean !== 'select') {
                    $tables[] = $clean;
                }
            }
        }

        // Catch implicit comma-joins: FROM table_a a, table_b b
        if (preg_match_all('/\bfrom\s+([^()]+?)(?:\bwhere\b|\bgroup\b|\border\b|\blimit\b|\bhaving\b|\bunion\b|\bjoin\b|\bon\b|$)/i', $maskedSql, $fromClauses) > 0) {
            foreach ($fromClauses[1] as $clause) {
                $parts = explode(',', $clause);
                foreach ($parts as $part) {
                    $trimmed = trim($part);
                    if ($trimmed === '') {
                        continue;
                    }
                    $tokens = preg_split('/\s+/', $trimmed);
                    $first = is_array($tokens) ? $this->cleanIdentifier($tokens[0]) : '';
                    if ($first !== '' && $first !== 'select') {
                        $tables[] = $first;
                    }
                }
            }
        }

        return array_values(array_unique($tables));
    }

    private function cleanIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier, " \t\n\r\0\x0B`\"[]");

        return strtolower($trimmed);
    }

    private function enforceRowLimit(string $sql, string $maskedSql): string
    {
        if (preg_match('/\blimit\s+(\d+)(?:\s*,\s*(\d+)|\s+offset\s+\d+)?\s*$/i', $maskedSql, $match) === 1) {
            // In MySQL `LIMIT offset, count`, the second number is the row count.
            $hasCommaCount = isset($match[2]);
            $requestedCount = $hasCommaCount ? (int) $match[2] : (int) $match[1];

            if ($requestedCount <= self::MAX_ROWS) {
                return $sql;
            }

            if ($hasCommaCount) {
                $offset = (int) $match[1];

                return (string) preg_replace(
                    '/\blimit\s+\d+\s*,\s*\d+\s*$/i',
                    sprintf('LIMIT %d, %d', $offset, self::MAX_ROWS),
                    $sql,
                );
            }

            return (string) preg_replace(
                '/\blimit\s+\d+(\s+offset\s+\d+)?\s*$/i',
                sprintf('LIMIT %d$1', self::MAX_ROWS),
                $sql,
            );
        }

        return $sql.' LIMIT '.self::MAX_ROWS;
    }

    private function maskStringLiterals(string $sql): string
    {
        // Replace single- and double-quoted string contents with empty quotes so keywords inside values do not trigger false positives.
        $withoutSingle = (string) preg_replace("/'(?:\\\\.|''|[^'\\\\])*'/", "''", $sql);

        return (string) preg_replace('/"(?:\\\\.|""|[^"\\\\])*"/', '""', $withoutSingle);
    }
}
