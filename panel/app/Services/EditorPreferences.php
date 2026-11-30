<?php

declare(strict_types=1);

namespace NimVor\Services;

/** The code editor's per-user settings: what is allowed, the defaults, and a check of anything the browser sends. */
final class EditorPreferences
{
    public const DEFAULTS = [
        'theme' => 'auto',            // auto follows the panel's light/dark mode
        'font_size' => 14,
        'font_family' => 'mono',      // mono, system or code
        'tab_size' => 4,
        'insert_spaces' => true,
        'word_wrap' => false,
        'minimap' => false,
        'sticky_scroll' => true,
        'auto_save' => false,
        'format_on_save' => false,
        'php_validate' => 'before',   // before: check before saving and ask when it fails; warn: check, never block; off
        'line_numbers' => true,
        'fold_gutter' => true,
    ];

    /** @return array<string, mixed> */
    public static function normalize(mixed $in): array
    {
        $in = is_array($in) ? $in : [];
        $out = self::DEFAULTS;
        foreach (['insert_spaces', 'word_wrap', 'minimap', 'sticky_scroll', 'auto_save', 'format_on_save', 'line_numbers', 'fold_gutter'] as $k) {
            if (array_key_exists($k, $in)) {
                $out[$k] = filter_var($in[$k], FILTER_VALIDATE_BOOL);
            }
        }
        $enum = ['theme' => ['auto', 'light', 'dark'], 'font_family' => ['mono', 'system', 'code'], 'php_validate' => ['before', 'warn', 'off']];
        foreach ($enum as $k => $allowed) {
            if (isset($in[$k]) && in_array($in[$k], $allowed, true)) {
                $out[$k] = $in[$k];
            }
        }
        foreach (['font_size' => [10, 28], 'tab_size' => [1, 8]] as $k => [$lo, $hi]) {
            if (isset($in[$k]) && ($v = filter_var($in[$k], FILTER_VALIDATE_INT)) !== false) {
                $out[$k] = max($lo, min($hi, $v));
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public static function fromJson(string $json): array
    {
        return self::normalize($json === '' ? [] : json_decode($json, true));
    }
}
