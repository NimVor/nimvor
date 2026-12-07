<?php

declare(strict_types=1);

namespace NimVorSite\Support;

/**
 * A small syntax highlighter for the languages the documentation shows: shell, Nginx and Apache
 * configuration, INI, PHP, JSON, YAML, SQL and diffs. It reads one line (or one token) at a time with a
 * few regular expressions and wraps what it recognises in <span class="tk-…">. Every character of the
 * source goes through e(), so a code block can never inject markup. It is not a parser: it only colours.
 */
final class Highlight
{
    private const SHELL_WORDS = 'if|then|else|elif|fi|for|while|do|done|case|esac|in|function|export|local|return|exit|set|unset|source|cd|echo|sudo|test';
    private const SQL_WORDS = 'SELECT|FROM|WHERE|INSERT|INTO|VALUES|UPDATE|SET|DELETE|CREATE|DROP|ALTER|TABLE|DATABASE|USER|GRANT|REVOKE|ALL|PRIVILEGES|ON|TO|IDENTIFIED|BY|WITH|FLUSH|SHOW|DATABASES|TABLES|AND|OR|NOT|NULL|AS|JOIN|LEFT|INNER|ORDER|GROUP|LIMIT|IF|EXISTS|USE|CHARACTER|COLLATE|DEFAULT|PRIMARY|KEY|INDEX|UNIQUE';
    private const PHP_WORDS = 'abstract|array|as|break|case|catch|class|const|continue|declare|default|do|else|elseif|enum|extends|final|finally|fn|for|foreach|function|if|implements|interface|match|namespace|new|private|protected|public|readonly|return|static|switch|throw|trait|try|use|while|true|false|null';

    /** @param string $lang a fence's language name; anything unknown is shown plain */
    public static function html(string $code, string $lang): string
    {
        $lang = strtolower($lang);
        $lang = ['sh' => 'bash', 'shell' => 'bash', 'zsh' => 'bash', 'console' => 'bash', 'terminal' => 'bash', 'conf' => 'ini', 'cfg' => 'ini', 'yml' => 'yaml', 'apacheconf' => 'apache', 'httpd' => 'apache', 'mysql' => 'sql', 'mariadb' => 'sql', 'patch' => 'diff'][$lang] ?? $lang;
        return match ($lang) {
            'bash' => self::lines($code, self::bashLine(...)),
            'nginx' => self::lines($code, self::nginxLine(...)),
            'apache' => self::lines($code, self::apacheLine(...)),
            'ini' => self::lines($code, self::iniLine(...)),
            'yaml' => self::lines($code, self::yamlLine(...)),
            'diff' => self::lines($code, self::diffLine(...)),
            'json' => self::tokens($code, '/("(?:[^"\\\\]|\\\\.)*")(\s*:)?|(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)|\b(true|false|null)\b/', self::jsonToken(...)),
            'sql' => self::tokens($code, '/(--[^\n]*|#[^\n]*)|(\'(?:[^\'\\\\]|\\\\.)*\')|\b(' . self::SQL_WORDS . ')\b|(\d+)/i', self::sqlToken(...)),
            'php' => self::tokens($code, '/(\/\/[^\n]*|#[^\n[][^\n]*|\/\*.*?\*\/)|(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")|(\$\w+)|\b(' . self::PHP_WORDS . ')\b|(\d+)/s', self::phpToken(...)),
            default => e($code),
        };
    }

    private static function span(string $class, string $text): string
    {
        return '<span class="tk-' . $class . '">' . e($text) . '</span>';
    }

    /** @param callable(string): string $fn */
    private static function lines(string $code, callable $fn): string
    {
        return implode("\n", array_map($fn, explode("\n", $code)));
    }

