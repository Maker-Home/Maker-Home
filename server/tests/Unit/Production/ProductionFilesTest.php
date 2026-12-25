<?php

declare(strict_types=1);

namespace Tests\Unit\Production;

use App\Console\Front\UpdateCommand;
use App\Console\Front\Workplace;
use App\Http\Middleware\LimitRequestSize;
use App\Http\Middleware\LimitRequestTime;
use App\Support\Api\PlainHttp;
use App\Support\Hooks\HookQueue;
use App\Support\JobQueue\LongQueue;
use App\Support\Payments\PaymentsQueue;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Unit\Search\TypesenseLiveEngineTest;

/**
 * What can be known of production's files without a host: no secret committed, every variable carried and
 * handed to its service, and the site files as the production file says (SEC-68).
 *
 * The frontend's numbers of time are held here to the site files and to the server's own limit, since this
 * test reads every file of the checkout, on a host and in the server's container alike, and the frontend's
 * container mounts only the frontend.
 */
final class ProductionFilesTest extends TestCase
{
    /** Each variable whose value is a secret has a name that ends in one of these. */
    private const array SECRET_ENDINGS = ['_KEY', '_PASSWORD', '_SECRET', '_TOKEN'];

    /** The services production runs, whose PHP starts through production's entrypoint. */
    private const array PHP_SERVICES = ['mh-server', 'mh-frontend', 'mh-scheduler', 'mh-worker', 'mh-long-worker', 'mh-composer'];

    /** The server's services, which share one storage volume and get the server's block. */
    private const array SERVER_SERVICES = ['mh-server', 'mh-scheduler', 'mh-worker', 'mh-long-worker'];

    /** The services that ask the search engine, the only ones on its network beside it. */
    private const array SEARCH_SERVICES = ['mh-server', 'mh-scheduler', 'mh-worker'];

    /** The services that keep and open stored files, which all see the files volume at one path. */
    private const array FILES_SERVICES = ['mh-server', 'mh-scheduler', 'mh-worker'];

    public function test_the_one_template_of_the_environment_holds_no_secret(): void
    {
        $this->assertSame([self::root().'/production/environment/makerhome.env.template'], glob(self::root().'/production/environment/*') ?: [], 'One template, for the one file.');
        foreach (self::assignments(self::template()) as $variable => $value) {
            foreach (self::SECRET_ENDINGS as $ending) {
                if (str_ends_with($variable, $ending)) {
                    $this->assertSame('', $value, 'The template gives '.$variable.' a value.');
                }
            }
        }
    }

    public function test_each_service_is_handed_the_variables_of_its_own_sections_of_the_one_environment_file_and_nothing_else(): void
    {
        $compose = self::production();
        $sections = self::templateSections();
        $services = self::services($compose);

        $this->assertStringNotContainsString('env_file', $compose, 'No service takes a file whole.');
        $this->assertStringContainsString('--env-file '.Workplace::PRODUCTION_ENVIRONMENT_FILE.' <command>', $compose, 'The file says how it is run, with the one environment file.');
        $this->assertStringContainsString('for '.Workplace::PRODUCTION_ENVIRONMENT_FILE.'.', self::template(), 'The template names the file it is copied to.');
        $seen = [];
        foreach ($sections as $title => $section) {
            $this->assertNotSame([], $section['services'], "The section {$title} names the services that read it.");
            foreach ($section['variables'] as $variable) {
                $this->assertArrayNotHasKey($variable, $seen, "{$variable} is written once, in one section.");
                $seen[$variable] = true;
            }
        }
        foreach ($services as $service => $text) {
            $own = [];
            foreach ($sections as $section) {
                if (in_array($service, $section['services'], true)) {
                    $own = [...$own, ...$section['variables']];
                }
            }
            $handed = self::handedVariables($compose, $text);
            foreach ($handed as $variable) {
                $this->assertArrayHasKey($variable, $seen, "{$service} is handed {$variable}, which the template does not have.");
            }
            $this->assertSame(self::sorted($own), $handed, "{$service} is handed the variables of its own sections, each by name, and nothing else.");
        }
        $server = $sections["The server's services (mh-server, mh-scheduler, mh-worker, mh-long-worker)"]['variables'] ?? [];
        $this->assertContains('MH_ENCRYPTION_KEY', $server);
        $frontend = self::handedVariables($compose, $services['mh-frontend']);
        foreach (['MH_ENCRYPTION_KEY', 'MH_ENCRYPTION_KEY_PREVIOUS', 'MH_BACKUP_KEY', 'MH_DB_PASSWORD', 'MH_SEARCH_KEY', 'POSTGRES_PASSWORD', 'TUNNEL_TOKEN'] as $secret) {
            $this->assertNotContains($secret, $frontend, "The frontend is never handed {$secret}.");
        }
        $this->assertSame([], array_values(array_intersect($frontend, $server)), 'The frontend is handed nothing of the server\'s own section.');
        $this->assertSame(['TUNNEL_TOKEN'], self::handedVariables($compose, $services['mh-tunnel']));
        $this->assertStringContainsString("        environment: !override\n", $services['mh-tunnel'], 'The connector keeps nothing of the shared file\'s environment.');
        $this->assertSame(1, preg_match('/^            TYPESENSE_API_KEY: "\$\{MH_SEARCH_KEY\?[^}]+\}"$/m', $services['mh-search']), 'The engine is given the one key under its own name, and a command run without the file is refused.');
        $this->assertSame(1, preg_match_all('/^[^#\n]*\$\{/m', $compose), 'Only the engine\'s key is filled in by Compose: every other variable is named with no value.');
    }

    public function test_the_servers_and_the_frontends_blocks_carry_every_variable_development_gives_them(): void
    {
        $override = (string) file_get_contents(self::root().'/compose.override.yml');
        if (preg_match('/^x-serverEnvironment: &serverEnvironment\n((?:    .*\n)+)/m', $override, $serverBlock) !== 1
            || preg_match('/^    mh-frontend:\n(?:        .*\n)*?        environment:\n((?:            .*\n)+)/m', $override, $frontendBlock) !== 1) {
            $this->fail('compose.override.yml has no server block or no frontend block.');
        }

        $this->assertSame(self::names($serverBlock[1]), self::templateNames('mh-server'));
        $this->assertSame(self::names($frontendBlock[1]), self::templateNames('mh-frontend'));
        $this->assertSame('production', self::assignments(self::template())['MH_ENVIRONMENT']);
    }

    public function test_every_service_is_set_up_for_a_real_host(): void
    {
        $compose = self::production();
        $services = self::services($compose);

        $this->assertStringNotContainsString('development', implode("\n", $services), 'No service takes the development stage.');
        $this->assertStringNotContainsString('ports:', $services['mh-db'], 'The database publishes no port.');
        $this->assertSame(1, preg_match_all('/^        ports:$/m', $compose), 'The web server alone publishes a port.');
        if (preg_match('/^        ports:\n((?:            .*\n)*)/m', $services['mh-web'], $ports) !== 1) {
            $this->fail('mh-web publishes no port.');
        }
        $this->assertSame(['- "443:443"', '- "80:8080"'], array_map(trim(...), array_values(array_filter(explode("\n", $ports[1]), static fn (string $line): bool => trim($line) !== ''))), 'HTTPS, and the host\'s port 80 to the listener of legacy hardware alone: never the container\'s own port 80, which carries the whole API.');
        foreach ($services as $service => $text) {
            $this->assertStringContainsString('logging: *journal', $text, "{$service} logs to the host's journal.");
        }
        foreach (self::PHP_SERVICES as $service) {
            $this->assertStringContainsString('entrypoint: ["/opt/makerhome/production/phpEntrypoint.sh"]', $services[$service], $service);
        }
        foreach (self::SERVER_SERVICES as $service) {
            $this->assertContains('MH_ENCRYPTION_KEY', self::handedVariables($compose, $services[$service]), $service);
            $this->assertStringContainsString('- serverStorage:/var/lib/makerhome/storage', $services[$service], $service);
            $this->assertStringContainsString('- .:/opt/makerhome:ro', $services[$service], "{$service} cannot write into the checkout.");
        }
        $this->assertContains('MH_FRONTEND_KEY', self::handedVariables($compose, $services['mh-frontend']));
        $this->assertStringContainsString('"schedule:work"', $services['mh-scheduler']);
        $this->assertStringContainsString('"queue:work"', $services['mh-worker']);
        $this->assertStringContainsString('profiles: ["tools"]', $services[Workplace::COMPOSER_SERVICE], 'The tool never starts with the rest.');
        $this->assertStringContainsString('target: composer', $services[Workplace::COMPOSER_SERVICE]);
        $this->assertStringContainsString('FROM base AS composer', (string) file_get_contents(self::root().'/dev/Dockerfile'));
        $this->assertSame([], self::handedVariables($compose, $services[Workplace::COMPOSER_SERVICE]), 'No package installed by the tool runs beside a secret.');
        $this->assertStringContainsString('profiles: ["tunnel"]', (string) self::services(self::shared())['mh-tunnel']);
        $this->assertStringNotContainsString('profiles:', $services['mh-tunnel'], 'The connector stays under its profile, so only a command naming it starts it.');
    }

