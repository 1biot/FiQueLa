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
 * resolved part by part in the same order, a part that does not exist being a folder the
 * write creates, so the path checked and handed to the writer has no symlink left. A
 * symlink to a missing file or folder is followed to where it points, since writing
 * through it creates its target.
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
            : self::resolveForWriting($requestedPath);

        if ($resolvedPath === false) {
            // A missing file that would lie outside the base anyway is reported as outside.
            $wouldBe = $mustExist ? self::resolveForWriting($requestedPath) : false;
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

    /**
     * The path a file at `$path` would be written to, resolved as {@see resolveForWriting()}
     * resolves it, with no `.`, `..` or symlink left in it; a relative path is relative to
     * the current folder. False when the path runs through a symlink loop. `into()` writes,
     * creates folders and creates the target at this path, so that every file function
     * reads it the same.
     */
    public static function resolveWritePath(string $path): string|false
    {
        $path = (string) preg_replace('#[\\\\/]+#', DIRECTORY_SEPARATOR, $path);
        if (!self::isAbsolutePath($path)) {
            $cwd = getcwd();
            if ($cwd === false) {
                return false;
            }
            $path = rtrim($cwd, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
        }
        return self::resolveForWriting($path);
    }

    /**
     * The path of a file on the local file system, as PHP opens it: the file itself, or
     * the path of a `file://` URL (`file:///data/out.csv` and `file://localhost/data/out.csv`
     * are `/data/out.csv`); `null` for any other stream (`php://output`, `s3://…`) and for
     * a `file://` URL with another host, which PHP does not open.
     */
    public static function localPath(string $file): ?string
    {
        // PHP's rule: a scheme of two or more characters (`C://data` is a Windows path).
        if (preg_match('~^([a-z0-9+.\-]{2,})://~i', $file, $match) !== 1) {
            return $file;
        }
        if (strtolower($match[1]) !== 'file') {
            return null;
        }

        // As php_stream_locate_url_wrapper(): the host is empty or localhost, and the
        // slashes before the path are one; on Windows `file://C:/data` is `C:/data`.
        $rest = substr($file, strlen($match[0]));
        if (strncasecmp($rest, 'localhost/', 10) === 0) {
            $rest = substr($rest, 9);
        }
        $windows = DIRECTORY_SEPARATOR === '\\';
        if ($rest !== '' && $rest[0] !== '/' && !($windows && ($rest[1] ?? '') === ':')) {
            return null;
        }
        $rest = ltrim($rest, '/');
        return $windows && ($rest[1] ?? '') === ':' ? $rest : '/' . $rest;
    }

    /** As many symlinks as Linux follows in one path; more, or a loop, is refused. */
    private const MAX_SYMLINKS = 40;

    /**
     * The path a file would be written to, part by part in order as the file system
     * reads it: a part that exists is resolved (`realpath()`, symlinks followed), a `..`
     * goes up from the path resolved so far, and a part that does not exist yet is a
     * folder or file the write creates. So `missing/../linked/../out.csv` is the folder
     * above where `linked` points, whether or not `missing` exists. False when the path
     * runs through a symlink loop, or more symlinks than {@see MAX_SYMLINKS}.
     *
     * A symlink to something that does not exist (yet) is followed to where it points:
     * writing through it creates its target.
     */
    private static function resolveForWriting(string $path): string|false
    {
        [$root, $parts] = self::splitAbsolute($path);
        $current = $root;
        $links = 0;
        while ($parts !== []) {
            $part = array_shift($parts);
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                // Up from the path resolved so far; never above its root.
                $slash = strrpos($current, DIRECTORY_SEPARATOR);
                $current = $slash === false || $slash < strlen($root) ? $root : substr($current, 0, $slash);
                continue;
            }

            $candidate = rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $part;
            if (file_exists($candidate)) {
                $resolved = self::realPath($candidate);
                if ($resolved === false) {
                    return false;
                }
                $current = $resolved;
            } elseif (is_link($candidate)) {
                // A symlink to a missing target, or a loop: continue where it points.
                $target = ++$links <= self::MAX_SYMLINKS ? @readlink($candidate) : false;
                if ($target === false || $target === '') {
                    return false;
                }
                $target = (string) preg_replace('#[\\\\/]+#', DIRECTORY_SEPARATOR, $target);
                if (self::isAbsolutePath($target)) {
                    [$root, $targetParts] = self::splitAbsolute($target);
                    $current = $root;
                } else {
                    $targetParts = explode(DIRECTORY_SEPARATOR, $target);
                }
                $parts = array_merge($targetParts, $parts);
            } else {
                $current = $candidate;
            }
        }

        return $current;
    }

    /**
     * The root of an absolute path (`/`, `C:\\`) and its parts.
     *
     * @return array{string, list<string>}
     */
    private static function splitAbsolute(string $path): array
    {
        if (preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1) {
            $root = strtoupper($path[0]) . ':' . DIRECTORY_SEPARATOR;
            $path = substr($path, 3);
        } else {
            $root = DIRECTORY_SEPARATOR;
        }
        return [$root, preg_split('#[\\\\/]+#', $path) ?: []];
    }

    private static function isPathWithinBase(string $path, string $basePath): bool
    {
        $normalizedBasePath = rtrim($basePath, DIRECTORY_SEPARATOR);
        $basePrefix = $normalizedBasePath . DIRECTORY_SEPARATOR;

        return $path === $normalizedBasePath || str_starts_with($path, $basePrefix);
    }
}
