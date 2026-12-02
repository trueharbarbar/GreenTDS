<?php

declare(strict_types=1);

namespace GreenTds\ManagementApi\Support;

use GreenTds\ManagementApi\Http\ApiException;

/**
 * Resolves client-supplied relative paths without ever leaving a base directory.
 */
final class SafePath
{
    private const MAX_DEPTH = 24;
    private const MAX_SEGMENT_LENGTH = 200;

    /**
     * Splits a relative path into validated segments.
     *
     * Rejected outright: absolute paths, "." and ".." segments, backslashes,
     * control characters and hidden (dot-prefixed) names such as .htaccess or .user.ini.
     *
     * @return list<string>
     */
    public static function segments(string $relative, string $field = 'path'): array
    {
        if ($relative === '' || !mb_check_encoding($relative, 'UTF-8')) {
            throw Input::invalid($field, 'must be a relative file path');
        }
        if ($relative[0] === '/' || str_contains($relative, '\\') || str_contains($relative, "\0")) {
            throw Input::invalid($field, 'must be a relative path using forward slashes');
        }
        $segments = explode('/', $relative);
        if (count($segments) > self::MAX_DEPTH) {
            throw Input::invalid($field, 'is nested too deeply');
        }
        foreach ($segments as $segment) {
            if (
                $segment === '' || $segment[0] === '.'
                || strlen($segment) > self::MAX_SEGMENT_LENGTH
                || preg_match('/[\x00-\x1F\x7F<>:"|?*]/', $segment) === 1
            ) {
                throw Input::invalid($field, "contains an invalid segment");
            }
        }
        return $segments;
    }

    /**
     * Maps segments onto the filesystem under $base.
     *
     * Symbolic links are resolved first, so a link pointing outside $base is
     * refused whether it is the target itself or any of its parent directories.
     *
     * @param list<string> $segments
     */
    public static function resolve(string $base, array $segments): string
    {
        $realBase = realpath($base);
        if ($realBase === false || !is_dir($realBase)) {
            throw ApiException::notFound('Folder does not exist.');
        }

        $existing = $realBase;
        $remaining = $segments;
        while ($remaining !== []) {
            $candidate = $existing . DIRECTORY_SEPARATOR . $remaining[0];
            if (!file_exists($candidate) && !is_link($candidate)) {
                break;
            }
            $existing = $candidate;
            array_shift($remaining);
        }

        $realExisting = realpath($existing);
        if ($realExisting === false || !self::isInside($realExisting, $realBase)) {
            throw ApiException::forbidden('Path resolves outside the allowed folder.', 'path_not_allowed');
        }
        return $remaining === []
            ? $realExisting
            : $realExisting . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $remaining);
    }

    public static function isInside(string $path, string $base): bool
    {
        return $path === $base || str_starts_with($path, rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    /** Deletes a file or a directory tree without following symbolic links. */
    public static function deleteRecursive(string $path): bool
    {
        if (is_link($path) || !is_dir($path)) {
            return @unlink($path);
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!self::deleteRecursive($path . DIRECTORY_SEPARATOR . $entry)) {
                return false;
            }
        }
        return @rmdir($path);
    }
}
