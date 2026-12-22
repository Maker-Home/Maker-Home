<?php

declare(strict_types=1);

namespace Tests\Unit\Dev;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Dev\DevelopmentFiles;

/**
 * dev/webCertificate.sh, run as the web server runs it before nginx starts, on a folder of the test's
 * own: the certificate covers the localhost names and each address set, MH_DEV_ADDRESS and
 * MH_DEV_SECOND_ADDRESS; one that does not cover an address in use is made again; an address that is not
 * an IPv4 address of this machine is refused, and so is a second address set alone, which stops the web
 * server.
 */
final class WebCertificateTest extends TestCase
{
    private const array LOCALHOST_NAMES = ['DNS:server.localhost', 'DNS:frontend.localhost', 'DNS:localhost', 'IPAddress:127.0.0.1'];

    private string $folder = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/webCertificate-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (['development.crt', 'development.key'] as $file) {
            @unlink($this->folder.'/'.$file);
        }
        @rmdir($this->folder);
        parent::tearDown();
    }

    public function test_with_no_address_the_certificate_covers_the_localhost_names_alone(): void
    {
        $made = $this->script([]);

        $this->assertSame(0, $made->getExitCode(), $made->getErrorOutput());
        $this->assertSame(self::LOCALHOST_NAMES, $this->names());
    }

    public function test_the_certificate_covers_the_first_address(): void
    {
        $made = $this->script(['MH_DEV_ADDRESS' => '198.51.100.2']);

        $this->assertSame(0, $made->getExitCode(), $made->getErrorOutput());
        $this->assertSame([...self::LOCALHOST_NAMES, 'IPAddress:198.51.100.2'], $this->names());
    }

    public function test_a_certificate_for_the_first_address_is_made_again_for_both_and_then_left_as_it_is(): void
    {
        $this->script(['MH_DEV_ADDRESS' => '198.51.100.2']);
        $both = ['MH_DEV_ADDRESS' => '198.51.100.2', 'MH_DEV_SECOND_ADDRESS' => '203.0.113.4'];

        $remade = $this->script($both);
        $certificate = (string) file_get_contents($this->folder.'/development.crt');
        $again = $this->script($both);

        $this->assertSame(0, $remade->getExitCode(), $remade->getErrorOutput());
        $this->assertStringContainsString('Making the development certificate for server.localhost and frontend.localhost and 198.51.100.2 and 203.0.113.4.', $remade->getOutput());
        $this->assertSame([...self::LOCALHOST_NAMES, 'IPAddress:198.51.100.2', 'IPAddress:203.0.113.4'], $this->names());
        $this->assertSame(0, $again->getExitCode(), $again->getErrorOutput());
        $this->assertSame('', $again->getOutput(), 'A certificate that covers both is kept.');
        $this->assertSame($certificate, (string) file_get_contents($this->folder.'/development.crt'));
    }

    public function test_a_certificate_for_both_is_made_again_when_the_second_changes(): void
    {
        $this->script(['MH_DEV_ADDRESS' => '198.51.100.2', 'MH_DEV_SECOND_ADDRESS' => '203.0.113.4']);

        $remade = $this->script(['MH_DEV_ADDRESS' => '198.51.100.2', 'MH_DEV_SECOND_ADDRESS' => '203.0.113.9']);

        $this->assertSame(0, $remade->getExitCode(), $remade->getErrorOutput());
        $this->assertContains('IPAddress:203.0.113.9', $this->names());
    }

    public function test_a_second_address_the_same_as_the_first_is_one_address(): void
    {
        $made = $this->script(['MH_DEV_ADDRESS' => '198.51.100.2', 'MH_DEV_SECOND_ADDRESS' => '198.51.100.2']);

        $this->assertSame(0, $made->getExitCode(), $made->getErrorOutput());
        $this->assertStringContainsString('frontend.localhost and 198.51.100.2.', $made->getOutput());
        $this->assertSame([...self::LOCALHOST_NAMES, 'IPAddress:198.51.100.2'], $this->names());
    }

    public function test_a_second_address_alone_is_refused_and_no_certificate_is_made(): void
    {
        $refused = $this->script(['MH_DEV_SECOND_ADDRESS' => '203.0.113.4']);

        $this->assertSame(1, $refused->getExitCode());
        $this->assertSame("MH_DEV_SECOND_ADDRESS is used only beside MH_DEV_ADDRESS, which is not set: set MH_DEV_ADDRESS too, or take MH_DEV_SECOND_ADDRESS out.\n", $refused->getErrorOutput());
        $this->assertFileDoesNotExist($this->folder.'/development.crt');
    }

    /**
     * Each variable and a value of it that is not an IPv4 address of this machine.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function notAddresses(): array
    {
        return [
            'a first that is a name' => ['MH_DEV_ADDRESS', 'members.example.org'],
            'a first that is every address' => ['MH_DEV_ADDRESS', '0.0.0.0'],
            'a second that is a name' => ['MH_DEV_SECOND_ADDRESS', 'members.example.org'],
            'a second that is cut short' => ['MH_DEV_SECOND_ADDRESS', '203.0.113'],
            'a second with a part too large' => ['MH_DEV_SECOND_ADDRESS', '203.0.113.256'],
            'a second that is every address' => ['MH_DEV_SECOND_ADDRESS', '0.0.0.0'],
            'a second that is an IPv6 address' => ['MH_DEV_SECOND_ADDRESS', 'fd00::4'],
        ];
    }

    #[DataProvider('notAddresses')]
    public function test_an_address_that_is_not_an_ipv4_address_of_this_machine_is_refused(string $variable, string $value): void
    {
        $refused = $this->script(['MH_DEV_ADDRESS' => '198.51.100.2', $variable => $value]);

        $this->assertSame(1, $refused->getExitCode());
        $this->assertSame("{$variable} is an IPv4 address of this machine, such as 198.51.100.2, not \"{$value}\".\n", $refused->getErrorOutput());
        $this->assertFileDoesNotExist($this->folder.'/development.crt');
    }

    /**
     * Run the script on the test's folder, with the variables given and no others of the development site.
     *
     * @param  array<string, string>  $variables  MH_DEV_ADDRESS and MH_DEV_SECOND_ADDRESS, where set.
     */
    private function script(array $variables): Process
    {
        $process = new Process(
            ['sh', DevelopmentFiles::root().'/dev/webCertificate.sh', $this->folder, DevelopmentFiles::root().'/dev/certificate.conf'],
            null,
            ['MH_DEV_ADDRESS' => false, 'MH_DEV_SECOND_ADDRESS' => false, ...$variables],
        );
        $process->run();

        return $process;
    }

    /**
     * The names the certificate in the folder covers, as the script reads them.
     *
     * @return list<string> Such as `DNS:server.localhost` and `IPAddress:198.51.100.2`.
     */
    private function names(): array
    {
        $read = new Process(['openssl', 'x509', '-in', $this->folder.'/development.crt', '-noout', '-ext', 'subjectAltName']);
        $read->mustRun();
        $lines = explode("\n", trim($read->getOutput()));

        return explode(',', str_replace(' ', '', (string) end($lines)));
    }
}
