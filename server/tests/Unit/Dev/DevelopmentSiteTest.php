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
 * follow it; MH_DEV_SECOND_ADDRESS beside it publishes the web ports there too and adds the frontend's
 * origin, while the server's own address stays the first; the database stays on loopback; the site file
 * tells the two apps apart by port over HTTPS and by name over HTTP; the server reads both addresses and
 * says plainly what is wrong with them; and production never names either variable.
 */
final class DevelopmentSiteTest extends TestCase
{
    private const string SERVER_ROOT = '/srv/makerhome/server/public';

    private const string FRONTEND_ROOT = '/srv/makerhome/referenceFrontend/public';

    public function test_with_nothing_set_the_ports_are_on_loopback_and_the_addresses_are_the_localhost_names(): void
    {
        $compose = DevelopmentFiles::composeOverride();

        $this->assertSame(['127.0.0.1:8190:80', '127.0.0.1:8191:8191', '127.0.0.1:8192:8192', '127.0.0.1:8432:5432'], DevelopmentFiles::publishedPorts($compose), 'No other port is published.');
        $this->assertStringContainsString("    MH_SERVER_URL: https://server.localhost:8192\n", $compose);
        $this->assertStringNotContainsString('MH_SIGN_IN_URL', $compose, 'The frontend never sends a browser to the server.');
        $this->assertStringContainsString("            MH_FRONTEND_ADDRESSES: https://frontend.localhost:8191,https://frontend.localhost:8191,https://frontend.localhost:8191\n", $compose);
        $this->assertStringContainsString("            MH_DEV_ADDRESS: \"\"\n            MH_DEV_SECOND_ADDRESS: \"\"\n", $compose, 'The certificate is given no address.');
        $this->assertStringContainsString("            MH_DEV_SECOND_ADDRESS: \"\"\n", DevelopmentFiles::service($compose, 'mh-server'), 'The server is given no second address.');
        $this->assertStringContainsString("                    - server.localhost\n                    - frontend.localhost\n", $compose);
        $this->assertStringNotContainsString('${', $compose, 'Every variable has its default.');
    }

    public function test_an_address_moves_the_web_ports_and_every_address_and_the_database_stays_on_loopback(): void
    {
        $compose = DevelopmentFiles::composeOverride(['MH_DEV_ADDRESS' => '192.0.2.1']);

        $this->assertSame(['192.0.2.1:8190:80', '192.0.2.1:8191:8191', '192.0.2.1:8192:8192', '127.0.0.1:8432:5432'], DevelopmentFiles::publishedPorts($compose));
        $this->assertStringContainsString("    MH_SERVER_URL: https://192.0.2.1:8192\n", $compose);
        $this->assertStringContainsString("            MH_FRONTEND_ADDRESSES: https://frontend.localhost:8191,https://192.0.2.1:8191,https://frontend.localhost:8191\n", $compose);
        $this->assertStringContainsString("            MH_DEV_ADDRESS: \"192.0.2.1\"\n            MH_DEV_SECOND_ADDRESS: \"\"\n", $compose);
        $this->assertStringContainsString("            MH_API_URL: http://mh-web\n", $compose, 'Inside the stack nothing changes.');
    }

    public function test_a_second_address_publishes_the_web_ports_there_too_and_every_address_of_the_server_stays_the_first(): void
    {
        $compose = DevelopmentFiles::composeOverride(['MH_DEV_ADDRESS' => '192.0.2.1', 'MH_DEV_SECOND_ADDRESS' => '192.0.2.1']);

        $this->assertSame([
            '192.0.2.1:8190:80', '192.0.2.1:8190:80', '192.0.2.1:8191:8191', '192.0.2.1:8191:8191',
            '192.0.2.1:8192:8192', '192.0.2.1:8192:8192', '127.0.0.1:8432:5432',
        ], DevelopmentFiles::publishedPorts($compose));
        $this->assertStringContainsString("    MH_SERVER_URL: https://192.0.2.1:8192\n", $compose);
        $this->assertStringNotContainsString('MH_SIGN_IN_URL', $compose, 'The frontend never sends a browser to the server.');
        $this->assertStringContainsString("            MH_FRONTEND_ADDRESSES: https://frontend.localhost:8191,https://192.0.2.1:8191,https://192.0.2.1:8191\n", $compose);
        $this->assertStringContainsString("            MH_DEV_ADDRESS: \"192.0.2.1\"\n            MH_DEV_SECOND_ADDRESS: \"192.0.2.1\"\n", DevelopmentFiles::service($compose, 'mh-web'), 'The certificate covers both.');
        $this->assertStringContainsString("            MH_DEV_SECOND_ADDRESS: \"192.0.2.1\"\n", DevelopmentFiles::service($compose, 'mh-server'), 'The samples register both.');
    }