    public function test_four_copies_of_the_worker_take_every_named_queue_of_the_default_job_queue_connection_payments_first_and_deliveries_last(): void
    {
        $queues = require self::root().'/server/config/queue.php';
        $default = $queues['connections'][$queues['default']]['queue'];
        $order = '--queue='.implode(',', [PaymentsQueue::PLUGIN_CALLS, $default, HookQueue::DELIVERIES]);
        $shared = self::services(self::shared());

        foreach (['compose.yml' => $shared, 'production/compose.yml' => self::services(self::production())] as $file => $services) {
            $this->assertSame(1, preg_match_all('/"--queue=[^"]*"/', $services['mh-worker'], $given), "{$file} names the worker's job queues once.");
            $this->assertSame('"'.$order.'"', $given[0][0], "{$file}: every part of the job queue code puts jobs on, in the order the worker takes them.");
        }
        $this->assertStringContainsString("        deploy:\n            replicas: 4\n", $shared['mh-worker'], 'Four copies run by default, in every environment.');
        $this->assertStringContainsString('"-d", "memory_limit=512M"', self::services(self::production())['mh-worker'], 'A worker\'s PHP may take 512 MB in production: a nightly job reads a whole answer from an outside system.');
        $this->assertStringContainsString('"--memory=450"', self::services(self::production())['mh-worker'], 'And stops itself to be restarted short of that.');
        $this->assertStringContainsString('else limit=512M; restart=450; fi', (string) file_get_contents(self::root().'/dev/workerEntrypoint.sh'), 'Development\'s worker takes the same.');
        foreach (self::composeFiles() as $file => $text) {
            $worker = self::services($text)['mh-worker'];
            $this->assertStringNotContainsString('container_name', $worker, "{$file}: a service run several times names no container.");
            $this->assertStringNotContainsString('ports:', $worker, "{$file}: nor publishes a port.");
        }
    }

    public function test_one_copy_of_the_long_worker_takes_the_long_connection_and_its_job_queue_alone(): void
    {
        $queues = require self::root().'/server/config/queue.php';
        $queue = $queues['connections'][LongQueue::CONNECTION]['queue'] ?? null;
        $this->assertSame(LongQueue::CONNECTION, $queue, 'The long connection\'s job queue has its name.');
        $shared = self::services(self::shared());

        foreach (['compose.yml' => $shared, 'production/compose.yml' => self::services(self::production())] as $file => $services) {
            if (preg_match('/^        command: (\[.*\])$/m', $services['mh-long-worker'], $command) !== 1) {
                $this->fail("{$file} gives the long worker no command.");
            }
            $arguments = json_decode($command[1], true);
            $this->assertIsArray($arguments);
            $named = array_values(array_filter(array_slice($arguments, (int) array_search('queue:work', $arguments, true) + 1), static fn (mixed $argument): bool => is_string($argument) && ! str_starts_with($argument, '--')));
            $queuesGiven = array_values(array_filter($arguments, static fn (mixed $argument): bool => is_string($argument) && str_starts_with($argument, '--queue=')));
            $this->assertSame([LongQueue::CONNECTION], $named, "{$file}: the long worker drains the long connection.");
            $this->assertSame(['--queue='.$queue], $queuesGiven, "{$file}: and its job queue alone.");
        }
        $this->assertStringNotContainsString('replicas', $shared['mh-long-worker'], 'One copy runs by default.');
        foreach (self::composeFiles() as $file => $text) {
            $worker = self::services($text)['mh-long-worker'];
            $this->assertStringNotContainsString('container_name', $worker, "{$file}: a service that may run several times names no container.");
            $this->assertStringNotContainsString('ports:', $worker, "{$file}: nor publishes a port.");
        }
    }

    public function test_what_runs_is_the_shared_file_with_the_production_file_over_it_and_the_shared_file_publishes_nothing(): void
    {
        $shared = self::services(self::shared());
        $production = self::services(self::production());

        $this->assertDoesNotMatchRegularExpression('/^\s+ports:/m', self::shared(), 'A port in the shared file would reach production through the merge.');
        foreach ($shared as $service => $text) {
            $this->assertTrue(
                isset($production[$service]) || str_contains($text, 'profiles:'),
                "{$service} of compose.yml is neither set up by the production file nor kept under a profile.",
            );
        }
    }

    public function test_the_services_that_keep_and_open_stored_files_see_the_files_volume_at_one_path_and_the_frontend_never_does(): void
    {
        $shared = self::services(self::shared());
        $production = self::services(self::production());

        foreach (self::FILES_SERVICES as $service) {
            $this->assertStringContainsString('- files:/var/lib/makerhome/files', $shared[$service], "{$service} in compose.yml");
            $this->assertStringContainsString('- files:/var/lib/makerhome/files', $production[$service], "{$service} in the production file");
        }
        $this->assertStringNotContainsString('files:/', $shared['mh-frontend']);
        $this->assertStringNotContainsString('files:/', $production['mh-frontend']);
        $this->assertSame(1, preg_match('/^    files:$/m', self::shared()), 'compose.yml declares the volume.');
        $this->assertSame(1, preg_match('/^    files:$/m', self::production()), 'The production file declares the volume, in its own project.');
    }

    public function test_a_requests_body_is_written_to_memory_alone_by_the_web_server_and_by_both_apps_php_in_every_compose_file(): void
    {
        $pool = (string) file_get_contents(self::root().'/dev/phpFpmRequestTemp.conf');
        if (preg_match('/^php_admin_value\[sys_temp_dir\] = (\S+)$/m', $pool, $temp) !== 1) {
            $this->fail('PHP-FPM\'s temporary folder is not named.');
        }
        $this->assertStringContainsString("php_admin_value[upload_tmp_dir] = {$temp[1]}\n", $pool, 'Uploaded files go to the same folder.');
        $this->assertStringNotContainsString('sys_temp_dir', (string) file_get_contents(self::root().'/dev/phpIni.ini'), 'A command keeps the container\'s own temporary folder.');
        $memory = static fn (string $target): string => "            - type: tmpfs\n              target: {$target}\n              tmpfs:\n                  size: ";
        $mount = '- ./dev/phpFpmRequestTemp.conf:/usr/local/etc/php-fpm.d/zz-makerhome-requestTemp.conf:ro';

        foreach (self::composeFiles() as $file => $compose) {
            $services = self::services($compose);
            $this->assertStringContainsString($memory('/var/cache/nginx/client_temp'), $services['mh-web'], "{$file}: nginx's body buffer is memory.");
            foreach (['mh-server', 'mh-frontend'] as $service) {
                $this->assertStringContainsString($memory($temp[1]), $services[$service], "{$file}: {$service}'s temporary folder is memory, the frontend's too, which sends and fetches files.");
                $this->assertStringContainsString($mount, $services[$service], "{$file}: {$service}'s pool takes the folder.");
            }
        }
    }

    public function test_an_answer_too_large_for_nginxs_buffers_waits_for_its_caller_and_is_never_written_to_the_web_servers_disk(): void
    {
        foreach (['dev/site.conf', 'production/site.conf.template'] as $site) {
            $text = (string) file_get_contents(self::root().'/'.$site);
            $this->assertSame(1, preg_match_all('/fastcgi_max_temp_file_size/', $text), "{$site} sets it once, and no location sets it again.");
            $this->assertSame(1, preg_match('/^fastcgi_max_temp_file_size 0;$/m', $text), "{$site}: for every app, at the top of the file.");
        }
    }

