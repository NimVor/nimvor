<?php

declare(strict_types=1);

namespace NimVor\Services;

use NimVor\Core\Config;
use NimVor\Support\UserFacingException;

/**
 * Screenshots an administrator uploads for an application of the installer. They live in the panel's data folder
 * (never in the source tree, so an upgrade keeps them) and are shown in the application's details window.
 */
final class AppShotsService
{
    public const MAX_BYTES = 2_000_000;
    public const MAX_PER_APP = 8;
    /** @var array<int, string> image type => extension */
    private const TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    private const MIME = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];

    private readonly string $base;

    public function __construct(Config $config, ?string $base = null)
    {
        $this->base = $base ?? dirname((string) $config->get('database.path', sys_get_temp_dir() . '/nimvor/x.sqlite')) . '/app-shots';
    }

    public static function validSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9-]{1,60}$/', $slug) === 1;
    }

    /** @return list<string> file names, in upload order */
    public function list(string $slug): array
    {
        if (!self::validSlug($slug)) {
            return [];
        }
        $files = glob($this->base . '/' . $slug . '/*.{jpg,png,webp,gif}', GLOB_BRACE) ?: [];
        usort($files, static fn (string $a, string $b): int => filemtime($a) <=> filemtime($b) ?: strcmp($a, $b));
        return array_map('basename', $files);
    }

    /** The file's path and type for serving it, or null when there is no such screenshot. @return array{0: string, 1: string}|null */
    public function find(string $slug, string $file): ?array
    {
        if (!self::validSlug($slug) || preg_match('/^[a-f0-9]{16}\.(jpg|png|webp|gif)$/', $file, $m) !== 1) {
            return null;
        }
        $path = $this->base . '/' . $slug . '/' . $file;
        return is_file($path) ? [$path, self::MIME[$m[1]]] : null;
    }

    /** Checks the image by its content (never its name), keeps it under a random name and returns that name. */
    public function add(string $slug, string $tmpPath): string
    {
        if (!self::validSlug($slug)) {
            throw new UserFacingException('Unknown application.');
        }
        $size = @filesize($tmpPath);
        if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
            throw new UserFacingException('The picture is empty or too large.', 'Use a JPEG, PNG, WebP or GIF image of at most 2 MB.');
        }
        $info = @getimagesize($tmpPath);
        $ext = $info === false ? null : (self::TYPES[$info[2]] ?? null);
        if ($ext === null || $info[0] < 100 || $info[1] < 100 || $info[0] > 6000 || $info[1] > 6000) {
            throw new UserFacingException('This is not a usable picture.', 'Use a JPEG, PNG, WebP or GIF image between 100 and 6000 pixels wide and high.');
        }
        if (count($this->list($slug)) >= self::MAX_PER_APP) {
            throw new UserFacingException('This application already has ' . self::MAX_PER_APP . ' screenshots.', 'Remove one first.');
        }
        $dir = $this->base . '/' . $slug;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new UserFacingException('The screenshot could not be saved.', 'The panel cannot write to its data folder.');
        }
        $name = bin2hex(random_bytes(8)) . '.' . $ext;
        if (!@copy($tmpPath, $dir . '/' . $name)) {
            throw new UserFacingException('The screenshot could not be saved.', 'The panel cannot write to its data folder.');
        }
        @chmod($dir . '/' . $name, 0640);
        return $name;
    }

    public function remove(string $slug, string $file): bool
    {
        $f = $this->find($slug, $file);
        return $f !== null && @unlink($f[0]);
    }
}
