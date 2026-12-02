<?php

namespace FQL\Exception;

/**
 * A format needs an optional Composer package that is not installed, or that cannot run
 * on the current PHP version. Rule `missing-dependency`, params
 * `['format' => …, 'package' => …, 'php' => …]`, where `php` is the lowest PHP version
 * the package supports.
 */
final class MissingDependencyException extends Exception
{
    public static function forFormat(string $format, string $package, string $minimumPhp): self
    {
        $reason = version_compare(PHP_VERSION, $minimumPhp, '<')
            ? sprintf(
                'Reading %s files requires PHP %s or newer (running %s) and the "%s" package.',
                $format,
                $minimumPhp,
                PHP_VERSION,
                $package
            )
            : sprintf(
                'Reading %s files requires the "%s" package. Install it with "composer require %s".',
                $format,
                $package,
                $package
            );

        $exception = new self($reason);
        $exception->describeSource(
            'missing-dependency',
            ['format' => $format, 'package' => $package, 'php' => $minimumPhp],
            $reason
        );
        return $exception;
    }

    public function getRule(): ?string
    {
        return 'missing-dependency';
    }
}
