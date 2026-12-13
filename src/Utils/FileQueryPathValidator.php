<?php

namespace FQL\Utils;

use FQL\Exception\InvalidFormatException;
use FQL\Exception\PathNotFoundException;
use FQL\Exception\PathOutsideBaseException;
use FQL\Query\FileQuery;

/**
 * Resolves the file of a FileQuery against a base path and refuses files outside it.
 *
 * A relative path is joined to the base path; an absolute path (`/data/a.json`,
 * `C:\data\a.json`) is taken as written. Either is resolved by the file system, as
 * opening it would: each `..` after the symlink before it, so with `shortcut` a link to
 * `current/products`, `shortcut/../data.json` is `current/data.json`. The result must
 * lie inside the resolved base path. A file that does not exist yet (an INTO target) is
 * the resolved path of its nearest existing folder and the rest; when the rest leads
 * back to existing folders (`missing/../linked`), those are resolved too, so the path
 * checked and handed to the writer has no symlink left. A symlink to a missing file or
 * folder is followed to where it points, since writing through it creates its target.
 */
class FileQueryPathValidator
{
    /**
     * @throws PathNotFoundException when the file does not exist (only with `$mustExist`)
     * @throws PathOutsideBaseException when the file lies outside `$basePath`
     * @throws InvalidFormatException when `$basePath` itself does not exist
     */
    public static function validate(FileQuery $fileQuery, string $basePath, bool $mustExist = true): FileQuery
    {
        if ($fileQuery->file === null) {
            return $fileQuery;
        }

        $resolvedBasePath = realpath($basePath);
        if ($resolvedBasePath === false) {
            throw new InvalidFormatException('Invalid path of file');
        }

        $requestedPath = self::requestedPath($resolvedBasePath, $fileQuery->file);
        $resolvedPath = $mustExist
            ? self::realPath($requestedPath)
            : self::resolveFromNearestExisting($requestedPath);

        if ($resolvedPath === false) {
            // A missing file that would lie outside the base anyway is reported as outside.
            $wouldBe = $mustExist ? self::resolveFromNearestExisting($requestedPath) : false;
            throw $wouldBe !== false && self::isPathWithinBase($wouldBe, $resolvedBasePath)
                ? PathNotFoundException::create($fileQuery->file, $basePath)
                : PathOutsideBaseException::create($fileQuery->file, $basePath);
        }
        if (!self::isPathWithinBase($resolvedPath, $resolvedBasePath)) {
            throw PathOutsideBaseException::create($fileQuery->file, $basePath);
        }

        return $fileQuery->withFile($resolvedPath);
    }

    /**
     * The path of a file as written, `/` and `\` read as the directory separator: an
     * absolute path as it is, a relative one joined to the resolved base. `.` and `..`
     * are left to the file system.
     */
    private static function requestedPath(string $resolvedBasePath, string $file): string
    {
        $file = (string) preg_replace('#[\\\\/]+#', DIRECTORY_SEPARATOR, $file);
        return self::isAbsolutePath($file)
            ? $file
            : rtrim($resolvedBasePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $file;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1
            || str_starts_with($path, '/')
            || str_starts_with($path, '\\');
    }

    /**
     * `realpath()` of a path that exists, or false. PHP's realpath cache can answer for
     * a symlink to a missing file with that missing file (Linux, after a stat of the
     * link), and `realpath()` returns a symlink for a loop reached through another
     * symlink (`/var` → `/private/var` on macOS): the cached entry of the path is
     * dropped first, and a result that does not exist or is still a symlink is false.
     */
    private static function realPath(string $path): string|false
    {
        clearstatcache(true, $path);
        $resolved = realpath($path);
        return $resolved === false || !file_exists($resolved) || is_link($resolved) ? false : $resolved;
    }

    /** As many symlinks as Linux follows in one path; more, or a loop, is refused. */
    private const MAX_SYMLINKS = 40;

    /**
     * The path with its longest existing part resolved by the file system (symlinks,
     * `.` and `..`) and the rest, which does not exist yet, appended and normalized;
     * false when no part of it exists (another drive), or it runs through a symlink
     * loop.
     *
     * A symlink to something that does not exist (yet) counts as existing: writing
     * through it creates the file it points to, so the path continues at its target.
     */
    private static function resolveFromNearestExisting(string $path, int $links = 0): string|false
    {
        $existing = $path;
        while (!file_exists($existing) && !is_link($existing)) {
            $parent = dirname($existing);
            if ($parent === $existing) {
                return false;
            }
            $existing = $parent;
        }

        $rest = substr($path, strlen($existing));
        $resolved = self::realPath($existing);
        if ($resolved === false) {
            // A symlink to a missing target: continue where it points, relative to its folder.
            $target = $links < self::MAX_SYMLINKS ? @readlink($existing) : false;
            if ($target === false || $target === '') {
                return false;
            }
            if (!self::isAbsolutePath($target)) {
                $target = dirname($existing) . DIRECTORY_SEPARATOR . $target;
            }
            return self::resolveFromNearestExisting($target . $rest, $links + 1);
        }

        if (trim($rest, '\\/') === '') {
            return $resolved;
        }
        $joined = self::normalizePath($resolved . DIRECTORY_SEPARATOR . $rest);
        // A `..` in the rest can lead back to folders that exist, a symlink among them
        // (`missing/../linked/out.csv`): resolve the joined path again. It has no `..`
        // left, so the next pass ends.
        return preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $rest) === 1
            ? self::resolveFromNearestExisting($joined, $links + 1)
            : $joined;
    }

    private static function isPathWithinBase(string $path, string $basePath): bool
    {
        $normalizedBasePath = rtrim($basePath, DIRECTORY_SEPARATOR);
        $basePrefix = $normalizedBasePath . DIRECTORY_SEPARATOR;

        return $path === $normalizedBasePath || str_starts_with($path, $basePrefix);
    }

    private static function normalizePath(string $path): string
    {
        $isAbsolute = false;
        $prefix = '';

        if (preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1) {
            $isAbsolute = true;
            $prefix = strtoupper($path[0]) . ':' . DIRECTORY_SEPARATOR;
            $path = substr($path, 3);
        } elseif (str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            $isAbsolute = true;
            $prefix = DIRECTORY_SEPARATOR;
            $path = ltrim($path, "\\/");
        }

        $parts = preg_split('#[\\\\/]+#', $path) ?: [];
        $normalizedParts = [];

        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($normalizedParts !== [] && end($normalizedParts) !== '..') {
                    array_pop($normalizedParts);
                } elseif (!$isAbsolute) {
                    $normalizedParts[] = '..';
                }

                continue;
            }

            $normalizedParts[] = $part;
        }

        return $prefix . implode(DIRECTORY_SEPARATOR, $normalizedParts);
    }
}
