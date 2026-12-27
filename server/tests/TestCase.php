<?php

declare(strict_types=1);

namespace Tests;

use App\Contracts\ActorContext;
use App\Contracts\Authorizer;
use App\Contracts\Notifications\NotificationSwitches;
use App\Contracts\People\GravatarLookup;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Areas\Area;
use App\Models\Sessions\Session;
use App\Services\Audit\MigrationWindow;
use App\Services\Contract\DeclaredTypes;
use App\Services\Sessions\SessionRepository;
use App\Services\Settings\SettingsStore;
use App\Support\Api\ApiControllerDispatcher;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PlainHttp;
use App\Support\Api\RecordTag;
use App\Support\Audit\Actor;
use App\Support\Contract\OutgoingWebhooks;
use App\Support\Imports\ReadPause;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Uri;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Database\SharedRows;
use Tests\Support\Database\TableCounts;
use Tests\Support\Imports\RecordingReadPause;
use Tests\Support\Ledger\LedgerLockOrderWatch;
use Tests\Support\Notifications\AllNotificationsEnabled;
use Tests\Support\People\FakeGravatarLookup;
use Tests\Support\Permissions\GrantsOneKey;

/**
 * The base of every test that boots the server application.
 *
 * Each test gets a freshly booted application. A test of the Feature suite also gets the run's own
 * database (Tests\TestRun): made the first time a Feature test starts, migrated once, dropped when the
 * run ends. There is no cleanup between tests: residue is by design, so a test makes what it needs under
 * names of its own and never depends on what another left. The rows no test can make under a name of its
 * own, the settings and the tax class of each type of line, are put back as each test ends
 * ({@see SharedRows}). With `MH_TEST_ROWS_LEFT=1` the run fails each
 * Feature test class that leaves the run's database holding more rows in a table than its first test
 * found, naming the tables, to find a class that leaves what it should not. Time comes from `ClockInterface`, bound to
 * Carbon, so `travelTo()` moves it, and `travelBack()` returns to the moment the test began, with the clock
 * stopped there, never to the machine's own time (a base case that stops the clock at a moment of its own
 * returns there instead). A Unit test that needs no application extends PHPUnit's own TestCase.
 *
 * Every application a test makes looks Gravatars up through the tests' fake ({@see FakeGravatarLookup}),
 * so no test reaches the service, the tests that run every built-in job and load the samples among them.
 * And it has every notification on ({@see AllNotificationsEnabled}), as a system the move has reached runs,
 * so a test of what a notice does needs no switch of its own.
 * A test that asks what the lookup was asked takes the fake from the application.
 *
 * A request a test sends meets the shared services it would meet in production, where each request
 * builds its own: the stateless services the container built since the application booted
 * ({@see forgetBuiltServices()}) are
 * forgotten as it starts, so a collaborator the test put in place between two requests is the one the
 * next request meets. A command a test runs starts the same way, as a process of its own would. A test
 * that puts a collaborator in place and then asks for services itself does so with {@see swap()}. A
 * service the test put in place itself is kept.
 */
abstract class TestCase extends LaravelTestCase
{
    /** The organization's currency in a run's database, the one the tests' own settings give. */
    public const string RUN_CURRENCY = 'USD';

