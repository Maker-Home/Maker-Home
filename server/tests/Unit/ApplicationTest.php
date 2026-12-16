<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Contracts\SettingsReader;
use App\Enums\LogContextKey;
use App\Services\Settings\StoredSettings;
use App\Support\PublicId;
use App\Support\Secrets\FrameworkKeys;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Psr\Clock\ClockInterface;
use Tests\Support\StaticSettings;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The server application boots from MH_* variables alone (docs/design.md SEC-4), started by the
 * keyring, logging where the environment says.
 */
final class ApplicationTest extends TestCase
{
    public function test_laravels_key_is_derived_from_the_master_key(): void
    {
        $this->assertSame(FrameworkKeys::current((string) getenv('MH_ENCRYPTION_KEY')), config('app.key'));
        $encrypter = $this->app->make(Encrypter::class);
        $this->assertSame('cookie value', $encrypter->decrypt($encrypter->encrypt('cookie value')));
    }

    public function test_the_keyring_is_the_processs_one(): void
    {
        $keyring = $this->app->make(Keyring::class);
        $purpose = new KeyPurpose('settings', 1);

        $this->assertSame($keyring, $this->app->make(Keyring::class));
        $this->assertSame('value', $keyring->decrypt($purpose, $keyring->encrypt($purpose, 'value')));
    }

    public function test_without_the_master_key_the_server_refuses_to_start_and_says_why(): void
    {
        $refused = Process::path(base_path())->env(['MH_ENCRYPTION_KEY' => ''])->run([PHP_BINARY, 'artisan', 'about']);

        $this->assertNotSame(0, $refused->exitCode());
        $this->assertStringContainsString('MH_ENCRYPTION_KEY is not set', $refused->output().$refused->errorOutput());
    }

    public function test_a_key_is_generated_on_a_machine_that_has_none(): void
    {
        $generated = Process::path(base_path())->env(['MH_ENCRYPTION_KEY' => ''])->run([PHP_BINARY, 'artisan', 'mh:config:generate-key']);

        $this->assertSame(0, $generated->exitCode(), $generated->errorOutput());
        $this->assertMatchesRegularExpression("/MH_ENCRYPTION_KEY='1:[0-9a-f]{64}'/", $generated->output());
    }

    public function test_the_server_boots_with_only_mh_variables(): void
    {
        $storage = TestRun::current()->temporaryDirectory.'/storage';
        $booted = Process::path(base_path())->run([
            'env', '-i',
            'MH_ENVIRONMENT=testing',
            'MH_LOG_WRITE=stdout',
            'MH_ENCRYPTION_KEY='.getenv('MH_ENCRYPTION_KEY'),
            'MH_DB_HOSTNAME='.getenv('MH_DB_HOSTNAME'),
            'MH_DB_PORT='.getenv('MH_DB_PORT'),
            'MH_DB='.getenv('MH_DB'),
            'MH_DB_USERNAME='.getenv('MH_DB_USERNAME'),
            'MH_DB_PASSWORD='.getenv('MH_DB_PASSWORD'),
            'LARAVEL_STORAGE_PATH='.$storage,
            'APP_SERVICES_CACHE='.$storage.'/bootstrapCache/services.php',
            'APP_PACKAGES_CACHE='.$storage.'/bootstrapCache/packages.php',
            PHP_BINARY, 'artisan', 'about', '--only=environment', '--json',
        ]);

        $this->assertSame(0, $booted->exitCode(), $booted->errorOutput());
        $this->assertStringContainsString('"environment":"testing"', $booted->output());
    }

    public function test_without_a_database_setting_the_server_refuses_to_start_and_names_the_variable(): void
    {
        foreach (['MH_DB_HOSTNAME', 'MH_DB', 'MH_DB_USERNAME', 'MH_DB_PASSWORD'] as $variableName) {
            $refused = Process::path(base_path())->env([$variableName => false])->run([PHP_BINARY, 'artisan', 'about']);

            $this->assertNotSame(0, $refused->exitCode(), $variableName);
            $this->assertStringContainsString("{$variableName} is not set", $refused->output().$refused->errorOutput());
        }
    }

    public function test_outside_development_the_committed_development_key_is_refused(): void
    {
        $developmentKey = '1:'.str_repeat('0123456789abcdef', 4);
        $refused = Process::path(base_path())->env(['MH_ENVIRONMENT' => 'production', 'MH_ENCRYPTION_KEY' => $developmentKey])->run([PHP_BINARY, 'artisan', 'about']);
        $local = Process::path(base_path())->env(['MH_ENVIRONMENT' => 'local', 'MH_ENCRYPTION_KEY' => $developmentKey])->run([PHP_BINARY, 'artisan', 'about', '--only=environment', '--json']);

        $this->assertNotSame(0, $refused->exitCode());
        $this->assertStringContainsString('MH_ENCRYPTION_KEY is the development key', $refused->output().$refused->errorOutput());
        $this->assertSame(0, $local->exitCode(), $local->errorOutput());
    }