    public function test_the_doors_size_limit_is_above_the_servers_and_the_memory_folders_are_sized_from_it_and_from_the_workers(): void
    {
        $limits = [];
        foreach (['dev/site.conf', 'production/site.conf.template'] as $site) {
            $this->assertSame(1, preg_match_all('/^client_max_body_size (\d+)m;$/m', (string) file_get_contents(self::root().'/'.$site), $found), "{$site} names its size limit once.");
            $limits[] = (int) $found[1][0] * 1024 * 1024;
        }
        $this->assertSame($limits[0], $limits[1], 'Development and production take the same bodies.');
        $body = $limits[0];
        $this->assertGreaterThan(LimitRequestSize::DEFAULT_BYTES, $body, 'A request past the server\'s limit reaches the server, which refuses it in its own envelope, and not nginx\'s page.');
        $workers = ['mh-server' => self::workers('dev/phpFpmServer.conf'), 'mh-frontend' => self::workers('dev/phpFpmRequestTemp.conf')];
        $comments = (string) preg_replace('/\n\s*#\s*/', ' ', self::production());
        if (preg_match_all('/a cap sized for (\d+)(?: server)? workers, the most the install\'s formula gives against PostgreSQL\'s default of 100 connections/', $comments, $caps) !== 2) {
            $this->fail('production/compose.yml says, at both caps, the count of server workers they are sized for and why.');
        }
        $this->assertSame([27, 27], array_map(intval(...), $caps[1]), 'The connections term\'s most against a hundred: (100 - 19) / 3.');

        foreach (self::composeFiles() as $file => $compose) {
            $services = self::services($compose);
            $server = $file === 'production/compose.yml' ? 27 : $workers['mh-server'];
            foreach (['mh-server' => $server, 'mh-frontend' => $workers['mh-frontend']] as $service => $count) {
                $this->assertGreaterThanOrEqual(($count + 1) * 2 * $body, self::tmpfsSize($services[$service], '/var/lib/makerhome/requestTemp'), "{$file}: {$service}'s folder holds two bodies for each of its own workers, its own and the copy it passes on, and a worker more.");
            }
            $this->assertGreaterThanOrEqual(($server + $workers['mh-frontend'] + 2) * $body, self::tmpfsSize($services['mh-web'], '/var/cache/nginx/client_temp'), "{$file}: nginx's buffer holds a body for each worker of both apps and two more.");
        }
    }

    public function test_the_install_writes_the_least_of_the_cpus_memory_and_connections_terms_and_the_frontend_half_less_one(): void
    {
        $byCpu = self::serverWorkers(8, (int) (7.7 * 1024 * 1024), 100);
        $byConnections = self::serverWorkers(32, 128 * 1024 * 1024, 100);
        $byMemory = self::serverWorkers(32, 4 * 1024 * 1024, 400);

        $this->assertSame(['12', '5'], [$byCpu['MH_SERVER_WORKERS'], $byCpu['MH_FRONTEND_CONCURRENCY']], 'Eight CPUs, 7.7 GB and a hundred connections: one and a half a CPU, and (12 - 2) / 2.');
        $this->assertSame(['27', '12'], [$byConnections['MH_SERVER_WORKERS'], $byConnections['MH_FRONTEND_CONCURRENCY']], 'A hundred connections less nineteen, three a worker.');
        $this->assertSame('9', $byMemory['MH_SERVER_WORKERS'], '4 GB less 3.3 GB at 80 MB a worker.');
        $file = self::environmentCopy();
        $tooSmall = new Process(['bash', self::root().'/production/serverWorkers.sh', '1', (string) (4 * 1024 * 1024), '100', $file]);
        $tooSmall->run();
        $this->assertSame(1, $tooSmall->getExitCode(), 'A host that gives fewer than four workers is refused.');
        $this->assertSame(self::template(), file_get_contents($file), 'And nothing is written.');
        unlink($file);
    }

    public function test_production_writes_the_hosts_number_of_workers_into_a_pool_file_php_fpm_reads_after_every_one_that_sets_it(): void
    {
        $entrypoint = (string) file_get_contents(self::root().'/production/phpEntrypoint.sh');

        $this->assertStringContainsString('if [ "${1:-}" = php-fpm ] && [ -d /opt/makerhome/server ]; then', $entrypoint, 'The server\'s PHP-FPM alone.');
        $this->assertStringContainsString('if ! [[ "${MH_SERVER_WORKERS:-}" =~ ^[1-9][0-9]*$ ]]; then', $entrypoint, 'A value that is not a whole number above nought stops it.');
        $writes = 'printf \'[www]\npm.max_children = %s\n\' "$MH_SERVER_WORKERS" > /usr/local/etc/php-fpm.d/';
        if (preg_match('/^    '.preg_quote($writes, '/').'(\S+)$/m', $entrypoint, $file) !== 1) {
            $this->fail('The entrypoint writes the number as the pool\'s pm.max_children into a file of php-fpm.d.');
        }
        $this->assertLessThan((int) strpos($entrypoint, 'exec setpriv'), (int) strpos($entrypoint, $file[1]), 'It is written as root, before the account takes over.');
        $pools = ['zz-makerhome-server.conf' => 'dev/phpFpmServer.conf', 'zz-makerhome-requestTemp.conf' => 'dev/phpFpmRequestTemp.conf', 'zz-makerhome.conf' => 'dev/phpFpm.conf'];
        $this->assertStringContainsString('COPY phpFpm.conf /usr/local/etc/php-fpm.d/zz-makerhome.conf', (string) file_get_contents(self::root().'/dev/Dockerfile'));
        foreach ($pools as $name => $source) {
            $setsIt = preg_match('/^pm\.max_children = /m', (string) file_get_contents(self::root().'/'.$source)) === 1;
            $this->assertTrue(! $setsIt || strcmp($name, $file[1]) < 0, "{$name} sets the number of workers and is read after the host's, which then would not win.");
        }
        $this->assertStringContainsString('            MH_SERVER_WORKERS:', self::services(self::production())['mh-server'], 'The server is handed the number.');
        $this->assertStringNotContainsString('MH_SERVER_WORKERS', self::services(self::production())['mh-frontend'], 'The frontend is not.');
    }

    public function test_the_servers_php_keeps_ten_workers_ready_in_development_and_the_frontend_keeps_five(): void
    {
        $server = (string) file_get_contents(self::root().'/dev/phpFpmServer.conf');

        $this->assertSame(1, preg_match('/^pm = static$/m', $server), 'The server\'s workers are all started and kept ready, not forked under a burst.');
        $this->assertSame(10, self::workers('dev/phpFpmServer.conf'), 'Development keeps ten; production takes the host\'s number (production/serverWorkers.sh).');
        $this->assertSame(5, self::workers('dev/phpFpmRequestTemp.conf'), 'The frontend keeps five.');
        $concurrency = intdiv(self::workers('dev/phpFpmServer.conf') - 2, 2);
        $override = (string) file_get_contents(self::root().'/compose.override.yml');
        $this->assertStringContainsString('    MH_SERVER_WORKERS: "10"', $override, 'Development says its ten.');
        $this->assertStringContainsString('            MH_FRONTEND_CONCURRENCY: "'.$concurrency.'"', $override, 'And its concurrency by the install\'s rule, (W - 2) / 2.');
        $template = self::assignments(self::template());
        $this->assertSame(['10', (string) $concurrency], [$template['MH_SERVER_WORKERS'], $template['MH_FRONTEND_CONCURRENCY']], 'The template starts a host at development\'s numbers, which the install replaces.');
    }

    public function test_the_frontend_reaches_the_web_server_alone_and_never_the_servers_php_or_the_database(): void
    {
        $shared = self::services(self::shared());
        $production = self::services(self::production());
        $expected = ['mh-web' => ['frontend', 'server'], 'mh-frontend' => ['frontend'], Workplace::COMPOSER_SERVICE => ['tools']];
        foreach ([...self::SERVER_SERVICES, 'mh-db'] as $service) {
            $expected[$service] = in_array($service, self::SEARCH_SERVICES, true) ? ['server', 'search'] : ['server'];
        }

        foreach ($expected as $service => $networks) {
            $this->assertSame($networks, self::networks($production[$service]), $service);
            if (isset($shared[$service])) {
                $this->assertStringNotContainsString('networks:', $shared[$service], "{$service}: a network in the shared file would be merged in.");
            }
        }
        $this->assertSame(1, preg_match('/^networks:\n    # .*\n    frontend:\n    # .*\n    server:\n    # .*\n    tools:\n/m', self::production()), 'The production file declares the three networks.');
    }

