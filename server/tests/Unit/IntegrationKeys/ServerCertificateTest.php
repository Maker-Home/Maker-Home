<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Services\IntegrationKeys\ServerCertificate;
use Illuminate\Config\Repository;
use PHPUnit\Framework\TestCase;
use Tests\Support\IntegrationKeys\TestCertificates;
use Tests\Support\MemoryLogger;

/**
 * The server's certificate (docs/design.md HW-4): a self-signed one is answered by its SHA-256
 * fingerprint, read from the file each time; one from an authority, or none set, is answered null; a file
 * set that cannot be read as a certificate is null and a warning.
 */
final class ServerCertificateTest extends TestCase
{
    public function test_a_self_signed_certificate_gives_its_fingerprint_read_from_the_file_each_time(): void
    {
        $first = TestCertificates::selfSigned();
        $second = TestCertificates::selfSigned();
        $log = new MemoryLogger;
        $certificate = new ServerCertificate(new Repository(['app' => ['server_certificate' => $first['file']]]), $log);

        $this->assertSame($first['fingerprint'], $certificate->fingerprint());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $certificate->fingerprint());
        file_put_contents($first['file'], (string) file_get_contents($second['file']));
        $this->assertSame($second['fingerprint'], $certificate->fingerprint(), 'A certificate replaced is read at the next call.');
        $this->assertSame([], $log->entries());
    }

    public function test_a_certificate_from_an_authority_or_none_set_gives_no_fingerprint(): void
    {
        $log = new MemoryLogger;
        foreach (['from an authority' => TestCertificates::fromAnAuthority(), 'unset' => null, 'empty' => ''] as $case => $file) {
            $this->assertNull((new ServerCertificate(new Repository(['app' => ['server_certificate' => $file]]), $log))->fingerprint(), $case);
        }
        $this->assertSame([], $log->entries(), 'Nothing is logged.');
    }

    public function test_a_file_set_that_cannot_be_read_as_a_certificate_gives_no_fingerprint_and_a_warning(): void
    {
        $missing = TestCertificates::written('');
        unlink($missing);
        foreach (['missing' => $missing, 'not a certificate' => TestCertificates::written("-----BEGIN CERTIFICATE-----\nnotOne\n-----END CERTIFICATE-----\n")] as $case => $file) {
            $log = new MemoryLogger;
            $this->assertNull((new ServerCertificate(new Repository(['app' => ['server_certificate' => $file]]), $log))->fingerprint(), $case);
            $this->assertSame([ServerCertificate::UNREADABLE], $log->messages('warning'), $case);
        }
    }
}
