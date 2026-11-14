<?php

declare(strict_types=1);

namespace Tests\Unit\Dev;

use App\Support\Dev\DevelopmentSite;
use Illuminate\Config\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Dev\DevelopmentFiles;

/**
 * The development site on two ports (dev/README.md): with MH_DEV_ADDRESS unset it is on loopback under
 * the localhost names, the frontend on 8191 and the server on 8192; set, the web ports and every address
 * follow it; the database stays on loopback; the site file tells the two apps apart by port over HTTPS
 * and by name over HTTP; the certificate covers the address; and production never names the variable.
 */
final class DevelopmentSiteTest extends TestCase
{
    private const string SERVER_ROOT = '/srv/makerhome/server/public';

    private const string FRONTEND_ROOT = '/srv/makerhome/referenceFrontend/public';

    public function test_with_nothing_set_the_ports_are_on_loopback_and_the_addresses_are_the_localhost_names(): void
    {
        $compose = DevelopmentFiles::composeOverride();

        foreach (['"127.0.0.1:8190:80"', '"127.0.0.1:8191:8191"', '"127.0.0.1:8192:8192"', '"127.0.0.1:8432:5432"'] as $port) {
            $this->assertStringContainsString('            - '.$port."\n", $compose);
        }
        $this->assertSame(4, preg_match_all('/^            - "[^"]*:\d+:\d+"$/m', $compose), 'No other port is published.');
        $this->assertStringContainsString("    MH_SERVER_URL: https://server.localhost:8192\n", $compose);
        $this->assertStringContainsString("            MH_SIGN_IN_URL: https://server.localhost:8192\n", $compose);
        $this->assertStringContainsString("            MH_DEV_ADDRESS: \"\"\n", $compose, 'The certificate is given no address.');
        $this->assertStringContainsString("                    - server.localhost\n                    - frontend.localhost\n", $compose);
        $this->assertStringNotContainsString('${', $compose, 'Every variable has its default.');
    }

    public function test_an_address_moves_the_web_ports_and_every_address_and_the_database_stays_on_loopback(): void
    {
        $compose = DevelopmentFiles::composeOverride(['MH_DEV_ADDRESS' => '192.0.2.1']);

        foreach (['"192.0.2.1:8190:80"', '"192.0.2.1:8191:8191"', '"192.0.2.1:8192:8192"', '"127.0.0.1:8432:5432"'] as $port) {
            $this->assertStringContainsString('            - '.$port."\n", $compose);
        }
        $this->assertStringContainsString("    MH_SERVER_URL: https://192.0.2.1:8192\n", $compose);
        $this->assertStringContainsString("            MH_SIGN_IN_URL: https://192.0.2.1:8192\n", $compose);
        $this->assertStringContainsString("            MH_DEV_ADDRESS: \"192.0.2.1\"\n", $compose);
        $this->assertStringContainsString("            MH_API_URL: http://mh-web\n", $compose, 'Inside the stack nothing changes.');
    }

    public function test_the_one_variable_is_the_only_one_the_development_file_reads(): void
    {
        preg_match_all('/\$\{([A-Z0-9_]+)/', DevelopmentFiles::read('compose.override.yml'), $found);

        $this->assertSame(['MH_DEV_ADDRESS'], array_values(array_unique($found[1])));
    }

    /**
     * Each request, by port inside the container and host, and the root the site file serves it from.
     *
     * @return array<string, array{0: int, 1: string, 2: ?string}>
     */
    public static function requests(): array
    {
        return [
            'the frontend over HTTPS by its name' => [DevelopmentSite::FRONTEND_PORT, 'frontend.localhost', self::FRONTEND_ROOT],
            'the frontend over HTTPS by an address' => [DevelopmentSite::FRONTEND_PORT, '192.0.2.1', self::FRONTEND_ROOT],
            'the frontend port asked for the server by name' => [DevelopmentSite::FRONTEND_PORT, 'server.localhost', self::FRONTEND_ROOT],
            'the server over HTTPS by its name' => [DevelopmentSite::SERVER_PORT, 'server.localhost', self::SERVER_ROOT],
            'the server over HTTPS by an address' => [DevelopmentSite::SERVER_PORT, '192.0.2.1', self::SERVER_ROOT],
            'the server port asked for the frontend by name' => [DevelopmentSite::SERVER_PORT, 'frontend.localhost', self::SERVER_ROOT],
            'the server inside the stack over HTTP' => [80, 'mh-web', self::SERVER_ROOT],
            'the server over HTTP by its name' => [80, 'server.localhost', self::SERVER_ROOT],
            'the frontend over HTTP by its name' => [80, 'frontend.localhost', self::FRONTEND_ROOT],
            'HTTP by an address' => [80, '192.0.2.1', null],
            'HTTP by a name it does not know' => [80, 'localhost', null],
            'the HTTPS port it no longer has' => [443, 'server.localhost', null],
        ];
    }

