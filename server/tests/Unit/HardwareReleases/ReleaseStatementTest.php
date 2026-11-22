<?php

declare(strict_types=1);

namespace Tests\Unit\HardwareReleases;

use App\Support\HardwareReleases\ReleaseStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\HardwareReleases\ReleaseFixture;

/**
 * A release's statement is written the one way the reader writes it (docs/design.md HW-15): its lines, their
 * order and their encoding, and the signature's line as standard base64 of the raw signature, byte for byte
 * as the reader's own signing tool wrote the fixture's two statements; and the server refuses to write one
 * the reader would refuse to sign or to read.
 */
final class ReleaseStatementTest extends TestCase
{
    public function test_both_statements_are_the_readers_own_byte_for_byte(): void
    {
        $program = ReleaseFixture::program();
        foreach (['forward.statement' => ['0.4.0', null], 'back.statement' => ['0.3.0', '0.4.0']] as $file => [$version, $backFrom]) {
            $statement = new ReleaseStatement('makerhome-reader release', $version, strlen($program), hash('sha256', $program), $backFrom);
            $signature = sodium_crypto_sign_detached($statement->body(), sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(ReleaseFixture::seed())));

            $this->assertSame(ReleaseFixture::file($file), $statement->signedWith($signature), $file);
        }
    }

    public function test_the_signature_covers_every_byte_before_its_line_and_nothing_after(): void
    {
        $text = ReleaseFixture::file('back.statement');
        $at = strrpos($text, "\nsignature ");
        $this->assertIsInt($at);
        $statement = new ReleaseStatement('makerhome-reader release', '0.3.0', strlen(ReleaseFixture::program()), hash('sha256', ReleaseFixture::program()), '0.4.0');

        $signature = base64_decode(substr($text, $at + 11, -1), true);
        if ($signature === false || $signature === '') {
            $this->fail('The signature\'s line is not standard base64.');
        }

        $this->assertSame(substr($text, 0, $at + 1), $statement->body());
        $this->assertTrue(sodium_crypto_sign_verify_detached($signature, $statement->body(), sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(ReleaseFixture::seed()))));
    }

    /**
     * What the reader would refuse to sign or to read.
     *
     * @return array<string, array{0: string, 1: string, 2: int, 3: string, 4: ?string}>
     */
    public static function refused(): array
    {
        $sha = str_repeat('ab', 32);

        return [
            'a version not numbered' => ['makerhome-reader release', 'dev', 10, $sha, null],
            'backFrom lower' => ['makerhome-reader release', '0.3.0', 10, $sha, '0.2.0'],
            'backFrom the same version' => ['makerhome-reader release', '0.3.0', 10, $sha, '0.3'],
            'backFrom not numbered' => ['makerhome-reader release', '0.3.0', 10, $sha, 'next'],
            'an empty program' => ['makerhome-reader release', '0.3.0', 0, $sha, null],
            'a program over 64 MiB' => ['makerhome-reader release', '0.3.0', (64 << 20) + 1, $sha, null],
            'a SHA-256 in capitals' => ['makerhome-reader release', '0.3.0', 10, strtoupper($sha), null],
            'a SHA-256 cut short' => ['makerhome-reader release', '0.3.0', 10, substr($sha, 1), null],
            'a first line of two lines' => ["makerhome-reader release\nversion 9.9.9", '0.3.0', 10, $sha, null],
            'no first line' => ['', '0.3.0', 10, $sha, null],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_statement_the_reader_would_refuse_is_never_written(string $firstLine, string $version, int $sizeBytes, string $sha256, ?string $backFrom): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReleaseStatement($firstLine, $version, $sizeBytes, $sha256, $backFrom);
    }

    public function test_the_largest_program_is_64_mib(): void
    {
        $statement = new ReleaseStatement('makerhome-reader release', '0.3.0', 64 << 20, str_repeat('0', 64), null);

        $this->assertStringContainsString("\nsize 67108864\n", $statement->body());
    }

    public function test_only_a_whole_signature_is_written(): void
    {
        $statement = new ReleaseStatement('makerhome-reader release', '0.3.0', 10, str_repeat('0', 64), null);

        $this->expectException(\InvalidArgumentException::class);

        $statement->signedWith(str_repeat("\0", 63));
    }
}
