<?php

declare(strict_types=1);

namespace Tests\Support\Files;

/**
 * A file on a failing disk, as PHP's stream layer sees one: it gives the bytes it was opened with, then,
 * at the read after them, raises the notice a read of a damaged sector raises and answers that the read
 * failed. Under Laravel the notice is thrown as an `ErrorException`, which is what a backup meets when a
 * stored file's disk is dying. Opened as `failingDisk://<key>`, with the bytes {@see give()} set for the
 * key.
 */
final class FailingDiskStream
{
    /** The scheme it is opened under. */
    public const string SCHEME = 'failingDisk';

    /** @var array<string, string> The bytes each file gives before it fails, by its key. */
    private static array $bytes = [];

    /** The context PHP gives every stream wrapper: a stream context resource, or null. */
    public mixed $context = null;

    /** The key the file was opened with. */
    private string $key = '';

    /** How many of its bytes have been given. */
    private int $given = 0;

    /**
     * Open a file of the scheme that gives some bytes and then fails, registering the scheme once.
     *
     * @param  string  $bytes  What it gives before it fails.
     */
    public static function give(string $bytes): \SplFileObject
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $key = bin2hex(random_bytes(8));
        self::$bytes[$key] = $bytes;

        return new \SplFileObject(self::SCHEME.'://'.$key, 'rb');
    }

    /**
     * Open it.
     *
     * @param  string  $path  `failingDisk://<key>`.
     * @param  string  $mode  Ignored.
     * @param  int  $options  Ignored.
     * @param  ?string  $openedPath  Ignored.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->key = substr($path, strlen(self::SCHEME.'://'));

        return isset(self::$bytes[$this->key]);
    }

    /**
     * Give the next bytes, or fail as a damaged disk does once they are given.
     *
     * @param  int  $count  How many are asked for.
     */
    public function stream_read(int $count): string|false
    {
        $bytes = self::$bytes[$this->key] ?? '';
        if ($this->given >= strlen($bytes)) {
            trigger_error("fread(): Read of {$count} bytes failed with errno=5 Input/output error", E_USER_NOTICE);

            return false;
        }
        $part = substr($bytes, $this->given, $count);
        $this->given += strlen($part);

        return $part;
    }

    /**
     * It never says it has ended: the disk fails first.
     */
    public function stream_eof(): bool
    {
        return false;
    }

    /**
     * Back to its start.
     *
     * @param  int  $offset  Where to.
     * @param  int  $whence  From where.
     */
    public function stream_seek(int $offset, int $whence): bool
    {
        if ($offset !== 0 || $whence !== SEEK_SET) {
            return false;
        }
        $this->given = 0;

        return true;
    }

    /**
     * Where it is.
     */
    public function stream_tell(): int
    {
        return $this->given;
    }

    /**
     * Nothing to say of it.
     *
     * @return array<int|string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }

    /**
     * Nothing to say of a path.
     *
     * @param  string  $path  The path.
     * @param  int  $flags  Ignored.
     * @return array<int|string, int>
     */
    public function url_stat(string $path, int $flags): array
    {
        return [];
    }
}