    public function test_the_search_engine_is_pinned_publishes_no_port_and_shares_an_internal_network_with_the_servers_three_alone(): void
    {
        $files = self::composeFiles();
        $shared = self::services($files['compose.yml']);
        $override = self::services($files['compose.override.yml']);
        $production = self::services($files['production/compose.yml']);

        $this->assertStringContainsString('image: typesense/typesense:30.2'."\n", $shared['mh-search'], 'The image is pinned at one release.');
        $this->assertSame(['search'], self::networks($shared['mh-search']), 'It is on its own network alone.');
        $this->assertStringContainsString('- searchData:/data', $shared['mh-search']);
        $this->assertStringContainsString('mem_limit: 512m', $shared['mh-search']);
        $this->assertStringNotContainsString('depends_on', $shared['mh-search']);
        $this->assertSame(1, preg_match('/^    search:\n        internal: true$/m', $files['compose.yml']), 'Its network reaches nothing outside.');
        $this->assertSame(1, preg_match('/^    # .*\n(?:    # .*\n)*    searchData:$/m', $files['compose.yml']), 'Its volume is declared, with why it is not backed up.');
        foreach ($files as $name => $text) {
            $services = self::services($text);
            if (isset($services['mh-search'])) {
                $this->assertStringNotContainsString('ports:', $services['mh-search'], "{$name}: the search engine publishes no port.");
                $this->assertStringNotContainsString('expose:', $services['mh-search'], $name);
            }
            foreach ($services as $service => $lines) {
                if (in_array('search', self::networks($lines), true)) {
                    $this->assertContains($service, [...self::SEARCH_SERVICES, 'mh-search'], "{$name}: {$service} is not one that asks the search engine.");
                }
            }
        }
        foreach (self::SEARCH_SERVICES as $service) {
            $this->assertSame(['default', 'search'], self::networks($override[$service]), "{$service} reaches the engine in development.");
            $this->assertSame(['server', 'search'], self::networks($production[$service]), "{$service} reaches the engine in production.");
        }
        $this->assertSame([], self::networks($override['mh-frontend']), 'The frontend is on the default network alone in development.');
        $this->assertSame(['MH_SEARCH_KEY'], self::handedVariables($files['production/compose.yml'], $production['mh-search']), 'Its key is from the host alone, and nothing else.');
        $this->assertStringContainsString('logging: *journal', $production['mh-search']);
        $server = self::assignments(self::template());
        $this->assertSame(['mh-search', '8108', ''], [$server['MH_SEARCH_HOSTNAME'] ?? null, $server['MH_SEARCH_PORT'] ?? null, $server['MH_SEARCH_KEY'] ?? null], 'The server reaches the engine by its host and port, and the one key is left empty.');
        $this->assertArrayNotHasKey('TYPESENSE_API_KEY', $server, 'The key is written once, under the server\'s name for it.');
        foreach ([...$files, 'makerhome.env.template' => self::template()] as $name => $text) {
            $this->assertStringNotContainsString('MH_OWN_SERVICES', $text, "{$name}: the engine is named by the search variables alone.");
        }
        if (preg_match('/^    MH_SEARCH_HOSTNAME: mh-search\n    MH_SEARCH_PORT: "8108"\n    MH_SEARCH_KEY: (\S+)$/m', $files['compose.override.yml'], $serverKey) !== 1) {
            $this->fail('Development names the engine by its host, its port and its key, as production does.');
        }
        if (preg_match('/^            TYPESENSE_API_KEY: (\S+)$/m', $override['mh-search'], $key) !== 1) {
            $this->fail('Development gives the engine no key.');
        }
        $this->assertSame($key[1], $serverKey[1], 'The development server\'s key is the development engine\'s.');
        $this->assertSame([TypesenseLiveEngineTest::HOSTNAME, TypesenseLiveEngineTest::PORT, TypesenseLiveEngineTest::KEY], ['mh-search', 8108, $key[1]], 'The test against the development engine calls it as the development server does.');
    }

    public function test_the_servers_php_listens_on_a_socket_the_web_server_alone_shares_and_on_no_port(): void
    {
        $files = self::composeFiles();
        $pool = (string) file_get_contents(self::root().'/dev/phpFpmServer.conf');

        preg_match_all('/^listen = (.+)$/m', $pool, $listens);
        $this->assertSame(['/run/mhServer/fpm.sock'], $listens[1], 'PHP-FPM of the server listens on its socket, once, and on no port.');
        foreach (['dev/site.conf', 'production/site.conf.template'] as $site) {
            $text = (string) file_get_contents(self::root().'/'.$site);
            $this->assertSame(4, preg_match_all('#fastcgi_pass unix:/run/mhServer/fpm\.sock;#', $text), "{$site} hands the server's PHP to the socket: from its own block, and from each of legacy hardware's three calls.");
            $this->assertStringNotContainsString('mh-server:9000', $text, $site);
        }
        foreach ($files as $name => $text) {
            $this->assertDoesNotMatchRegularExpression('/\b9000\b/', $text, "{$name}: no service names PHP-FPM's port.");
            foreach (self::services($text) as $service => $lines) {
                if (str_contains($lines, 'serverSocket:')) {
                    $this->assertContains($service, ['mh-server', 'mh-web'], "{$name}: {$service} is given the server's PHP socket.");
                }
                if (in_array('search', self::networks($lines), true) && $service !== 'mh-search') {
                    $this->assertContains($service, self::SEARCH_SERVICES, "{$name}: {$service} is on the engine's network.");
                }
            }
        }
        $shared = self::services($files['compose.yml']);
        foreach (['mh-server', 'mh-web'] as $service) {
            $this->assertStringContainsString('            - serverSocket:/run/mhServer'."\n", $shared[$service], "{$service} shares the socket's volume at one path.");
        }
        $this->assertSame(1, preg_match('/^    # .*\n(?:    # .*\n)*    serverSocket:$/m', $files['compose.yml']), 'The socket\'s volume is declared, with why.');
        $this->assertStringContainsString('socket=/run/mhServer', (string) file_get_contents(self::root().'/production/phpEntrypoint.sh'), 'In production the socket\'s folder is the account\'s, which PHP-FPM runs as.');
    }

    public function test_the_search_engine_runs_with_a_read_only_root_no_capability_and_no_gain_of_privilege(): void
    {
        $engine = self::services(self::shared())['mh-search'];

        $this->assertStringContainsString("        read_only: true\n", $engine);
        $this->assertStringContainsString("        cap_drop:\n            - ALL\n", $engine);
        $this->assertStringContainsString("        security_opt:\n            - no-new-privileges:true\n", $engine);
        $this->assertStringContainsString("        tmpfs:\n            - /tmp:size=16m\n", $engine, 'Its one writable place beside its data is a small /tmp in memory.');
        foreach (self::composeFiles() as $name => $text) {
            $services = self::services($text);
            if (isset($services['mh-search'])) {
                $this->assertStringNotContainsString('read_only: false', $services['mh-search'], $name);
                $this->assertStringNotContainsString('cap_add', $services['mh-search'], $name);
                $this->assertStringNotContainsString('privileged', $services['mh-search'], $name);
            }
        }
    }

    public function test_the_composer_tool_writes_the_two_vendor_folders_and_nothing_else_of_the_checkout(): void
    {
        $tool = self::services(self::production())[Workplace::COMPOSER_SERVICE];

        $this->assertStringContainsString("        volumes:\n            - .:/opt/makerhome:ro\n", $tool, 'The checkout, the entrypoint root runs among it, is read only to the tool.');
        preg_match_all('/^            - type: bind\n              source: (\S+)\n              target: (\S+)\n              bind:\n                  create_host_path: false\n/m', $tool, $writable, PREG_SET_ORDER);
        $this->assertSame(
            [['./server/vendor', '/opt/makerhome/server/vendor'], ['./referenceFrontend/vendor', '/opt/makerhome/referenceFrontend/vendor']],
            array_map(static fn (array $mount): array => [$mount[1], $mount[2]], $writable),
        );
        $this->assertSame(1, preg_match('/^        volumes:\n((?:            .*\n)+)/m', $tool, $volumes));
        $this->assertSame(3, preg_match_all('/^            - /m', $volumes[1] ?? ''), 'No other mount.');
        $this->assertStringNotContainsString('environment: !reset', $tool);
        $this->assertStringNotContainsString('MH_', $tool, 'The tool is given nothing of the server\'s.');
    }

