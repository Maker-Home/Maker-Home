<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Test;

use App\Console\Commands\Test\FrontendCredentials;
use App\Console\Commands\Test\FrontendEnvironment;
use App\Console\Commands\Test\StageCommand;
use App\Console\Front\E2e\CheckoutStorage;
use App\Support\IntegrationKeys\KeyText;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;
use Tests\Support\E2e\ServedApp;

/**
 * The environment the stage serves the frontend under: its own storage, its own client and key, and no
 * database credential or master key.
 */
final class FrontendEnvironmentTest extends TestCase
{
    private ?ServedApp $served = null;

    public function test_the_frontend_served_as_the_stage_serves_it_keeps_its_sessions_and_views_in_the_storage_it_is_given(): void
    {
        $checkout = dirname(__DIR__, 6);
        $stage = sys_get_temp_dir().'/frontendStage'.bin2hex(random_bytes(4));
        $storage = $stage.'/frontendStorage';
        foreach (['framework/cache/data', 'framework/sessions', 'framework/views', 'logs', 'bootstrapCache'] as $inside) {
            mkdir($storage.'/'.$inside, 0700, true);
        }
        $before = CheckoutStorage::look($checkout);
        $variables = FrontendEnvironment::variables($stage, $storage, 'http://127.0.0.1:9', str_repeat('ab', 32), FrontendCredentials::fresh());
        $this->served = ServedApp::start(
            static fn (string $listenOn): array => FrontendEnvironment::command($variables, $listenOn, $checkout.'/referenceFrontend'),
            $checkout.'/referenceFrontend/public',
            $stage.'/frontend.out',
        );

        [$status, $body] = $this->served->get(StageCommand::FRONTEND_HOST, '/no-page-is-here');
        $this->served->stop();

        $this->assertSame(404, $status, $body);
        $this->assertCount(1, glob($storage.'/framework/sessions/*') ?: [], 'the session is kept in the stage\'s storage');
        $this->assertNotSame([], glob($storage.'/framework/views/*.php') ?: [], 'the page\'s views are compiled into the stage\'s storage');
        $this->assertSame([], CheckoutStorage::look($checkout)->changesSince($before));
    }

    public function test_the_frontend_gets_exactly_its_own_short_block(): void
    {
        $variables = $this->variables();

        $this->assertSame([
            'PATH', 'HOME', 'TMPDIR', 'MH_ENVIRONMENT', 'MH_API_URL', 'MH_FRONTEND_KEY', 'MH_CLIENT_ID',
            'MH_CLIENT_SECRET', 'MH_SESSION_STORE_KEY', 'MH_SOURCE_URL', 'MH_FRONT_ADDRESS_HEADER', 'MH_ASK_REAUTHENTICATION', 'MH_DEV_BAR', 'MH_FRONTEND_CONCURRENCY', 'MH_LOG_WRITE', 'MH_LOG_FILE',
            'MH_LOG_LEVEL', 'LARAVEL_STORAGE_PATH', 'APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE', 'APP_CONFIG_CACHE',
            'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE',
        ], array_keys($variables));
    }

    public function test_the_stage_asks_the_reauthentication_an_operation_declares_as_the_test_environments_do(): void
    {
        $this->assertSame(FrontendEnvironment::ASK_REAUTHENTICATION, 'MH_ASK_REAUTHENTICATION='.$this->variables()['MH_ASK_REAUTHENTICATION']);
        $this->assertSame('MH_ASK_REAUTHENTICATION=true', FrontendEnvironment::ASK_REAUTHENTICATION);
    }

    public function test_the_stage_draws_no_development_bar_until_a_person_turns_it_on(): void
    {
        $this->assertSame('off', $this->variables()['MH_DEV_BAR']);
    }

    public function test_the_frontend_gets_no_database_credential_and_no_master_key(): void
    {
        foreach (array_keys($this->variables()) as $variableName) {
            $this->assertStringStartsNotWith('MH_DB', $variableName);
            $this->assertStringStartsNotWith('MH_ENCRYPTION_KEY', $variableName);
        }
    }

    public function test_the_frontend_calls_the_server_on_the_loopback(): void
    {
        $variables = $this->variables();

        $this->assertSame('testing', $variables['MH_ENVIRONMENT']);
        $this->assertSame('http://127.0.0.1:41002', $variables['MH_API_URL']);
        $this->assertSame(str_repeat('ab', 32), $variables['MH_SESSION_STORE_KEY']);
        $this->assertSame('/stage/temp', $variables['TMPDIR']);
        $this->assertSame('/stage/temp/frontendLog', $variables['MH_LOG_FILE']);
        $this->assertSame('/stage/storage', $variables['LARAVEL_STORAGE_PATH']);
        $this->assertSame('/stage/storage/bootstrapCache/config.php', $variables['APP_CONFIG_CACHE']);
    }

    public function test_each_stage_gets_a_client_and_a_frontend_key_of_its_own_in_the_shapes_the_server_gives(): void
    {
        $first = $this->variables();
        $second = $this->variables();

        $this->assertInstanceOf(PublicId::class, PublicId::fromText($first['MH_CLIENT_ID']));
        $this->assertNotNull(KeyText::parse($first['MH_FRONTEND_KEY']));
        $this->assertNotSame($first['MH_CLIENT_ID'], $second['MH_CLIENT_ID']);
        $this->assertNotSame($first['MH_FRONTEND_KEY'], $second['MH_FRONTEND_KEY']);
        $this->assertNotSame($first['MH_CLIENT_SECRET'], $second['MH_CLIENT_SECRET']);
    }

    public function test_the_stage_registers_on_its_server_exactly_what_its_frontend_was_given(): void
    {
        $credentials = FrontendCredentials::fresh();
        $variables = [];
        foreach (FrontendEnvironment::variables('/stage/temp', '/stage/storage', 'http://127.0.0.1:41002', str_repeat('ab', 32), $credentials) as $variable) {
            [$variableName, $value] = explode('=', $variable, 2);
            $variables[$variableName] = $value;
        }

        $this->assertSame(['arguments' => [
            'clientId' => $variables['MH_CLIENT_ID'],
            'clientSecret' => $variables['MH_CLIENT_SECRET'],
            'frontendKey' => $variables['MH_FRONTEND_KEY'],
            'returnUrl' => 'http://frontend.localhost:41003/sign-in/return',
        ]], $credentials->fixtureBody('http://frontend.localhost:41003/sign-in/return'));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->served?->stop();
    }

    /**
     * The frontend's environment for a sample stage, by name.
     *
     * @return array<string, string>
     */
    private function variables(): array
    {
        $variables = [];
        foreach (FrontendEnvironment::variables('/stage/temp', '/stage/storage', 'http://127.0.0.1:41002', str_repeat('ab', 32), FrontendCredentials::fresh()) as $variable) {
            [$variableName, $value] = explode('=', $variable, 2);
            $variables[$variableName] = $value;
        }

        return $variables;
    }
}
