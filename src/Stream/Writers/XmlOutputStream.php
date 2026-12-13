<?php

namespace FQL\Stream\Writers;

/**
 * A stream wrapper (`fiquela-xml://<id>`) that collects what `\XMLWriter` writes to it, so
 * that {@see XmlWriter} gets the XML as bytes. `\XMLWriter::outputMemory()` returns the
 * XML as a C string before PHP 8.5, cut at the first zero byte, which UTF-16 is full of;
 * a stream gets every byte. Nothing here touches a file: {@see XmlWriter} writes the
 * bytes it takes from here, and checks the write.
 *
 * @internal
 */
final class XmlOutputStream
{
    private const SCHEME = 'fiquela-xml';

    /** @var array<string, string> id => bytes written and not taken yet */
    private static array $buffers = [];

    /** @var resource|null set by PHP */
    public $context;

    private string $id = '';

    /**
     * A new buffer, and the URI `\XMLWriter::openUri()` writes to it with.
     *
     * @return array{string, string} the id and the URI
     */
    public static function open(): array
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $id = bin2hex(random_bytes(8));
        self::$buffers[$id] = '';
        return [$id, self::SCHEME . '://' . $id];
    }

    /** The bytes written since the last call. */
    public static function take(string $id): string
    {
        $bytes = self::$buffers[$id] ?? '';
        if (isset(self::$buffers[$id])) {
            self::$buffers[$id] = '';
        }
        return $bytes;
    }

    /** Drops the buffer; later writes to it are dropped too. */
    public static function release(string $id): void
    {
        unset(self::$buffers[$id]);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- a stream wrapper method
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->id = substr($path, strlen(self::SCHEME . '://'));
        return isset(self::$buffers[$this->id]);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- a stream wrapper method
    public function stream_write(string $data): int
    {
        if (isset(self::$buffers[$this->id])) {
            self::$buffers[$this->id] .= $data;
        }
        return strlen($data);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- a stream wrapper method
    public function stream_flush(): bool
    {
        return true;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- a stream wrapper method
    public function stream_close(): void
    {
    }
}