    public function test_the_scheduler_and_the_connector_write_their_logs_where_the_rules_say(): void
    {
        $services = self::services(self::production());

        $this->assertStringContainsString('command: ["php", "/opt/makerhome/server/artisan", "schedule:work", "--run-output-file=/proc/1/fd/2"]', $services['mh-scheduler'], 'Each minute\'s run writes to the container\'s standard error, not through the scheduler\'s standard output.');
        $this->assertStringEndsWith("exec php /opt/makerhome/server/artisan schedule:work --run-output-file=/proc/1/fd/2\n", (string) file_get_contents(self::root().'/dev/schedulerEntrypoint.sh'), 'Development\'s scheduler does the same.');
        $this->assertStringContainsString('command: ["tunnel", "--no-autoupdate", "--loglevel", "fatal", "--transport-loglevel", "fatal", "run"]', $services['mh-tunnel'], 'The connector logs no request\'s address.');
    }

    public function test_a_stop_gives_a_job_in_hand_and_a_scheduled_run_time_to_finish(): void
    {
        $services = self::services(self::production());

        if (preg_match('/^        stop_grace_period: (\d+)s$/m', $services['mh-worker'], $grace) !== 1) {
            $this->fail('The worker has no grace period at a stop.');
        }
        $this->assertGreaterThanOrEqual(90, (int) $grace[1], 'An ordinary job, a call to a payment company and an incoming webhook\'s walk finish before the worker is killed.');
        if (preg_match('/^        stop_grace_period: (\d+)s$/m', $services['mh-scheduler'], $tick) !== 1) {
            $this->fail('The scheduler has no grace period at a stop.');
        }
        $this->assertGreaterThan(60, (int) $tick[1], 'A minute\'s run finishes before the scheduler is killed.');
        if (preg_match('/^        stop_grace_period: (\d+)s$/m', $services['mh-long-worker'], $long) !== 1) {
            $this->fail('The long worker has no grace period at a stop.');
        }
        $this->assertGreaterThanOrEqual(600, (int) $long[1], 'An import run in flight finishes before the long worker is killed, and mh update --stop-workers waits for it.');
        $update = (string) file_get_contents(self::root().'/server/app/Console/Front/UpdateCommand.php');
        $this->assertStringContainsString('A job a worker is still running 90 seconds after the stop is ended', $update, 'mh update --stop-workers says what its stop does to a job in flight, with the same number.');
        $this->assertStringContainsString('An import run gets ten minutes to finish', $update, 'And what it does to an import run, with the long worker\'s number.');
    }

    public function test_the_entrypoint_stops_a_service_whose_account_cannot_write_where_its_runs_are_written(): void
    {
        $entrypoint = (string) file_get_contents(self::root().'/production/phpEntrypoint.sh');
        $check = (int) strpos($entrypoint, 'setpriv --reuid="${owner%%:*}" --regid="${owner##*:}" --clear-groups sh -c \': >> "$1"\' sh "$tried"');

        $this->assertGreaterThan(0, $check, 'The stream is tried as the account, after root is dropped.');
        $this->assertGreaterThan((int) strpos($entrypoint, 'chown --dereference'), $check, 'It is tried once the streams have been given to the account.');
        $this->assertLessThan((int) strpos($entrypoint, 'exec setpriv'), $check);
        $this->assertStringContainsString('--run-output-file=*)', $entrypoint);
        $this->assertMatchesRegularExpression('/sh "\$tried"; then\n\s+echo "[^"]+" >&2\n\s+exit 1\n/', $entrypoint, 'A service that cannot write its runs stops at start, saying why.');
        $this->assertStringContainsString('/proc/1/fd/*) tried="/proc/self/fd/${runOutput#/proc/1/fd/}"', $entrypoint, 'The stream is tried through the child\'s own file table: the account may not look inside root\'s, and process 1 is root until the exec.');
        $this->assertStringContainsString('"--run-output-file=/proc/1/fd/2"', self::services(self::production())['mh-scheduler'], 'The scheduler is the service the check is for.');
    }

    public function test_the_profile_line_of_install_step_one_writes_the_line_into_the_first_profile_the_login_shell_reads(): void
    {
        $readme = (string) file_get_contents(self::root().'/production/README.md');
        if (preg_match("/^sudo -u makerhome -H sh -c '([^']+)'$/m", $readme, $line) !== 1) {
            $this->fail('The script is handed to sh untouched, not through a login shell that would expand it first.');
        }
        $this->assertStringNotContainsString("sudo -iu makerhome sh -c '", $readme);
        $home = sys_get_temp_dir().'/profileHome'.bin2hex(random_bytes(4));
        mkdir($home, 0700, true);
        touch($home.'/.profile');

        foreach ([[], ['.bash_profile']] as $made) {
            foreach ($made as $file) {
                touch($home.'/'.$file);
            }
            $run = new Process(['sh', '-c', $line[1]], self::root(), ['HOME' => $home]);
            $run->run();
            $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        }

        $this->assertSame('export COMPOSE_FILE=compose.yml:production/compose.yml COMPOSE_ENV_FILES='.Workplace::PRODUCTION_ENVIRONMENT_FILE."\n", file_get_contents($home.'/.profile'), 'With .profile alone, the line goes there.');
        $this->assertSame('export COMPOSE_FILE=compose.yml:production/compose.yml COMPOSE_ENV_FILES='.Workplace::PRODUCTION_ENVIRONMENT_FILE."\n", file_get_contents($home.'/.bash_profile'), 'Where .bash_profile is made, bash reads it first, and the line goes there.');
    }

    public function test_the_lost_server_and_going_back_put_the_stored_files_back_once_the_server_alone_runs_on_the_restored_database_and_code(): void
    {
        $lost = self::readmeSection('### A lost server');
        $back = self::readmeSection('### Going back');

        foreach (['A lost server' => $lost, 'Going back' => $back] as $name => $steps) {
            $restore = (int) strpos($steps, './mh backup restore <');
            $files = (int) strpos($steps, './mh backup restore-files <');
            $this->assertGreaterThan(0, $files, "{$name}: the stored files are put back.");
            $this->assertGreaterThan($restore, $files, "{$name}: after the database is restored.");
            $this->assertGreaterThan((int) strpos($steps, 'MH_DB'), $files, "{$name}: once the server runs on the restored database, whose records name the files.");
        }
        $this->assertLessThan(
            (int) strpos($lost, 'Then start every service'),
            (int) strpos($lost, './mh backup restore-files <'),
            'On a lost server the files are back before the scheduler can make a backup that lacks them.',
        );
        $this->assertLessThan(
            (int) strpos($back, 'Start everything on the old code'),
            (int) strpos($back, './mh backup restore-files <'),
            'Going back, too, the files are back before any service but the server starts.',
        );
        $this->assertLessThan((int) strpos($back, './mh backup restore-files <'), (int) strpos($back, 'up -d --build --force-recreate mh-server`'), 'Going back starts the server alone first.');
        $checkout = (int) strpos($lost, 'git checkout <the commit the restore printed>');
        $this->assertGreaterThan((int) strpos($lost, './mh backup restore <'), $checkout, 'A lost server puts the code at the version the restore printed.');
        $this->assertLessThan((int) strpos($lost, './mh backup restore-files <'), $checkout, 'It does so before the stored files are put back.');
        $this->assertMatchesRegularExpression('/storedFiles-\.\*-<its batch>/', $lost, 'Step 3 looks for the stored files of the same batch.');
        $this->assertStringContainsString('./mh files unrecorded', $back, 'Going back names the files kept since the backup, which no record names now.');
        $this->assertStringNotContainsString('not in the database\'s backup', self::readme().self::production());
    }

