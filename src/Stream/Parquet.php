<?php

namespace FQL\Stream;

use FQL\Exception;
use FQL\Interface;

class Parquet extends ParquetProvider
{
    /**
     * @throws Exception\FileNotFoundException
     * @throws Exception\MissingDependencyException when `flow-php/parquet` is not installed
     *                                              or PHP is older than 8.3
     */
    public static function open(string $path): Interface\Stream
    {
        if (file_exists($path) === false || is_readable($path) === false) {
            throw Exception\FileNotFoundException::forPath($path);
        }

        if (!self::isAvailable()) {
            throw Exception\MissingDependencyException::forFormat('Parquet', self::PACKAGE, self::MINIMUM_PHP);
        }

        return new self($path);
    }

    /**
     * @throws Exception\NotImplementedException
     */
    public static function string(string $data): Interface\Stream
    {
        throw new Exception\NotImplementedException([__CLASS__, __FUNCTION__]);
    }
}