    public function test_passwords_are_hashed_at_the_full_cost_everywhere_but_in_a_test_run(): void
    {
        $show = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; '
            .'$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); echo json_encode(config("hashing"));';

        $this->assertSame('argon2id', config('hashing.driver'));
        $this->assertSame(['memory' => 1024, 'threads' => 1, 'time' => 1, 'verify' => true], config('hashing.argon'));
        foreach (['production', 'local', 'somethingElse'] as $environment) {
            $shown = Process::path(base_path())->env(['MH_ENVIRONMENT' => $environment])->run([PHP_BINARY, '-r', $show]);

            $this->assertSame(0, $shown->exitCode(), $environment.': '.$shown->errorOutput());
            $this->assertSame(
                ['driver' => 'argon2id', 'argon' => ['memory' => 65536, 'threads' => 1, 'time' => 4, 'verify' => true], 'rehash_on_login' => true],
                json_decode($shown->output(), true),
                $environment,
            );
        }
    }

    public function test_an_empty_database_password_is_a_setting(): void
    {
        $booted = Process::path(base_path())->env(['MH_DB_PASSWORD' => ''])->run([PHP_BINARY, 'artisan', 'about', '--only=environment', '--json']);

        $this->assertSame(0, $booted->exitCode(), $booted->errorOutput());
    }

    public function test_a_log_destination_that_is_not_one_of_the_three_stops_the_process(): void
    {
        $refused = Process::path(base_path())->env(['MH_LOG_WRITE' => 'nowhere'])->run([PHP_BINARY, 'artisan', 'about']);

        $this->assertNotSame(0, $refused->exitCode());
        $this->assertStringContainsString('MH_LOG_WRITE is stdout, file or syslog', $refused->output().$refused->errorOutput());
    }

    public function test_the_runs_log_is_a_file_of_its_own_and_every_line_carries_the_context(): void
    {
        Context::add(LogContextKey::RequestId->value, 'requestForThisTest');
        Log::info('A line for the log test', ['probe' => 'logged']);

        $this->assertSame('file', config('logging.default'));
        $written = (string) file_get_contents(TestRun::current()->logFile());
        $this->assertStringContainsString('A line for the log test', $written);
        $this->assertMatchesRegularExpression('/A line for the log test .*"probe":"logged".*"requestId":"requestForThisTest"/', $written);
    }

    public function test_every_command_run_has_a_request_id(): void
    {
        $this->assertSame(0, $this->runCommand('mh:config:generate-key')[0]);

        $this->assertMatchesRegularExpression(PublicId::PATTERN, (string) Context::get(LogContextKey::RequestId->value));
    }

    public function test_the_clock_moves_with_travel_to(): void
    {
        $clock = $this->app->make(ClockInterface::class);
        $start = CarbonImmutable::instance($clock->now());

        $this->travelTo($start->addDays(3));
        $this->assertSame($start->addDays(3)->getTimestamp(), $clock->now()->getTimestamp());
        $this->travel(90)->seconds();
        $this->assertSame($start->addDays(3)->addSeconds(90)->getTimestamp(), $clock->now()->getTimestamp());
        $this->assertSame('UTC', $clock->now()->getTimezone()->getName());
    }

    public function test_settings_are_read_through_the_settings_part_s_stored_reader(): void
    {
        $this->assertInstanceOf(StoredSettings::class, $this->app->make(SettingsReader::class));
    }

    public function test_a_reader_bound_before_the_grounds_service_provider_is_kept(): void
    {
        $this->refreshApplicationWith(function (): void {
            $this->app->singleton(SettingsReader::class, static fn (): StaticSettings => new StaticSettings(['seats' => 3]));
        });

        $this->assertSame(3, $this->app->make(SettingsReader::class)->integer('seats'));
    }

    /**
     * Boot the application again with a binding made before the service providers register.
     *
     * @param  \Closure(): void  $beforeServiceProviders  Runs once the application exists, before it boots.
     */
    private function refreshApplicationWith(\Closure $beforeServiceProviders): void
    {
        /** @var Application $app */
        $app = require base_path('bootstrap/app.php');
        $this->app = $app;
        $beforeServiceProviders();
        $app->make(Kernel::class)->bootstrap();
    }
}
