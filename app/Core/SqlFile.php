<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Splits a .sql file into single statements, the way the mysql client and
 * phpMyAdmin do, so the same files work in both places:
 *
 *  - statements end with the current delimiter (default ";")
 *  - "DELIMITER $$" lines switch the delimiter (needed for triggers)
 *  - delimiters inside 'strings', "strings", `identifiers` and comments are ignored
 *  - -- comments, # comments and block comments are removed
 */
final class SqlFile
{
    /** @return list<string> */
    public static function statementsFromFile(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("SQL file not found: {$path}");
        }
        return self::split((string) file_get_contents($path));
    }

    /** @return list<string> */
    public static function split(string $sql): array
    {
        $sql = str_replace(["\r\n", "\r"], "\n", $sql);
        if (str_starts_with($sql, "\xEF\xBB\xBF")) {
            $sql = substr($sql, 3);
        }

        $statements = [];
        $delimiter = ';';
        $buffer = '';
        $len = strlen($sql);
        $i = 0;
        $atLineStart = true;

        while ($i < $len) {
            // DELIMITER command (only valid at the start of a line).
            if ($atLineStart) {
                $lineEnd = strpos($sql, "\n", $i);
                $line = $lineEnd === false ? substr($sql, $i) : substr($sql, $i, $lineEnd - $i);
                if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $m)) {
                    self::push($statements, $buffer);
                    $buffer = '';
                    $delimiter = $m[1];
                    $i = $lineEnd === false ? $len : $lineEnd + 1;
                    continue;
                }
            }

            $ch = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            // Comments
            if ($ch === '-' && $next === '-' && (($sql[$i + 2] ?? ' ') === ' ' || ($sql[$i + 2] ?? '') === "\n" || ($sql[$i + 2] ?? '') === "\t")) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end;
                continue;
            }
            if ($ch === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    throw new RuntimeException('Unterminated /* comment in SQL file.');
                }
                $i = $end + 2;
                continue;
            }

            // Quoted strings and identifiers
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === '\\' && $ch !== '`') {
                        $j += 2;
                        continue;
                    }
                    if ($sql[$j] === $ch) {
                        if (($sql[$j + 1] ?? '') === $ch) { // doubled quote = escaped quote
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                if ($j >= $len) {
                    throw new RuntimeException('Unterminated quoted string in SQL file.');
                }
                $buffer .= substr($sql, $i, $j - $i + 1);
                $i = $j + 1;
                $atLineStart = false;
                continue;
            }

            // Delimiter
            if (substr_compare($sql, $delimiter, $i, strlen($delimiter)) === 0) {
                self::push($statements, $buffer);
                $buffer = '';
                $i += strlen($delimiter);
                $atLineStart = false;
                continue;
            }

            $buffer .= $ch;
            $atLineStart = $ch === "\n";
            $i++;
        }

        self::push($statements, $buffer);
        return $statements;
    }

    /** @param list<string> $statements */
    private static function push(array &$statements, string $buffer): void
    {
        $trimmed = trim($buffer);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }
    }
}