    public function test_the_lost_servers_step_three_names_the_newest_backup_by_the_time_in_its_name(): void
    {
        if (preg_match('#^\s*(ls /var/lib/makerhome/backups \| [^\n]+)$#m', self::readmeSection('### A lost server'), $command) !== 1) {
            $this->fail('The lost server\'s step 3 names no command that lists the drive.');
        }
        $drive = sys_get_temp_dir().'/backupDrive'.bin2hex(random_bytes(4));
        mkdir($drive, 0700, true);
        $now = time();
        $stamp = static fn (int $daysAgo): string => gmdate('Ymd\\THis\\Z', $now - $daysAgo * 86400);
        $newest = 'database-'.$stamp(1).'-2.mhbk';
        // A copy of the drive kept no file times: the older backup's file is the newer one.
        foreach ([$newest => $now - 3000, 'database-'.$stamp(2).'-1.mhbk' => $now - 2000, 'auditTrail-'.$stamp(0).'-3.mhbk' => $now - 1000] as $name => $time) {
            touch($drive.'/'.$name, $time);
        }
        touch($drive.'/.mh-backup-folder');

        $run = new Process(['sh', '-c', str_replace('/var/lib/makerhome/backups', $drive, $command[1])]);
        $run->run();

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $this->assertSame($newest."\n", $run->getOutput(), 'The name alone, which mh backup restore takes, of the newest backup of the database.');
    }

    public function test_the_site_file_fills_in_only_the_host_names_web_env_gives_answers_the_hosts_address_by_the_server_and_logs_no_query_string(): void
    {
        $site = (string) file_get_contents(self::root().'/production/site.conf.template');
        preg_match_all('/\$\{([A-Z_]+)\}/', $site, $filled);

        $this->assertSame(['MH_FRONTEND_HOST', 'MH_SERVER_HOST'], array_values(array_unique(self::sorted($filled[1]))));
        $this->assertSame(['MH_FRONTEND_HOST', 'MH_SERVER_HOST'], self::templateNames('mh-web'));
        if (preg_match("/^log_format makerHome '([^']*)';$/m", $site, $format) !== 1) {
            $this->fail('The site file has no log format.');
        }
        foreach (['$request_uri', '$args', '$query_string', '$request '] as $withQuery) {
            $this->assertStringNotContainsString($withQuery, $format[1]);
        }
        $this->assertStringNotContainsString('listen 80 ssl', $site);
        $this->assertSame(1, preg_match('/^server \{\n    listen 443 ssl default_server;\n(?:    .*\n|\n)*?    server_name \$\{MH_SERVER_HOST\} mh-web;$/m', $site), 'The server\'s block is the default on 443, so the host\'s address reaches the server.');
        $this->assertStringNotContainsString('ssl_reject_handshake', $site, 'No connection by the host\'s address is refused at the handshake.');
        $this->assertStringContainsString('"$request_method $uri"', $format[1], 'The path alone is logged.');
    }

    public function test_each_site_file_takes_plain_http_from_legacy_hardware_for_the_three_calls_alone_and_names_every_other_plain_listener_direct(): void
    {
        $expected = PlainHttp::CALLS;
        sort($expected);
        foreach (['production/site.conf.template' => '8080', 'dev/site.conf' => '8193'] as $file => $port) {
            $site = (string) file_get_contents(self::root().'/'.$file);
            $blocks = self::serverBlocks($site);
            $legacy = array_values(array_filter($blocks, static fn (string $block): bool => str_contains($block, 'legacyHardware')));
            $this->assertCount(1, $legacy, $file.' has one listener of legacy hardware.');
            $block = $legacy[0];
            preg_match_all('/^\s*listen ([^;]+);/m', $block, $listens);
            $this->assertSame([$port], $listens[1], $file.': it listens on its own port alone, with no TLS.');
            $this->assertSame(1, count(array_filter($blocks, static fn (string $other): bool => preg_match('/^\s*listen '.$port.'\b/m', $other) === 1)), $file.': it is the one server of its port.');
            $this->assertStringNotContainsString('ssl', $block, $file);
            $this->assertSame(1, preg_match_all('/fastcgi_param MH_LISTENER legacyHardware;/', $block), $file.': the listener is named once.');
            preg_match_all('/location = (\S+)\s*\{\s*limit_except (\w+)\s*\{ deny all; \}\s*fastcgi_pass [^;]+; \}/', $block, $locations, PREG_SET_ORDER);
            $taken = array_map(static fn (array $location): array => [$location[2], $location[1]], $locations);
            sort($taken);
            $this->assertSame($expected, $taken, $file.': the three calls of the server\'s own list, each with its one method.');
            $this->assertSame(4, preg_match_all('/^\s*location /m', $block), $file.': the three and the fallback, and no other.');
            $this->assertMatchesRegularExpression('#location / \{ return 404; \}#', $block, $file);
            $this->assertSame(0, preg_match('/\{[^{}]*fastcgi_param/', (string) preg_replace('/^server \{/', '', $block)), $file.': no location writes a fastcgi_param, so those of the server\'s level stand.');
            foreach ($blocks as $other) {
                if ($other === $block || ! str_contains($other, 'fastcgi_pass') || preg_match('/^\s*listen (80|\d+)(?: default_server)?;/m', $other) !== 1) {
                    continue;
                }
                $this->assertStringContainsString('set $listener direct;', $other, $file.': every other plain listener names itself direct.');
            }
        }
        $override = (string) file_get_contents(self::root().'/compose.override.yml');
        foreach (['8190:80', '8193:8193'] as $published) {
            $this->assertSame(2, substr_count($override, '}:'.$published.'"'), 'compose.override.yml publishes '.$published);
        }
        $lines = explode("\n", $override);
        $this->assertSame(
            str_replace('8190:80', '8193:8193', implode("\n", preg_grep('/8190:80/', $lines) ?: [])),
            implode("\n", preg_grep('/8193:8193/', $lines) ?: []),
            'Development publishes 8193 on the same addresses as the other web ports.',
        );
    }

    public function test_the_frontends_numbers_of_time_agree_with_the_web_server_and_the_servers_limit(): void
    {
        $frontend = (string) file_get_contents(self::root().'/referenceFrontend/config/frontend.php');
        $number = static function (string $key) use ($frontend): int {
            if (preg_match("/^    '{$key}' => (\\d+),$/m", $frontend, $found) !== 1) {
                self::fail("referenceFrontend/config/frontend.php sets no {$key}.");
            }

            return (int) $found[1];
        };
        foreach (['dev/site.conf', 'production/site.conf.template'] as $site) {
            $text = (string) file_get_contents(self::root().'/'.$site);
            $this->assertSame(1, preg_match_all('/^\s*fastcgi_read_timeout (\d+)s;$/m', $text, $limits), $site.' names the web server\'s limit once.');
            $this->assertSame($number('web_server_limit_seconds'), (int) $limits[1][0], $site.' gives up on the frontend when the frontend\'s lock and deadline are reckoned to.');
        }
        if (preg_match('/^request_terminate_timeout = (\d+)s$/m', (string) file_get_contents(self::root().'/dev/phpFpm.conf'), $terminate) !== 1) {
            self::fail('dev/phpFpm.conf names no terminate time.');
        }
        $this->assertSame($number('web_server_limit_seconds'), (int) $terminate[1], 'PHP-FPM ends a frontend request at the limit the frontend\'s lock is reckoned from.');
        $this->assertGreaterThan(LimitRequestTime::GREATEST_SECONDS, $number('token_address_wait_seconds'), 'The frontend waits for the token address longer than the server lets a request run at the greatest time limit it may be set to, so a renewal is answered with its tokens or its rollback.');
    }

