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
 * `C:\data\a.json`) is taken as written. Either must lie inside the base path once
 * `.`, `..` and symlinks are resolved.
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

        $normalizedBasePath = self::normalizePath($basePath);
        $requestedPath = self::requestedPath($normalizedBasePath, $fileQuery->file);

        $validationPath = $mustExist
            ? realpath($requestedPath)
            : self::resolveNearestExistingPath($requestedPath);

        if ($validationPath === false) {
            // A missing file that would lie outside the base anyway is reported as outside.
            throw self::isPathWithinBase($requestedPath, $normalizedBasePath)
                || self::isPathWithinBase($requestedPath, $resolvedBasePath)
                ? PathNotFoundException::create($fileQuery->file, $basePath)
                : PathOutsideBaseException::create($fileQuery->file, $basePath);
        }
        if (!self::isPathWithinBase($validationPath, $resolvedBasePath)) {
            throw PathOutsideBaseException::create($fileQuery->file, $basePath);
        }

        if ($mustExist) {
            return $fileQuery->withFile($validationPath);
        }

        // The target under the resolved base: the path relative to the base as it is
        // written (or as it resolves), or, for a path that reaches the base only
        // through a symlink, the nearest existing folder resolved and the rest as written.
        foreach ([$normalizedBasePath, $resolvedBasePath] as $base) {
            if (self::isPathWithinBase($requestedPath, $base)) {
                return $fileQuery->withFile(
                    self::joinPath($resolvedBasePath, substr($requestedPath, strlen(rtrim($base, DIRECTORY_SEPARATOR))))
                );
            }
        }

        // Exists: $validationPath is its real path.
        $nearest = self::nearestExistingPath($requestedPath) ?? $requestedPath;
        return $fileQuery->withFile(self::joinPath($validationPath, substr($requestedPath, strlen($nearest))));
    }

    /**
     * The path of a file as the base path sees it, normalized: an absolute path as
     * written, a relative one joined to the base.
     */
    private static function requestedPath(string $normalizedBasePath, string $file): string
    {
        return self::isAbsolutePath($file)
            ? self::normalizePath($file)
            : self::normalizePath($normalizedBasePath . DIRECTORY_SEPARATOR . $file);
    }

    private static function isAbsolutePath(string $path): bool
    {
        return preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1
            || str_starts_with($path, '/')
            || str_starts_with($path, '\\');
    }

    private static function joinPath(string $directory, string $rest): string
    {
        $rest = ltrim($rest, DIRECTORY_SEPARATOR);
        return $rest === ''
            ? $directory
            : rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $rest;
    }

    private static function resolveNearestExistingPath(string $path): string|false
    {
        $candidate = self::nearestExistingPath($path);
        return $candidate === null ? false : realpath($candidate);
    }

    /**
     * The path itself or its nearest ancestor that exists, as written; null when
     * none does.
     */
    private static function nearestExistingPath(string $path): ?string
    {
        $candidate = $path;

        while (!file_exists($candidate)) {
            $parent = dirname($candidate);
            if ($parent === $candidate) {
                return null;
            }

            $candidate = $parent;
        }

        return $candidate;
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
