<?php

declare(strict_types=1);

namespace Tests\Support\HardwareReleases;

/**
 * The fixture both the server's tests and the reader's read (docs/design.md HW-15), in
 * `tests/Fixtures/hardwareRelease/`: a fixed seed in the reader's private key form, a stand-in program, its
 * public key as a reader installs it, and two statements the reader's own signing tool made, one moving
 * forward to 0.4.0 and one going back to 0.3.0 from 0.4.0. Its `make.sh` makes them again.
 */
final class ReleaseFixture
{
    /**
     * One of the fixture's files, every byte of it.
     *
     * @param  string  $name  Its name in the folder.
     *
     * @throws \RuntimeException When it cannot be read.
     */
    public static function file(string $name): string
    {
        $bytes = file_get_contents(dirname(__DIR__, 2).'/Fixtures/hardwareRelease/'.$name);
        if ($bytes === false) {
            throw new \RuntimeException("The release fixture's {$name} cannot be read.");
        }

        return $bytes;
    }

    /**
     * The stand-in program both statements name.
     */
    public static function program(): string
    {
        return self::file('program');
    }

    /**
     * The 32-byte seed in `release.key`, read from its PEM block.
     *
     * @return non-empty-string
     *
     * @throws \RuntimeException When the file is not one block of 32 bytes.
     */
    public static function seed(): string
    {
        $text = self::file('release.key');
        if (preg_match('/\A-----BEGIN MAKERHOME READER RELEASE PRIVATE KEY-----\n([A-Za-z0-9+\/=]+)\n-----END MAKERHOME READER RELEASE PRIVATE KEY-----\n\z/', $text, $match) !== 1) {
            throw new \RuntimeException('The release fixture\'s release.key is not one PEM block.');
        }
        $seed = base64_decode($match[1], true);
        if ($seed === false || $seed === '' || strlen($seed) !== 32) {
            throw new \RuntimeException('The release fixture\'s release.key does not hold a 32-byte seed.');
        }

        return $seed;
    }
}