    public function test_the_entrypoint_gives_the_containers_streams_to_the_account_before_dropping_root_and_the_update_record_and_lock_are_kept_out_of_git(): void
    {
        $entrypoint = (string) file_get_contents(self::root().'/production/phpEntrypoint.sh');
        $this->assertTrue(is_executable(self::root().'/production/phpEntrypoint.sh'));
        $this->assertLessThan(
            (int) strpos($entrypoint, 'exec setpriv'),
            (int) strpos($entrypoint, 'chown --dereference "$owner" "/proc/$$/fd/1" "/proc/$$/fd/2"'),
            'The container\'s streams are the account\'s before root is dropped, so PHP-FPM can open its log. Whether it then does, on a real host, is one of the install\'s checks.',
        );
        $ignored = explode("\n", (string) file_get_contents(self::root().'/production/.gitignore'));
        $this->assertContains('/'.basename(UpdateCommand::HISTORY_FILE), $ignored);
        $this->assertContains('/'.basename(UpdateCommand::LOCK_FILE), $ignored);
        $this->assertSame('production', dirname(UpdateCommand::HISTORY_FILE));
        $this->assertSame('production', dirname(UpdateCommand::LOCK_FILE));
        $mh = (string) file_get_contents(self::root().'/mh');
        $this->assertStringContainsString("is_file('".Workplace::PRODUCTION_ENVIRONMENT_FILE."')", $mh, 'mh knows a production host by the same file before it can load the front.');
        $this->assertStringContainsString("if (! is_file('".Workplace::PRODUCTION_ENVIRONMENT_FILE."') && is_file('".Workplace::EARLIER_ENVIRONMENT_FILE."')) {", $mh, 'A host that keeps the six files of before and not the one is refused.');
    }

    public function test_the_command_that_makes_every_server_service_again_names_each_service_handed_the_master_key(): void
    {
        $compose = self::production();
        $taking = array_keys(array_filter(self::services($compose), static fn (string $service): bool => in_array('MH_ENCRYPTION_KEY', self::handedVariables($compose, $service), true)));
        if (preg_match('/^2\. .*?`(docker compose [^`]*--force-recreate[^`]*)`/m', self::readmeSection('## Keys'), $command) !== 1) {
            $this->fail('production/README.md, Keys, has no step 2 that makes services again.');
        }
        preg_match_all('/(?<=\s)(mh-[a-z-]+)/', $command[1], $named);

        $this->assertNotSame([], $taking);
        $this->assertSame(self::sorted($taking), self::sorted($named[1]), 'Step 2 makes again every service handed the master key, and no other, so none still encrypts under the old key.');
    }

    public function test_production_alone_has_the_code_cache_of_the_server_and_the_frontend_look_for_changed_files_once_a_minute(): void
    {
        $mount = '- ./production/opcache.ini:/usr/local/etc/php/conf.d/zz-makerhome-production.ini:ro';
        $services = self::services(self::production());

        $this->assertSame(['opcache.validate_timestamps' => '1', 'opcache.revalidate_freq' => '60'], self::iniSettings('production/opcache.ini'));
        foreach (['mh-server', 'mh-frontend'] as $service) {
            $this->assertStringContainsString($mount, $services[$service], "{$service}'s PHP-FPM serves a file mh update changed within a minute, with no restart.");
        }
        $this->assertSame(2, substr_count(self::production(), 'production/opcache.ini:'), 'The command line\'s services run without the cache.');
        foreach (['compose.yml', 'compose.override.yml'] as $file) {
            $this->assertStringNotContainsString('opcache', self::composeFiles()[$file], "{$file}: development sees an edit at once.");
        }
    }

    public function test_production_alone_preloads_and_only_in_the_servers_php_fpm(): void
    {
        $mount = '- ./production/opcachePreload.ini:/usr/local/etc/php/conf.d/zz-makerhome-preload.ini:ro';
        $services = self::services(self::production());

        $this->assertSame(['opcache.preload' => '/opt/makerhome/production/preload.php'], self::iniSettings('production/opcachePreload.ini'));
        $this->assertStringContainsString('- .:/opt/makerhome:ro', $services['mh-server'], 'The script is at that path in the server\'s container.');
        $this->assertStringContainsString("\$root.'/vendor/laravel/framework/src',\n    ];", (string) file_get_contents(self::root().'/production/preload.php'), 'The framework alone is preloaded: the server\'s own classes change at an update, which reloads nothing for them.');
        $this->assertStringContainsString($mount, $services['mh-server']);
        $this->assertSame(1, substr_count(self::production(), 'production/opcachePreload.ini:'), 'No other service preloads.');
        foreach (['compose.yml', 'compose.override.yml'] as $file) {
            $this->assertStringNotContainsString('preload', self::composeFiles()[$file], "{$file}: a preloaded file would never see an edit.");
        }
    }

    public function test_the_code_cache_holds_every_file_of_the_server_with_preloading_and_the_jit_left_off(): void
    {
        $settings = self::iniSettings('dev/phpIni.ini');

        $this->assertSame('384', $settings['opcache.memory_consumption'] ?? null);
        $this->assertSame('96', $settings['opcache.interned_strings_buffer'] ?? null);
        $this->assertSame('32531', $settings['opcache.max_accelerated_files'] ?? null, 'One of PHP\'s primes, so the table is the size set.');
        foreach (['opcache.validate_timestamps', 'opcache.preload', 'opcache.jit', 'opcache.jit_buffer_size', 'opcache.enable_cli'] as $left) {
            $this->assertArrayNotHasKey($left, $settings, "{$left} stays at PHP's default everywhere but where production's own file says.");
        }
    }

    public function test_the_install_and_going_back_build_both_apps_routes_and_views_and_development_builds_none(): void
    {
        $compose = 'docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" ';
        $builds = [
            $compose.'mh-server php server/artisan route:cache',
            $compose.'mh-server php server/artisan view:cache',
            $compose.'mh-server php server/artisan mh:catalogues:cache',
            $compose.'mh-frontend php artisan route:cache',
            $compose.'mh-frontend php artisan view:cache',
        ];
        $install = self::readmeSection('### 4. The images, the packages and the server');

        foreach ([$compose.'mh-server php server/artisan package:discover', $compose.'mh-frontend php artisan package:discover'] as $discover) {
            $after = (int) strpos($install, $discover);
            $this->assertGreaterThan(0, $after, 'The install finds both apps\' packages.');
            foreach ($builds as $build) {
                $this->assertGreaterThan($after, (int) strpos($install, $build), "The install: {$build}, once the packages are found.");
            }
        }
        foreach (['artisan config:cache', 'artisan event:cache', 'artisan optimize'] as $never) {
            $this->assertStringNotContainsString($never, self::readme(), "Production never runs {$never}: a cached configuration would stop a restart taking a changed environment, and optimize:clear empties the cache of sign-in waits.");
        }
        foreach (['### Going back', '### A lost server'] as $heading) {
            $this->assertMatchesRegularExpression('/git checkout <[^>]+>`, and run step 4\'s commands again/', self::readmeSection($heading), "{$heading} builds the old code's packages, routes and views with the install's commands.");
        }

        $development = [...array_values(array_diff_key(self::composeFiles(), ['production/compose.yml' => true])), ...array_map(static fn (string $file): string => (string) file_get_contents($file), glob(self::root().'/dev/*.sh') ?: [])];
        foreach (['route:cache', 'view:cache', 'config:cache', 'event:cache', 'optimize'] as $cache) {
            $this->assertStringNotContainsString($cache, implode("\n", $development), "Development builds no {$cache}: a route added and not built again would answer 404.");
        }
        $this->assertStringContainsString('APP_ROUTES_CACHE: /var/lib/makerhome/storage/bootstrapCache/routes.php', self::shared(), 'The route cache is kept in each service\'s storage volume, never in the checkout.');
        $this->assertStringContainsString('rm -f "$storage/bootstrapCache/routes.php"', (string) file_get_contents(self::root().'/dev/phpEntrypoint.sh'), 'One built in development by hand goes at the next start.');
    }

    /**
     * The three compose files, by name.
     *
     * @return array<string, string>
     */
    private static function composeFiles(): array
    {
        return ['compose.yml' => self::shared(), 'compose.override.yml' => (string) file_get_contents(self::root().'/compose.override.yml'), 'production/compose.yml' => self::production()];
    }

    /**
     * The number of workers a PHP-FPM pool file names.
     *
     * @param  string  $pool  The pool file's path from the repository's root.
     */
    private static function workers(string $pool): int
    {
        if (preg_match_all('/^pm\.max_children = (\d+)$/m', (string) file_get_contents(self::root().'/'.$pool), $children) !== 1) {
            self::fail("{$pool} names its number of workers once.");
        }

        return (int) $children[1][0];
    }