    /** @param callable(array<int, string>): string $fn */
    private static function tokens(string $code, string $re, callable $fn): string
    {
        $out = '';
        $pos = 0;
        if (preg_match_all($re, $code, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return e($code);
        }
        foreach ($all as $m) {
            $start = (int) $m[0][1];
            $out .= e(substr($code, $pos, $start - $pos));
            $plain = array_map(static fn (array $g): string => (string) $g[0], $m);
            $out .= $fn($plain);
            $pos = $start + strlen($m[0][0]);
        }
        return $out . e(substr($code, $pos));
    }

    /** @param array<int, string> $m */
    private static function jsonToken(array $m): string
    {
        if (($m[1] ?? '') !== '') {
            return ($m[2] ?? '') !== '' ? self::span('a', $m[1]) . e($m[2]) : self::span('s', $m[1]);
        }
        return ($m[3] ?? '') !== '' ? self::span('n', $m[3]) : self::span('k', $m[4] ?? $m[0]);
    }

    /** @param array<int, string> $m */
    private static function sqlToken(array $m): string
    {
        return match (true) {
            ($m[1] ?? '') !== '' => self::span('c', $m[1]),
            ($m[2] ?? '') !== '' => self::span('s', $m[2]),
            ($m[3] ?? '') !== '' => self::span('k', $m[3]),
            default => self::span('n', $m[0]),
        };
    }

    /** @param array<int, string> $m */
    private static function phpToken(array $m): string
    {
        return match (true) {
            ($m[1] ?? '') !== '' => self::span('c', $m[1]),
            ($m[2] ?? '') !== '' => self::span('s', $m[2]),
            ($m[3] ?? '') !== '' => self::span('v', $m[3]),
            ($m[4] ?? '') !== '' => self::span('k', $m[4]),
            default => self::span('n', $m[0]),
        };
    }

    private static function bashLine(string $l): string
    {
        if (preg_match('/^(\s*)(#.*)$/', $l, $m) === 1) {
            return e($m[1]) . self::span('c', $m[2]);
        }
        $prompt = '';
        if (preg_match('/^(\s*)([$#] )(.*)$/', $l, $m) === 1) {
            $prompt = e($m[1]) . '<span class="tk-p">' . e($m[2]) . '</span>';
            $l = $m[3];
        }
        $out = '';
        $first = true;
        $re = '/(#.*$)|("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\')|(\$\{?\w+\}?)|(\s--?[A-Za-z][\w-]*)|(\b(?:' . self::SHELL_WORDS . ')\b)|(\|\||&&|\||;|>>?|2>&1)|([A-Za-z_.\/][\w.\/-]*)/';
        $pos = 0;
        if (preg_match_all($re, $l, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0 || $all === []) {
            return $prompt . e($l);
        }
        foreach ($all as $m) {
            $start = (int) $m[0][1];
            $out .= e(substr($l, $pos, $start - $pos));
            $tok = $m[0][0];
            if (($m[1][0] ?? '') !== '') {
                $out .= self::span('c', $tok);
            } elseif (($m[2][0] ?? '') !== '') {
                $out .= self::span('s', $tok);
            } elseif (($m[3][0] ?? '') !== '') {
                $out .= self::span('v', $tok);
            } elseif (($m[4][0] ?? '') !== '') {
                $out .= e(substr($tok, 0, 1)) . self::span('o', substr($tok, 1));
            } elseif (($m[5][0] ?? '') !== '') {
                $out .= self::span('k', $tok);
                $first = $tok === 'sudo';
            } elseif (($m[6][0] ?? '') !== '') {
                $out .= self::span('p', $tok);
                $first = true;
            } else {
                $out .= $first && !str_contains($tok, '=') ? self::span('f', $tok) : e($tok);
                $first = false;
            }
            $pos = $start + strlen($tok);
        }
        return $prompt . $out . e(substr($l, $pos));
    }

    private static function nginxLine(string $l): string
    {
        if (preg_match('/^(\s*)(#.*)$/', $l, $m) === 1) {
            return e($m[1]) . self::span('c', $m[2]);
        }
        if (preg_match('/^(\s*)([A-Za-z_][\w]*)(\s+)(.*?)(\s*[;{}]*\s*)(#.*)?$/', $l, $m) === 1 && $m[2] !== '') {
            $plain = self::nginxArgs($m[4]);
            return e($m[1]) . self::span('d', $m[2]) . e($m[3]) . $plain . e($m[5]) . (($m[6] ?? '') !== '' ? self::span('c', $m[6]) : '');
        }
        return e($l);
    }

    private static function nginxArgs(string $args): string
    {
        $out = '';
        $pos = 0;
        if (preg_match_all('/"[^"]*"|\'[^\']*\'|\$\w+|(?<![\w.:\/-])\d+[kKmMgGsSdD]?(?![\w.:\/])/', $args, $all, PREG_OFFSET_CAPTURE) === 0) {
            return e($args);
        }
        foreach ($all[0] as [$tok, $start]) {
            $out .= e(substr($args, $pos, $start - $pos));
            $out .= $tok[0] === '$' ? self::span('v', $tok) : (ctype_digit($tok[0]) ? self::span('n', $tok) : self::span('s', $tok));
            $pos = $start + strlen($tok);
        }
        return $out . e(substr($args, $pos));
    }

    private static function apacheLine(string $l): string
    {
        if (preg_match('/^(\s*)(#.*)$/', $l, $m) === 1) {
            return e($m[1]) . self::span('c', $m[2]);
        }
        if (preg_match('/^(\s*)(<\/?)([A-Za-z]+)(.*?)(>)\s*$/', $l, $m) === 1) {
            return e($m[1] . $m[2]) . self::span('k', $m[3]) . self::nginxArgs($m[4]) . e($m[5]);
        }
        if (preg_match('/^(\s*)([A-Za-z][\w]*)(\s+)(.*)$/', $l, $m) === 1) {
            return e($m[1]) . self::span('d', $m[2]) . e($m[3]) . self::nginxArgs($m[4]);
        }
        return e($l);
    }

    private static function iniLine(string $l): string
    {
        if (preg_match('/^(\s*)([;#].*)$/', $l, $m) === 1) {
            return e($m[1]) . self::span('c', $m[2]);
        }
        if (preg_match('/^(\s*)(\[[^\]]+\])\s*$/', $l, $m) === 1) {
            return e($m[1]) . self::span('k', $m[2]);
        }
        if (preg_match('/^(\s*)([^=\s][^=]*?)(\s*=\s*)(.*)$/', $l, $m) === 1) {
            $v = $m[4];
            $val = preg_match('/^["\'].*["\']$/', $v) === 1 ? self::span('s', $v) : (preg_match('/^-?\d+[kKmMgG]?$/', $v) === 1 ? self::span('n', $v) : e($v));
            return e($m[1]) . self::span('a', $m[2]) . e($m[3]) . $val;
        }
        return e($l);
    }

    private static function yamlLine(string $l): string
    {
        if (preg_match('/^(\s*)(#.*)$/', $l, $m) === 1) {
            return e($m[1]) . self::span('c', $m[2]);
        }
        if (preg_match('/^(\s*(?:-\s+)?)([\w.-]+)(:)(\s*)(.*)$/', $l, $m) === 1) {
            $v = $m[5];
            $val = preg_match('/^["\'].*["\']$/', $v) === 1 ? self::span('s', $v) : (preg_match('/^(true|false|null|yes|no|~)$/i', $v) === 1 ? self::span('k', $v) : (preg_match('/^-?\d+(\.\d+)?$/', $v) === 1 ? self::span('n', $v) : e($v)));
            return e($m[1]) . self::span('a', $m[2]) . e($m[3] . $m[4]) . $val;
        }
        return e($l);
    }

    private static function diffLine(string $l): string
    {
        return match (true) {
            str_starts_with($l, '+') && !str_starts_with($l, '+++') => self::span('add', $l),
            str_starts_with($l, '-') && !str_starts_with($l, '---') => self::span('del', $l),
            str_starts_with($l, '@@') => self::span('k', $l),
            default => e($l),
        };
    }
}