    public function test_a_second_address_alone_is_published_beside_loopback_where_the_web_server_refuses_to_start(): void
    {
        $compose = DevelopmentFiles::composeOverride(['MH_DEV_SECOND_ADDRESS' => '192.0.2.1']);

        // Compose cannot leave the line out, so the web server's certificate script refuses it
        // (WebCertificateTest), and nothing answers on the ports.
        $this->assertSame([
            '127.0.0.1:8190:80', '192.0.2.1:8190:80', '127.0.0.1:8191:8191', '192.0.2.1:8191:8191',
            '127.0.0.1:8192:8192', '192.0.2.1:8192:8192', '127.0.0.1:8432:5432',
        ], DevelopmentFiles::publishedPorts($compose));
        $this->assertStringContainsString("            MH_DEV_ADDRESS: \"\"\n            MH_DEV_SECOND_ADDRESS: \"192.0.2.1\"\n", DevelopmentFiles::service($compose, 'mh-web'));
        $this->assertStringContainsString("    MH_SERVER_URL: https://server.localhost:8192\n", $compose);
    }

    public function test_the_second_address_is_given_to_the_server_container_alone_and_never_to_the_block_production_shares(): void
    {
        $compose = DevelopmentFiles::read('compose.override.yml');
        preg_match('/^x-serverEnvironment: &serverEnvironment\n((?:    .*\n)+)/m', $compose, $shared);

        $this->assertStringContainsString('    MH_SERVER_URL:', $shared[1] ?? '', 'The shared block was read.');
        $this->assertStringNotContainsString('MH_DEV_SECOND_ADDRESS', $shared[1] ?? '');
        $this->assertStringContainsString("            <<: *serverEnvironment\n", DevelopmentFiles::service($compose, 'mh-server'), 'The server keeps the whole shared block.');
        foreach (['mh-scheduler', 'mh-worker', 'mh-frontend'] as $service) {
            $this->assertStringNotContainsString('MH_DEV_SECOND_ADDRESS: "', DevelopmentFiles::service($compose, $service), $service.' is not given the variable.');
        }
    }

    public function test_the_plugins_allowed_on_this_machine_reach_every_server_container_that_reads_plugins_and_never_the_shared_block(): void
    {
        $compose = DevelopmentFiles::read('compose.override.yml');
        preg_match('/^x-serverEnvironment: &serverEnvironment\n((?:    .*\n)+)/m', $compose, $shared);

        $this->assertStringContainsString('    MH_SERVER_URL:', $shared[1] ?? '', 'The shared block was read.');
        $this->assertStringNotContainsString('MH_DEV_LIVE_PLUGINS', $shared[1] ?? '', 'Production mirrors the shared block and never reads the list.');
        foreach (['mh-server', 'mh-scheduler', 'mh-worker', 'mh-webhook-worker', 'mh-payment-worker', 'mh-import-worker'] as $service) {
            $text = DevelopmentFiles::service($compose, $service);
            $this->assertStringContainsString("            <<: *serverEnvironment\n", $text, $service.' keeps the whole shared block.');
            $this->assertStringContainsString("            MH_DEV_LIVE_PLUGINS: \"\${MH_DEV_LIVE_PLUGINS:-}\"\n", $text, $service.' is given the list, empty unless .env names some.');
        }
        $this->assertStringNotContainsString('MH_DEV_LIVE_PLUGINS: "', DevelopmentFiles::service($compose, 'mh-frontend'), 'The frontend reads no plugin.');
    }