    /**
     * What the install's script writes into a copy of the environment file, for a host of these facts.
     *
     * @param  int  $cpus  The host's vCPUs.
     * @param  int  $memoryKb  Its memory, in kB, as /proc/meminfo gives it.
     * @param  int  $connections  PostgreSQL's max_connections.
     * @return array<string, string> Each variable's value in the file after it, by name.
     */
    private static function serverWorkers(int $cpus, int $memoryKb, int $connections): array
    {
        $file = self::environmentCopy();
        $run = new Process(['bash', self::root().'/production/serverWorkers.sh', (string) $cpus, (string) $memoryKb, (string) $connections, $file]);
        $run->run();
        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $written = self::assignments((string) file_get_contents($file));
        unlink($file);

        return $written;
    }

    /**
     * A copy of the environment file's template, as the install makes it, in a folder of the test's own.
     */
    private static function environmentCopy(): string
    {
        $file = sys_get_temp_dir().'/makerhomeEnvironment'.bin2hex(random_bytes(4));
        file_put_contents($file, self::template());

        return $file;
    }

    /**
     * The size of the memory folder a service mounts at a path.
     *
     * @param  string  $service  The service's lines.
     * @param  string  $target  Where it is mounted.
     */
    private static function tmpfsSize(string $service, string $target): int
    {
        if (preg_match('/^              target: '.preg_quote($target, '/').'\n              tmpfs:\n                  size: (\d+)$/m', $service, $size) !== 1) {
            self::fail("No memory folder with a size is mounted at {$target}.");
        }

        return (int) $size[1];
    }

    /**
     * The server blocks of a site file, each from its opening line to its closing brace.
     *
     * @param  string  $site  The site file.
     * @return list<string>
     */
    private static function serverBlocks(string $site): array
    {
        preg_match_all('/^server \{\n.*?^\}$/ms', $site, $blocks);

        return $blocks[0];
    }

    /**
     * The checkout's root.
     */
    private static function root(): string
    {
        return dirname(__DIR__, 4);
    }

    /**
     * The one written page of production.
     */
    private static function readme(): string
    {
        return (string) file_get_contents(self::root().'/production/README.md');
    }

    /**
     * One section of the written page: from its heading line to the next heading of the same or a higher
     * level, or the end.
     *
     * @param  string  $heading  The heading line, its marks included (`## Keys`).
     */
    private static function readmeSection(string $heading): string
    {
        $level = strlen($heading) - strlen(ltrim($heading, '#'));
        $next = '/^#{1,'.$level.'} /m';
        $readme = self::readme();
        $start = strpos($readme, $heading."\n");
        if ($start === false) {
            self::fail("production/README.md has no section {$heading}.");
        }
        $body = substr($readme, $start + strlen($heading) + 1);
        $end = preg_match($next, $body, $found, PREG_OFFSET_CAPTURE) === 1 ? (int) $found[0][1] : strlen($body);

        return substr($body, 0, $end);
    }

    /**
     * The shared compose file, which production merges its own over.
     */
    private static function shared(): string
    {
        return (string) file_get_contents(self::root().'/'.Workplace::PRODUCTION_COMPOSE_FILES[0]);
    }

    /**
     * The production compose file.
     */
    private static function production(): string
    {
        return (string) file_get_contents(self::root().'/'.Workplace::PRODUCTION_COMPOSE_FILES[1]);
    }

    /**
     * The networks one service of a compose file names, in the file's order.
     *
     * @param  string  $service  The service's lines.
     * @return list<string>
     */
    private static function networks(string $service): array
    {
        if (preg_match('/^        networks:\n((?:            - .*\n)+)/m', $service, $block) !== 1) {
            return [];
        }
        preg_match_all('/- (\S+)/', $block[1], $names);

        return $names[1];
    }

    /**
     * The template of the host's one environment file.
     */
    private static function template(): string
    {
        return (string) file_get_contents(self::root().'/production/environment/makerhome.env.template');
    }

    /**
     * The template's sections, each headed `### <title> (<the services that read it>)`, with the services
     * it names and the variables under it, those commented out (`#NAME=`) among them.
     *
     * @return array<string, array{services: list<string>, variables: list<string>}>
     */
    private static function templateSections(): array
    {
        $services = [];
        $variables = [];
        $title = null;
        foreach (explode("\n", self::template()) as $line) {
            if (str_starts_with($line, '### ')) {
                $title = substr($line, 4);
                preg_match('/\(([^)]*)\)$/', $title, $named);
                preg_match_all('/mh-[a-z-]+/', $named[1] ?? '', $found);
                $services[$title] = $found[0];
                $variables[$title] = [];
            } elseif ($title !== null && preg_match('/^#?([A-Z][A-Z0-9_]*)=/', $line, $variable) === 1) {
                $variables[$title][] = $variable[1];
            }
        }
        $sections = [];
        foreach ($services as $heading => $named) {
            $sections[$heading] = ['services' => $named, 'variables' => $variables[$heading]];
        }

        return $sections;
    }

    /**
     * The variables the template sets for one service, those commented out left out, in order of name.
     *
     * @param  string  $service  The service, as the sections' headings name it.
     * @return list<string>
     */
    private static function templateNames(string $service): array
    {
        $assigned = self::assignments(self::template());
        $names = [];
        foreach (self::templateSections() as $section) {
            if (in_array($service, $section['services'], true)) {
                $names = [...$names, ...array_filter($section['variables'], static fn (string $variable): bool => array_key_exists($variable, $assigned))];
            }
        }

        return self::sorted($names);
    }

    /**
     * The variables of the host's environment file one service of the production file is handed: each it
     * names with no value, and each its values fill in, its environment block followed where it is an
     * alias of another service's, in order of name.
     *
     * @param  string  $compose  The production file.
     * @param  string  $service  The service's lines.
     * @return list<string>
     */
    private static function handedVariables(string $compose, string $service): array
    {
        if (preg_match('/^        environment: \*(\w+)$/m', $service, $alias) === 1) {
            preg_match('/^        environment: &'.$alias[1].'\n((?:            .*\n)+)/m', $compose, $block);
        } else {
            preg_match('/^        environment:(?: !override| &\w+)?\n((?:            .*\n)+)/m', $service, $block);
        }
        $lines = $block[1] ?? '';
        preg_match_all('/^            ([A-Z][A-Z0-9_]*):$/m', $lines, $named);
        preg_match_all('/\$\{([A-Z][A-Z0-9_]*)/', $lines, $filled);

        return self::sorted(array_values(array_unique([...$named[1], ...$filled[1]])));
    }

    /**
     * Each `NAME=value` line of an environment file, comments left out.
     *
     * @param  string  $text  The file.
     * @return array<string, string>
     */
    private static function assignments(string $text): array
    {
        preg_match_all('/^([A-Z][A-Z0-9_]*)=(.*)$/m', $text, $lines, PREG_SET_ORDER);
        $assigned = [];
        foreach ($lines as $line) {
            $assigned[$line[1]] = $line[2];
        }

        return $assigned;
    }

    /**
     * The settings a PHP settings file of the checkout makes, by name, its comments left out.
     *
     * @param  string  $file  The file's path from the repository's root.
     * @return array<string, string>
     */
    private static function iniSettings(string $file): array
    {
        preg_match_all('/^([a-z_.]+)\s*=\s*(\S+)\s*$/m', (string) file_get_contents(self::root().'/'.$file), $lines, PREG_SET_ORDER);
        $settings = [];
        foreach ($lines as $line) {
            $settings[$line[1]] = $line[2];
        }

        return $settings;
    }

    /**
     * The variables a block of the development file names, in order of name.
     *
     * @param  string  $block  The block's lines.
     * @return list<string>
     */
    private static function names(string $block): array
    {
        preg_match_all('/^\s+(MH_[A-Z0-9_]+):/m', $block, $found);

        return self::sorted($found[1]);
    }

    /**
     * A list of names in order.
     *
     * @param  list<string>  $names  The names.
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * Each service of a compose file, with its lines: from its name to the next service or the end of
     * the services.
     *
     * @param  string  $compose  The file.
     * @return array<string, string>
     */
    private static function services(string $compose): array
    {
        preg_match_all('/^    (mh-[a-z-]+):\n((?:(?:        .*)?\n)+)/m', $compose, $found, PREG_SET_ORDER);
        $services = [];
        foreach ($found as $service) {
            $services[$service[1]] = $service[2];
        }

        return $services;
    }
}