    /**
     * Set the organization's currency on a database just migrated, before any test writes a line, as an
     * install sets it first: once money is on file it is fixed. It is a setting every test shares, put back
     * as each ends.
     *
     * @param  Application  $app  The application that migrated it.
     *
     * @throws \RuntimeException When the setting refuses it.
     */
    public static function setRunCurrency(Application $app): void
    {
        $store = $app->make(SettingsStore::class);
        $currency = $store->declared(SystemSettings::ORGANIZATION_CURRENCY);
        if ($currency === null) {
            return;
        }
        $set = $app->make(ActorContext::class)->actingAs(
            new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'testRun'),
            static fn (): mixed => $app->make('db')->connection()->transaction(static fn (): mixed => $store->set($currency, self::RUN_CURRENCY)),
        );
        if ($set instanceof Refusal) {
            throw new \RuntimeException('The run database did not take its currency: '.$set->devMessage);
        }
    }

    /**
     * Commands run for real: Laravel's console expectations need Mockery, which the server does not
     * carry. A test runs a command with {@see runCommand()} and asserts on what it printed.
     *
     * @var bool
     */
    #[\Override]
    public $mockConsoleOutput = false;

    /** @var array<class-string, array<string, int>> Each class's rows when its first test started, while MH_TEST_ROWS_LEFT is set. */
    private static array $rowsAtStart = [];

    /** The watch of the ledger's one order of locks over the test, for a test that uses the database. */
    protected ?LedgerLockOrderWatch $lockOrder = null;

    /** The moment the test began, which {@see travelBack()} returns to. */
    private CarbonImmutable $began;

    /** @var \WeakMap<object, true> Each stateless service the container built, as against one a test put in place. */
    private \WeakMap $builtServices;

    /**
     * Back to the moment the test began, the clock stopped there, and never to the machine's own time: a
     * test that went back to the real time would pass or fail by how long it had run and by the hour it is
     * run at. A base case that stops the clock at a moment of its own in its set-up overrides this to
     * return there.
     */
    #[\Override]
    public function travelBack(): \DateTimeInterface
    {
        $this->travelTo($this->began);

        return CarbonImmutable::now();
    }

    /**
     * Boot the application, after making the run's database when this test needs it, with the tests'
     * Gravatar lookup in place of the one that calls out.
     */
    #[\Override]
    public function createApplication(): Application
    {
        if ($this->usesDatabase()) {
            TestRun::current()->prepareDatabase();
        }
        /** @var Application $app */
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->singleton(GravatarLookup::class, static fn (): GravatarLookup => new FakeGravatarLookup);
        $app->singleton(NotificationSwitches::class, static fn (): NotificationSwitches => new AllNotificationsEnabled);
        // What the parts took while the application booted is held by what they registered, so it stays.
        $this->builtServices = new \WeakMap;
        $app->afterResolving(function (mixed $object): void {
            if (is_object($object) && preg_match('/^App\\\\(Services|Support)\\\\/', $object::class) === 1 && self::keepsNothing($object)) {
                $this->builtServices[$object] = true;
            }
        });

        return $app;
    }

    /**
     * Send a request as Laravel's test does, naming the listener `direct` where the test named none
     * (SEC-54, SEC-68): a test's request is plain HTTP, and the server holds a plain request
     * on any other listener, or on none, to the rule for legacy hardware. A test that names a listener of
     * its own, in the server variables it sends or set, is sent on it.
     *
     * @param  string  $method  The method.
     * @param  string|Uri  $uri  The address.
     * @param  array<array-key, mixed>  $parameters  The parameters.
     * @param  array<string, mixed>  $cookies  The cookies.
     * @param  array<string, mixed>  $files  The files.
     * @param  array<string, mixed>  $server  The server variables.
     * @param  ?string  $content  The body, or none.
     * @return TestResponse<Response>
     */
    #[\Override]
    public function call(mixed $method, mixed $uri, mixed $parameters = [], mixed $cookies = [], mixed $files = [], mixed $server = [], mixed $content = null): TestResponse
    {
        $server = (array) $server;
        if (! array_key_exists('MH_LISTENER', $server) && ! array_key_exists('MH_LISTENER', $this->serverVariables)) {
            $server['MH_LISTENER'] = PlainHttp::DIRECT_LISTENER;
        }
        $this->forgetBuiltServices();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    /**
     * Put a collaborator in place of the one the container gives, as Laravel's own swap does, and forget
     * the stateless services built so far, so that every service asked for after it takes this one. The
     * collaborator is the test's from then on, even where the container built it.
     *
     * @template TSwap of object
     *
     * @param  string  $abstract  The class or interface it stands for.
     * @param  TSwap  $instance  The collaborator.
     * @return TSwap
     */
    #[\Override]
    protected function swap(mixed $abstract, mixed $instance): mixed
    {
        $this->app->instance($abstract, $instance);
        unset($this->builtServices[$instance]);
        $this->forgetBuiltServices();

        return $instance;
    }

    /**
     * Whether a service is one a swap forgets: a read-only class, which keeps nothing between two uses but
     * a memo by the objects of one request, so it is made again from the collaborators now bound. A class
     * that is not read-only is a registry the parts filled as the application booted, and it stays.
     *
     * @param  object  $service  The service.
     */
    private static function keepsNothing(object $service): bool
    {
        return new \ReflectionClass($service::class)->isReadOnly();
    }

    /**
     * Forget each stateless service the container built and still shares, under every name it is shared
     * by, so the next one asked for is made anew with the collaborators in place now. One the test put in
     * place instead is kept. The container keeps what it shares out of sight, so it is read from inside it.
     * The controller dispatcher is forgotten with them: it extends Laravel's, which is not read-only, and
     * holds the answer writer, which would otherwise write every later answer with the services of the
     * first call, so a memo by the objects of one request, the subject of a link's token among them, would
     * be asked of one instance by the checks and of another by the answer. Each route forgets its controller
     * for the same reason: Laravel keeps the controller a route built, with the services of its first call,
     * where a server builds it anew for each request.
     */
    protected function forgetBuiltServices(): void
    {
        /** @var array<string, mixed> $shared */
        $shared = (fn (): array => $this->instances)->call($this->app);
        foreach ($shared as $name => $object) {
            if (is_object($object) && (isset($this->builtServices[$object]) || $object instanceof ApiControllerDispatcher)) {
                $this->app->forgetInstance($name);
            }
        }
        if ($this->app->resolved('router')) {
            foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
        }
    }

    /**
     * Times as a body sends them, given the session's own area, its calendar place's, for the whole session
     * where they name none (EVT-25).
     *
     * @param  Session  $session  The session, in an area.
     * @param  array<string, mixed>  $times  The times as sent: `startsAt`, `endsAt` and `areas`, each where sent.
     * @return array<string, mixed>
     */
    protected function inSessionArea(Session $session, array $times): array
    {
        return array_key_exists('areas', $times) ? $times : [...$times, 'areas' => [['areaId' => $this->firstAreaId($session)]]];
    }

    /**
     * The public id of the area a session's calendar place names, as stored: the first area it books (EVT-25).
     *
     * @param  Session  $session  The session, in an area.
     *
     * @throws \LogicException When it names none.
     */
    protected function firstAreaId(Session $session): string
    {
        $key = $this->firstAreaKey($session) ?? throw new \LogicException('The event names no area.');

        return (string) (new Area)->newQuery()->whereKey($key)->value('public_id');
    }

    /**
     * The row key of the area a session's calendar place names, as stored: the first area it books (EVT-25);
     * null for a session in no area, or none named yet.
     *
     * @param  Session  $session  The session.
     */
    protected function firstAreaKey(Session $session): ?int
    {
        $stored = (new Session)->newQuery()->whereKey($session->id)->firstOrFail();

        return $this->app->make(SessionRepository::class)->firstAreasOf([$stored])[$stored->id] ?? null;
    }

    /**
     * Ask the test's own permission function, which the test put in the permission function's place, what the real
     * one is asked of a record's reach and of every record too (SEC-10), so an id that names nothing is answered by
     * what the test's function holds for every record, as a running system answers it by its one function. A
     * test's own function answers both by {@see GrantsOneKey}.
     */
    protected function askTheDoubleForAuthorization(): void
    {
        $this->swap(RecordAuthorization::class, $this->app->make(Authorizer::class));
    }

    /**
     * Boot the application and, the first time in the run, migrate the run's database.
     *
     * @throws \RuntimeException When the migrations fail.
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->began = CarbonImmutable::now();
        parent::setUp();

        // Each test's application has its own connections; close them with it, or a long run holds one
        // for every test and the server runs out.
        $this->beforeApplicationDestroyed(function (): void {
            foreach ($this->app->make('db')->getConnections() as $connection) {
                $connection->disconnect();
            }
        });

        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        // As artisan itself does, before anything makes artisan: a command a test runs, or registers and
        // then runs, starts with the sessions a real run has.
        $console->rerouteSymfonyCommandEvents();

        if ($this->usesDatabase() && TestRun::current()->claimMigration()) {
            // As the mh db commands run it: Laravel's own record of migrations is made before the migrator
            // says it has started, so the write guard is told this is migration work from the first.
            if ($this->app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--force' => true])) !== 0) {
                throw new \RuntimeException('The run database did not migrate: '.$console->output());
            }
            self::setRunCurrency($this->app);
            // Migrating made services with the real collaborators, which a test then puts fakes in place
            // of; the test is given an application that has made none yet, as every later test is. What is
            // set on an application below is set on that one, and the one that migrated closes its
            // connections now, since nothing destroys it.
            foreach ($this->app->make('db')->getConnections() as $connection) {
                $connection->disconnect();
            }
            $this->refreshApplication();
            $this->app->make(Kernel::class)->rerouteSymfonyCommandEvents();
        }

        // No test reaches a network or waits on one: an outbound HTTP request that no test faked fails the
        // test that sent it, and the wait before an import asks a busy source again records how long it was
        // asked to wait and waits for nothing.
        Http::preventStrayRequests();
        $this->swap(ReadPause::class, new RecordingReadPause);

        // A test adds routes of its own, so its version tags read the routes the test has, where a request
        // reads the map generated from the application's ({@see RecordTag::fromMap()}); the committed map is
        // held to what the application's routes give.
        $this->app->singleton(RecordTag::class, static fn (Application $app): RecordTag => RecordTag::fromRoutes($app->make(Router::class), $app->make(OperationDeclarations::class), $app->make(DeclaredTypes::class), $app->make(OutgoingWebhooks::class)));

        if ($this->usesDatabase()) {
            // The settings and the tax class of each type of line are every test's: what this test changes
            // of them is put back as it ends, after its application has closed its connections, which the
            // callback above does first.
            $shared = SharedRows::read((string) getenv('MH_DB'));
            $this->beforeApplicationDestroyed(static function () use ($shared): void {
                $shared->putBack();
            });
        }

        if ($this->usesDatabase() && self::countsRowsLeft() && ! isset(self::$rowsAtStart[static::class])) {
            self::$rowsAtStart[static::class] = TableCounts::of(TestRun::current()->name);
        }

        if ($this->usesDatabase()) {
            // Every test that writes is held to the ledger's one order of locks, so a writer that takes them
            // out of order fails the first test that runs it ({@see LedgerLockOrderWatch}).
            $watch = new LedgerLockOrderWatch($this->app->make('events'));
            $watch->start();
            $this->lockOrder = $watch;
            $this->beforeApplicationDestroyed(function () use ($watch): void {
                $this->assertSame([], $watch->faults(), 'A transaction took the ledger\'s locks out of their one order.');
            });
        }
    }

    /**
     * While MH_TEST_ROWS_LEFT is set, fail the class when it left a table of the run's database holding
     * more rows than its first test found.
     *
     * @throws \RuntimeException Naming each table that rose, with its counts.
     */
    #[\Override]
    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        if (! isset(self::$rowsAtStart[static::class])) {
            return;
        }
        $risen = TableCounts::risen(self::$rowsAtStart[static::class], TableCounts::of(TestRun::current()->name));
        unset(self::$rowsAtStart[static::class]);
        if ($risen !== []) {
            $tables = array_map(static fn (string $table, array $counts): string => $table.' '.$counts[0].' to '.$counts[1], array_keys($risen), $risen);
            throw new \RuntimeException(static::class.' left rows in the run\'s database: '.implode(', ', $tables).'.');
        }
    }

    /**
     * Whether the run counts the rows each Feature test class leaves (MH_TEST_ROWS_LEFT).
     */
    private static function countsRowsLeft(): bool
    {
        $value = (string) getenv('MH_TEST_ROWS_LEFT');

        return $value !== '' && $value !== '0';
    }

    /**
     * Run an artisan command and keep what it printed.
     *
     * @param  string  $command  The command's name.
     * @param  array<string, mixed>  $parameters  Its arguments and options, as Artisan takes them.
     * @param  ?string  $typed  What a person at a terminal types, one answer a line; null runs it off a
     *                          terminal, with no questions asked.
     * @return array{0: int, 1: string} The exit code and the output.
     */
    protected function runCommand(string $command, array $parameters = [], ?string $typed = null): array
    {
        $this->forgetBuiltServices();
        $input = new ArrayInput(['command' => $command, ...$parameters]);
        $input->setInteractive($typed !== null);
        if ($typed !== null) {
            $stream = fopen('php://memory', 'w+');
            if ($stream === false) {
                throw new \RuntimeException('A memory stream could not be opened.');
            }
            fwrite($stream, $typed);
            rewind($stream);
            $input->setStream($stream);
        }
        $output = new BufferedOutput;
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        // As artisan itself does, so a command run here starts with the sessions a real run has.
        $exitCode = $console->rerouteSymfonyCommandEvents()->handle($input, $output);

        return [$exitCode, $output->fetch()];
    }

    /**
     * Whether this test needs the run's database: every test of the Feature suite does.
     */
    protected function usesDatabase(): bool
    {
        return str_starts_with(static::class, 'Tests\\Feature\\');
    }

    /**
     * A new idempotency key of a length the API takes: random, so each call is a call of its own.
     */
    protected static function idempotencyKey(): string
    {
        return bin2hex(random_bytes(11));
    }
}