    public function test_the_three_variables_are_the_only_ones_the_development_file_reads(): void
    {
        preg_match_all('/\$\{([A-Z0-9_]+)/', DevelopmentFiles::read('compose.override.yml'), $found);
        $read = array_values(array_unique($found[1]));
        sort($read);

        $this->assertSame(['MH_DEV_ADDRESS', 'MH_DEV_LIVE_PLUGINS', 'MH_DEV_SECOND_ADDRESS'], $read);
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

    public function test_the_certificate_request_ends_in_its_names_where_the_script_adds_the_addresses(): void
    {
        $request = DevelopmentFiles::read('dev/certificate.conf');

        preg_match_all('/^\[(\w+)\]$/m', $request, $sections);
        $this->assertSame('names', end($sections[1]), 'What the script adds lands in the names (WebCertificateTest runs it).');
        $this->assertStringContainsString("DNS.1 = server.localhost\nDNS.2 = frontend.localhost\n", $request);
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
     * Each server address and second address given, the first address it carries, the second in use, the
     * ones a sign-in can return to, the frontend's origins a sign-in is walked from and the lines the
     * commands print.
     *
     * @return array<string, array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: list<string>, 5: list<string>, 6: list<string>}>
     */
    public static function serverAddresses(): array
    {
        $local = 'https://frontend.localhost:8191';
        $reached = static fn (string $which): string => "The development site is reached from other machines ({$which}), and the sample admin's password is known to everyone.";
        $first = 'https://192.0.2.1:8192';
        $notAnAddress = static fn (string $given): string => "MH_DEV_SECOND_ADDRESS is an IPv4 address of this machine, such as 192.0.2.1, not \"{$given}\", so the web server does not start.";

        return [
            'nothing set' => ['https://server.localhost:8192', null, null, null, [], [$local], []],
            'a private address' => [$first, null, '192.0.2.1', null, ['192.0.2.1'], ['https://192.0.2.1:8191'], [$reached('MH_DEV_ADDRESS is 192.0.2.1')]],
            'a loopback address' => ['https://127.0.0.1:8192', null, '127.0.0.1', null, [], [$local],
                ['MH_DEV_ADDRESS is 127.0.0.1, a loopback address, which cannot be used for signing in.']],
            'another loopback address' => ['https://127.0.0.2:8192', null, '127.0.0.2', null, [], [$local],
                ['MH_DEV_ADDRESS is 127.0.0.2, a loopback address, which cannot be used for signing in.']],
            'a name of another server' => ['https://members.example.org', null, null, null, [], [$local], []],
            'no address' => [null, null, null, null, [], [$local], []],
            'both addresses' => [$first, '192.0.2.1', '192.0.2.1', '192.0.2.1', ['192.0.2.1', '192.0.2.1'], ['https://192.0.2.1:8191', 'https://192.0.2.1:8191'],
                [$reached('MH_DEV_ADDRESS is 192.0.2.1 and MH_DEV_SECOND_ADDRESS is 192.0.2.1')]],
            'the second with space around it' => [$first, ' 192.0.2.1 ', '192.0.2.1', '192.0.2.1', ['192.0.2.1', '192.0.2.1'], ['https://192.0.2.1:8191', 'https://192.0.2.1:8191'],
                [$reached('MH_DEV_ADDRESS is 192.0.2.1 and MH_DEV_SECOND_ADDRESS is 192.0.2.1')]],
            'the second alone' => ['https://server.localhost:8192', '192.0.2.1', null, null, [], [$local],
                ['MH_DEV_SECOND_ADDRESS is 192.0.2.1, but it is used only beside MH_DEV_ADDRESS, which is not set, so the web server does not start: set MH_DEV_ADDRESS too, or take MH_DEV_SECOND_ADDRESS out.']],
            'the second the same as the first' => [$first, '192.0.2.1', '192.0.2.1', null, ['192.0.2.1'], ['https://192.0.2.1:8191'], [$reached('MH_DEV_ADDRESS is 192.0.2.1')]],
            'a loopback second' => [$first, '127.0.0.1', '192.0.2.1', '127.0.0.1', ['192.0.2.1'], ['https://192.0.2.1:8191'],
                [$reached('MH_DEV_ADDRESS is 192.0.2.1'), 'MH_DEV_SECOND_ADDRESS is 127.0.0.1, a loopback address, which cannot be used for signing in.']],
            'a second that is a name' => [$first, 'members.example.org', '192.0.2.1', null, ['192.0.2.1'], ['https://192.0.2.1:8191'],
                [$reached('MH_DEV_ADDRESS is 192.0.2.1'), $notAnAddress('members.example.org')]],
            'a second that is cut short' => [$first, '192.168.50', '192.0.2.1', null, ['192.0.2.1'], ['https://192.0.2.1:8191'],
                [$reached('MH_DEV_ADDRESS is 192.0.2.1'), $notAnAddress('192.168.50')]],
            'a second that is every address' => [$first, '0.0.0.0', '192.0.2.1', null, ['192.0.2.1'], ['https://192.0.2.1:8191'],
                [$reached('MH_DEV_ADDRESS is 192.0.2.1'), $notAnAddress('0.0.0.0')]],
            'a second that is an IPv6 address' => [$first, 'fd00::4', '192.0.2.1', null, ['192.0.2.1'], ['https://192.0.2.1:8191'],
                [$reached('MH_DEV_ADDRESS is 192.0.2.1'), $notAnAddress('fd00::4')]],
            'a loopback first and a second' => ['https://127.0.0.1:8192', '192.0.2.1', '127.0.0.1', '192.0.2.1', ['192.0.2.1'], [$local, 'https://192.0.2.1:8191'],
                [$reached('MH_DEV_SECOND_ADDRESS is 192.0.2.1'), 'MH_DEV_ADDRESS is 127.0.0.1, a loopback address, which cannot be used for signing in.']],
            'an empty second' => [$first, '', '192.0.2.1', null, ['192.0.2.1'], ['https://192.0.2.1:8191'], [$reached('MH_DEV_ADDRESS is 192.0.2.1')]],
        ];
    }

    /**
     * @param  list<string>  $signIn
     * @param  list<string>  $frontends
     * @param  list<string>  $notices
     */
    #[DataProvider('serverAddresses')]
    public function test_the_addresses_are_read_from_the_servers_own_address_and_the_second_given(?string $server, ?string $secondGiven, ?string $address, ?string $second, array $signIn, array $frontends, array $notices): void
    {
        $site = new DevelopmentSite(new Repository(['app' => ['url' => $server, 'development' => ['second_address' => $secondGiven]]]));

        $this->assertSame($address, $site->address());
        $this->assertSame($second, $site->secondAddress());
        $this->assertSame($address !== null && in_array($address, $signIn, true) ? $address : null, $site->signInAddress(), 'The first address alone.');
        $this->assertSame($signIn, $site->signInAddresses());
        $this->assertSame($frontends, $site->frontendOrigins());
        $this->assertSame($frontends[0], $site->frontendOrigin());
        $this->assertSame($notices, $site->notices());
    }
}