    #[DataProvider('requests')]
    public function test_the_site_file_tells_the_apps_apart_by_port_over_https_and_by_name_over_http(int $port, string $host, ?string $root): void
    {
        $this->assertSame($root, DevelopmentFiles::rootFor(DevelopmentFiles::read('dev/site.conf'), $port, $host));
    }

    public function test_each_app_has_one_block_and_each_https_port_one_site(): void
    {
        $blocks = DevelopmentFiles::serverBlocks(DevelopmentFiles::read('dev/site.conf'));

        $this->assertCount(3, $blocks, 'A catch-all and one block for each app: no second copy of either app\'s rules.');
        foreach ([DevelopmentSite::FRONTEND_PORT, DevelopmentSite::SERVER_PORT] as $port) {
            $this->assertCount(1, array_filter($blocks, static fn (array $block): bool => isset($block['ports'][$port])), "One site listens on {$port}.");
        }
        foreach ($blocks as $block) {
            foreach ($block['names'] as $name) {
                $this->assertStringStartsNotWith('~', $name, 'No block answers names by a pattern.');
            }
        }
    }

    public function test_the_certificate_covers_the_address_in_its_last_section(): void
    {
        $request = DevelopmentFiles::read('dev/certificate.conf');
        $script = DevelopmentFiles::read('dev/webCertificate.sh');

        preg_match_all('/^\[(\w+)\]$/m', $request, $sections);
        $this->assertSame('names', end($sections[1]), 'What the script adds lands in the names.');
        $this->assertStringContainsString("DNS.1 = server.localhost\nDNS.2 = frontend.localhost\n", $request);
        $this->assertStringContainsString('address="${MH_DEV_ADDRESS:-}"', $script);
        $this->assertStringContainsString("printf 'IP.address = %s\\n' \"\$address\"", $script);
        $this->assertStringContainsString('${address:+IPAddress:$address}', $script, 'A certificate that does not cover the address is made again.');
    }

    public function test_no_file_of_the_production_folder_names_the_variable(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(DevelopmentFiles::root().'/production', \FilesystemIterator::SKIP_DOTS));
        $read = 0;
        foreach ($files as $file) {
            /** @var \SplFileInfo $file */
            $text = (string) file_get_contents($file->getPathname());
            $read++;
            $this->assertStringNotContainsString('MH_DEV_', $text, $file->getPathname().' names a variable of the development site.');
        }
        $this->assertGreaterThan(5, $read, 'The production files were read.');
    }

    public function test_the_shared_compose_file_production_runs_under_interpolates_no_variable_of_the_development_site(): void
    {
        $lines = array_filter(explode("\n", DevelopmentFiles::read('compose.yml')), static fn (string $line): bool => ! str_starts_with(ltrim($line), '#'));
        // `$$` is a dollar for the container's own shell, never filled in by Docker Compose.
        preg_match_all('/(?<!\$)\$(?!\$)\{?([A-Za-z_][A-Za-z0-9_]*)/', str_replace('$$', '', implode("\n", $lines)), $variables);

        $this->assertSame(['MH_TUNNEL_TOKEN'], array_values(array_unique($variables[1])), 'compose.yml is merged into production, so it interpolates the tunnel\'s credential alone; its comments may name the rest.');
    }

    /**
     * Each server address, the address it carries, the one a sign-in can return to, the frontend's origin
     * in use and the line the commands print.
     *
     * @return array<string, array{0: ?string, 1: ?string, 2: ?string, 3: string, 4: ?string}>
     */
    public static function serverAddresses(): array
    {
        $local = 'https://frontend.localhost:8191';

        return [
            'nothing set' => ['https://server.localhost:8192', null, null, $local, null],
            'a private address' => ['https://192.0.2.1:8192', '192.0.2.1', '192.0.2.1', 'https://192.0.2.1:8191',
                'The development site is reached from other machines (MH_DEV_ADDRESS is 192.0.2.1), and the sample admin\'s password is known to everyone.'],
            'a loopback address' => ['https://127.0.0.1:8192', '127.0.0.1', null, $local,
                'MH_DEV_ADDRESS is 127.0.0.1, a loopback address, which cannot be used for signing in.'],
            'another loopback address' => ['https://127.0.0.2:8192', '127.0.0.2', null, $local,
                'MH_DEV_ADDRESS is 127.0.0.2, a loopback address, which cannot be used for signing in.'],
            'a name of another server' => ['https://members.example.org', null, null, $local, null],
            'no address' => [null, null, null, $local, null],
        ];
    }

    #[DataProvider('serverAddresses')]
    public function test_the_address_is_read_from_the_servers_own_address(?string $server, ?string $address, ?string $signIn, string $frontend, ?string $notice): void
    {
        $site = new DevelopmentSite(new Repository(['app' => ['url' => $server]]));

        $this->assertSame($address, $site->address());
        $this->assertSame($signIn, $site->signInAddress());
        $this->assertSame($frontend, $site->frontendOrigin());
        $this->assertSame($notice, $site->notice());
    }
}
