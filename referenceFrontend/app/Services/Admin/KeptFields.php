<?php

declare(strict_types=1);

namespace App\Services\Admin;

use Illuminate\Container\Attributes\Config;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Psr\Clock\ClockInterface;

/**
 * The fields a person typed into a form that waits for the dialog that confirms it is them, kept apart
 * from the browser's session entry, each in an entry whose own life is the form's end (docs/design.md
 * SEC-19, SEC-59). The session entry lasts as long as the browser's session; a form's fields, a typed
 * secret of a plugin among them, last only the minutes a reauthentication waits. So each is a file of its own on
 * the frontend's own server, encrypted with the frontend's own key as the session store is, whose name
 * holds its end and a digest of the key it is kept under, never the key. A run-out entry is never read,
 * and every one that has run out is removed on the next request of any browser ({@see sweep()}), so a
 * browser that never comes back leaves nothing past its form's end but until someone uses the site.
 */
final readonly class KeptFields
{
    /** The end of every entry's file name. */
    private const string SUFFIX = '.kept';

    /**
     * @param  Encrypter  $encrypter  The frontend's own key, which the session store encrypts with too.
     * @param  ClockInterface  $clock  Whether an entry has run out.
     * @param  string  $directory  Where the entries are kept, on the frontend's own storage volume.
     */
    public function __construct(
        private Encrypter $encrypter,
        private ClockInterface $clock,
        #[Config('session.kept_forms')] private string $directory,
    ) {}

    /**
     * Keep a form's fields under a key until a moment, in place of anything kept under that key.
     *
     * @param  string  $key  The key: the random state the form waits under, or another random value.
     * @param  array<array-key, mixed>  $fields  The fields as the form sent them.
     * @param  int  $until  The form's end, as a Unix time.
     *
     * @throws \RuntimeException When the entry cannot be written.
     */
    public function keep(string $key, #[\SensitiveParameter] array $fields, int $until): void
    {
        $this->forget($key);
        if (! is_dir($this->directory) && ! mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new \RuntimeException('The folder for kept forms cannot be made.');
        }
        $path = $this->directory.'/'.$until.'-'.self::digest($key).self::SUFFIX;
        if (file_put_contents($path, $this->encrypter->encrypt($fields), LOCK_EX) === false) {
            throw new \RuntimeException('A kept form\'s fields cannot be written.');
        }
    }

    /**
     * The fields kept under a key, while their end has not come.
     *
     * @param  string  $key  The key.
     * @return ?array<array-key, mixed> Null when nothing is kept under it, it has run out, or it no longer reads.
     */
    public function read(string $key): ?array
    {
        $now = $this->clock->now()->getTimestamp();
        foreach ($this->filesOf($key) as $path => $until) {
            if ($until <= $now) {
                @unlink($path);

                continue;
            }
            $stored = @file_get_contents($path);
            try {
                $fields = is_string($stored) ? $this->encrypter->decrypt($stored) : null;
            } catch (DecryptException) {
                $fields = null;
            }

            return is_array($fields) ? $fields : null;
        }

        return null;
    }

    /**
     * Forget what is kept under a key.
     *
     * @param  string  $key  The key.
     */
    public function forget(string $key): void
    {
        foreach (array_keys($this->filesOf($key)) as $path) {
            @unlink($path);
        }
    }

    /**
     * Remove every entry whose end has come, whoever it was kept for.
     */
    public function sweep(): void
    {
        $now = $this->clock->now()->getTimestamp();
        foreach (glob($this->directory.'/*'.self::SUFFIX) ?: [] as $path) {
            $until = self::untilOf($path);
            if ($until !== null && $until <= $now) {
                @unlink($path);
            }
        }
    }

    /**
     * The files kept under a key, each with its end.
     *
     * @param  string  $key  The key.
     * @return array<string, int>
     */
    private function filesOf(string $key): array
    {
        $files = [];
        foreach (glob($this->directory.'/*-'.self::digest($key).self::SUFFIX) ?: [] as $path) {
            $until = self::untilOf($path);
            if ($until !== null) {
                $files[$path] = $until;
            }
        }

        return $files;
    }

    /**
     * The end an entry's file name holds.
     *
     * @param  string  $path  The file.
     * @return ?int Null for a file that is not an entry.
     */
    private static function untilOf(string $path): ?int
    {
        return preg_match('/^(\d+)-[0-9a-f]{64}\.kept$/', basename($path), $found) === 1 ? (int) $found[1] : null;
    }

    /**
     * The digest a key is named by on disk.
     *
     * @param  string  $key  The key.
     */
    private static function digest(string $key): string
    {
        return hash('sha256', $key);
    }
}
