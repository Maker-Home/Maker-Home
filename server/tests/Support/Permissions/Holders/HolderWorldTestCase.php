<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\Capabilities\PluginPage;
use App\Contracts\HookAnnouncer;
use App\Contracts\Hooks\HostResolver;
use App\Contracts\Permissions\GrantsCache;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Audit\MigrationWindow;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Support\Audit\Actor;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\Samples\SampleSetLoader;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\Samples\SampleSize;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\HardwareReleases\ReleaseFixture;
use Tests\Support\Hooks\FixedHostResolver;
use Tests\TestRun;

/**
 * The world the permission tests ask the API in: the sample set, loaded into a database of the test's own, the
 * records it lacks made as an admin makes them, the callers made for it, and every operation and every second
 * ask of the contract as an asker, asked on the records the world chooses for its path, so a test of a rule
 * reads the rule's operations from the contract and the routes' declarations and asks them here, with nothing
 * compared against answers recorded before.
 *
 * An answer is the status (`200`), the status and the refusal's code (`403:permissionMissing`), `shown` or
 * `absent` for a field or an include, or `-` where the world holds no record for the path.
 */
abstract class HolderWorldTestCase extends ApiTestCase
{
    /** The bodies of the askers that take one, beside this class. */
    private const string BODIES = __DIR__.'/bodies.json';

    /** The field of a body that holds the asker's query instead, with placeholders: `certificationId=@certificationId`. */
    private const string QUERY = '_query';

    /** The field of a body that sets some of the path's values instead of the world's choice, with placeholders. */
    private const string PATH = '_path';

    /** The field of a body that sends a file instead: `releaseProgram` or `picture`. */
    private const string BINARY = '_binary';

    /** A body's key that names the path whose record's tag a call made as All permissions sends as If-Match. */
    private const string TAG_OF = '_tagOf';

    private ScriptedCallerIdentifier $identifier;

    /** The database of the test's own, where its world is made; null outside a test. */
    private ?string $ownDatabase = null;

    private HolderWorld $world;

    private HolderCallers $callers;

    /** @var array<string, mixed> The contract of the code run against. */
    private array $contract = [];

    /** The askers that read the caller's own token row, called with a real token of each caller. */
    private const array REAL_TOKEN = ['readCurrentToken', 'revokeCurrentToken'];

    /** The path of the asker being asked, whose own lists are read first for a parameter that has no table. */
    private string $askerPath = '';

    /** @var list<string> What the world could not make, with the reason, for the run's report. */
    protected array $uncalled = [];

    /** @var array<string, mixed> The error of the refusal the last call was answered, decoded; empty after an answer of success. */
    private array $lastError = [];

    /** @var array<array-key, mixed> The whole answer the last call was given, decoded; empty for none. */
    private array $lastAnswer = [];

    /**
     * The world needs the run's database, wherever the test that extends it stands.
     */
    #[\Override]
    protected function usesDatabase(): bool
    {
        return true;
    }

    /**
     * Make the world in an empty database of the test's own. The world is the sample set alone, and the run's
     * database keeps what every earlier test of the run left (a plugin, a directory sync, a
     * legacy subscription), which the world would choose; so the test's application is made on a database
     * beside the run's, migrated here, and dropped when the test is done.
     */
    #[\Override]
    protected function setUp(): void
    {
        $run = TestRun::current();
        $run->prepareDatabase();
        if ($run->claimMigration()) {
            // The run's own database, which the first test to use it migrates: this test uses another.
            self::migrate($run->name);
        }
        $this->ownDatabase = $run->besideDatabase();
        self::migrate($this->ownDatabase);
        $run->useDatabase($this->ownDatabase);
        try {
            parent::setUp();
        } finally {
            // The application has read it; the next test's reads the run's own.
            $run->useDatabase($run->name);
        }
        $this->identifier = new ScriptedCallerIdentifier;
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->swap(CallerIdentifier::class, new HolderCallerIdentifier($this->identifier, $this->app->make(CallerIdentifier::class)));
        $this->swap(ReauthenticationVerifier::class, $reauthentications);
        $this->swap(HookAnnouncer::class, new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class)));
        $this->swap(HostResolver::class, new FixedHostResolver(HolderMakings::LISTENER));
    }

    /**
     * Drop the test's own database once its application is gone.
     */
    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->ownDatabase !== null) {
            TestRun::current()->dropBesideDatabase($this->ownDatabase);
            $this->ownDatabase = null;
        }
    }

    /**
     * Migrate a database of the run, on an application of its own that is gone when it is done.
     *
     * @param  string  $database  The run's database, or one made beside it.
     *
     * @throws \RuntimeException When the migrations fail.
     */
    private static function migrate(string $database): void
    {
        $run = TestRun::current();
        $run->useDatabase($database);
        try {
            /** @var Application $app */
            $app = require dirname(__DIR__, 4).'/bootstrap/app.php';
            /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
            $console = $app->make(Kernel::class);
            $console->bootstrap();
            $console->rerouteSymfonyCommandEvents();
            $migrated = $app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--force' => true]));
            $output = $console->output();
            // Its connections close now, as the run's first migration's do, since nothing destroys it.
            foreach ($app->make('db')->getConnections() as $connection) {
                $connection->disconnect();
            }
            if ($migrated !== 0) {
                throw new \RuntimeException('The database '.$database.' did not migrate: '.$output);
            }
        } finally {
            $run->useDatabase($run->name);
        }
    }

    /**
     * Load the world, make every caller, and give the askers of the code run against, those `MH_HOLDERS_ONLY`
     * names alone where it is set.
     *
     * @return list<HolderAsker>
     */
    protected function world(): array
    {
        // The development plugins are listed, as a developer's machine lists them, so the sample set makes
        // what a payment plugin reports (charges, disputes, a payment held, saved cards) and a plugin's path
        // names one.
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->swap(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        foreach ([PluginRegistry::class, PaymentMethods::class, Charger::class] as $part) {
            $this->app->forgetInstance($part);
        }
        // The world is loaded at the same place in the week on any day ({@see HolderClock}), and the clock runs on
        // from there while the test asks.
        HolderClock::stop(new \DateTimeZone(SampleSetWords::ORGANIZATION['timeZone']));
        $this->app->make(ActorContext::class)->actingAs(
            new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'),
            fn (): array => $this->app->make(SampleSetLoader::class)->load(SampleSize::whole()),
        );
        $this->useImportSource();
        HolderClock::runOn();
        $this->contract = (array) json_decode((string) file_get_contents(dirname(base_path()).'/api/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $bodies = $this->bodies();
        $db = $this->app->make(ConnectionInterface::class);
        [$subject, $goodStanding] = $this->members($db);
        $this->world = new HolderWorld($db, $subject);
        $this->callers = new HolderCallers($this->app, $this->identifier, $db);
        $this->callers->make($goodStanding, fn (string $operationId, array $params, ?array $body): array => $this->asAdmin($operationId, $params, $body), $this->contract, $this->world);
        $makings = new HolderMakings($this->app, $db, $this->world, $this->callers);
        $call = fn (string $operationId, array $params, ?array $body, ?string $token = null): array => $this->asAdmin($operationId, $params, $body, $token);
        $this->uncalled = [...$this->uncalled, ...$makings->make($call)];
        $askers = (new HolderAskers($this->contract, $bodies))->all();
        $only = (string) getenv('MH_HOLDERS_ONLY');
        if ($only !== '') {
            $askers = array_values(array_filter($askers, static fn (HolderAsker $asker): bool => preg_match('/'.$only.'/', $asker->name) === 1));
        }

        return $askers;
    }

    /**
     * Put the installed import source in use, found by its capability, with no settings, so it reads nothing
     * and a plugin of the world describes its page (INT-6). The world runs no scheduled run, so it starts none.
     *
     * @throws \LogicException When no import source is installed, or it cannot be put in use.
     */
    private function useImportSource(): void
    {
        $registry = $this->app->make(PluginRegistry::class);
        $source = array_values(array_filter($registry->installed(), static fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::ImportSourceInterface))[0]
            ?? throw new \LogicException('No import source is installed.');
        if ($source->state === PluginState::InUse) {
            return;
        }
        $inUse = $this->app->make(ActorContext::class)->actingAs(
            new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'),
            fn (): InstalledPlugin|Refusal => $this->app->make(ConnectionInterface::class)->transaction(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($source, PluginState::InUse)),
        );
        if ($inUse instanceof Refusal) {
            throw new \LogicException("The import source could not be put in use: {$inUse->devMessage}");
        }
    }

    /**
     * Ask one asker as the caller of a token, on the records the world chooses for everyone: its cell, and the
     * permission its refusal names where it names one. `-` where the world holds no record for its path, unless
     * values are given for its path where it holds none.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  string  $token  The caller's token.
     * @param  ?array<string, string>  $otherwise  The path's values where the world holds no record for it.
     * @return array{answer: string, permission: ?string}
     */
    protected function askAs(HolderAsker $asker, string $token, ?array $otherwise = null): array
    {
        $everyone = $this->chosen($asker) ?? $otherwise;
        if ($everyone === null) {
            return ['answer' => '-', 'permission' => null];
        }
        $answer = $this->answerAs($asker, $token, $everyone);

        return ['answer' => $answer['answer'], 'permission' => is_string($answer['error']['permission'] ?? null) ? $answer['error']['permission'] : null];
    }

    /**
     * The path's values the world chooses for everyone for an asker; null where it holds no record for the path.
     *
     * @param  HolderAsker  $asker  The asker.
     * @return ?array<string, string>
     */
    protected function chosen(HolderAsker $asker): ?array
    {
        $this->askerPath = $asker->path;

        return $this->world->choose($asker->parameters(), [], $this->listed(...));
    }

    /**
     * Ask one asker as the caller of a token, with the path's values given, as a client makes the call: with a body
     * where the asker has one in `bodies.json`, a fresh `Idempotency-Key` on every write and the record's current
     * tag in `If-Match` where the operation takes one, read as All permissions just before the call, inside a
     * transaction that is rolled back, with the rate limits' counts and the memo of what a caller holds cleared
     * before it. Its answer, and the error of its refusal, decoded, empty after an answer of success; with
     * `MH_HOLDERS_DEBUG` set, each refusal's message is printed as it is answered.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  string  $token  The caller's token.
     * @param  array<string, string>  $values  The path's values.
     * @param  ?\Closure(): string  $swap  Gives, inside the call's transaction, the token the call is made with instead, such as a link's.
     * @param  list<string>  $leaveOut  The headers the call is made without, though a client sends them: `Idempotency-Key`, `If-Match`, `Authorization`.
     * @return array{answer: string, error: array<string, mixed>}
     */
    protected function answerAs(HolderAsker $asker, string $token, array $values, ?\Closure $swap = null, array $leaveOut = []): array
    {
        $this->askerPath = $asker->path;
        $answer = $this->cell($asker, $values, $token, $swap, $leaveOut);

        return ['answer' => $answer, 'error' => $this->lastError];
    }

    /**
     * The whole answer the last call made by {@see self::answerAs()} was given, decoded; empty for none.
     *
     * @return array<array-key, mixed>
     */
    protected function lastAnswer(): array
    {
        return $this->lastAnswer;
    }

    /**
     * Whether a reauthentication counts for every call made after, as it does for the world's callers unless a test
     * says otherwise.
     *
     * @param  bool  $given  Whether it counts.
     */
    protected function reauthenticationsGranted(bool $given): void
    {
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = $given;
        $this->swap(ReauthenticationVerifier::class, $reauthentications);
    }

    /**
     * Ask one asker as the caller of a token with no body, no query and no tag: a call the steps before the path's
     * records judge as they judge any other (who calls, the rate limit, the scope and the permission), since none
     * of them reads what the call carries. Its answer, as {@see self::answerAs()} gives it.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  string  $token  The caller's token.
     * @param  array<string, string>  $values  The path's values.
     * @param  ?\Closure(): string  $swap  Gives, inside the call's transaction, the token the call is made with instead, such as a link's.
     * @return array{answer: string, error: array<string, mixed>}
     */
    protected function bareAs(HolderAsker $asker, string $token, array $values, ?\Closure $swap = null): array
    {
        $headers = ['Authorization' => 'Bearer '.$token];
        if ($asker->method !== 'GET') {
            $headers['Idempotency-Key'] = (string) Str::uuid();
        }
        $db = $this->app->make(ConnectionInterface::class);
        $own = $this->keepsOwnTransactions($asker);
        if (! $own) {
            $db->beginTransaction();
        }
        try {
            if ($swap !== null) {
                $headers['Authorization'] = 'Bearer '.$swap();
            }
            $this->forgetBetweenCalls();
            $response = $this->call($asker->method, $this->uri($asker->path, $values), [], [], [], $this->transformHeadersToServerVars($headers));
            $this->assertHeadersAsDeclared($response);
            $answer = json_decode((string) $response->getContent(), true);
            $error = is_array($answer) && is_array($answer['error'] ?? null) ? $answer['error'] : [];
            $code = $error['code'] ?? null;
            if (getenv('MH_HOLDERS_DEBUG') !== false && $response->getStatusCode() >= 400) {
                fwrite(STDERR, $asker->name.' '.$this->uri($asker->path, $values).' '.$response->getStatusCode().' '.json_encode([$error['devMessage'] ?? null, $error['permission'] ?? null])."\n");
            }

            return ['answer' => $response->getStatusCode().(is_string($code) ? ':'.$code : ''), 'error' => $error];
        } catch (\Throwable $thrown) {
            if (getenv('MH_HOLDERS_DEBUG') !== false) {
                fwrite(STDERR, $asker->name.' thrown '.$thrown->getMessage()."\n");
            }

            return ['answer' => 'thrown:'.class_basename($thrown), 'error' => ['message' => $thrown->getMessage()]];
        } finally {
            while (! $own && $db->transactionLevel() > 0) {
                $db->rollBack();
            }
        }
    }

    /**
     * The path's values for an asker, each parameter chosen under the filter given for it, as
     * {@see HolderWorld::choose()} chooses them; null where the world holds no record for the path under them.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  array<string, array<string, list<int>>>  $filters  The filter of each parameter; one not named takes everyone's.
     * @param  list<string>  $filtered  Set to the parameters whose record was found under their filter.
     * @return ?array<string, string>
     *
     * @param-out list<string> $filtered
     */
    protected function chosenUnder(HolderAsker $asker, array $filters, array &$filtered = []): ?array
    {
        $this->askerPath = $asker->path;

        return $this->world->choose($asker->parameters(), $filters, $this->listed(...), $filtered);
    }

    /**
     * A well-formed id of no record for a parameter, by what it names: a number, a version, a public id, or a key.
     *
     * @param  string  $parameter  The parameter.
     */
    protected static function noRecord(string $parameter): string
    {
        return match (true) {
            str_ends_with($parameter, 'Number') => '987654',
            str_ends_with($parameter, 'Version') => '98.76.54',
            str_ends_with($parameter, 'Id') => PublicId::fromBytes(str_repeat("\x5A", 16))->value,
            default => 'noSuchKey',
        };
    }

    /**
     * A refusal without its request's id, at any depth.
     *
     * @param  array<mixed>  $refusal  The refusal, decoded.
     * @return array<mixed>
     */
    protected static function withoutRequestId(array $refusal): array
    {
        unset($refusal['requestId']);
        foreach ($refusal as $field => $value) {
            if (is_array($value)) {
                $refusal[$field] = self::withoutRequestId($value);
            }
        }

        return $refusal;
    }

    /**
     * Each operation of the contract, by its id: its entry, with its method and its path under `_method` and `_path`.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function contractOperations(): array
    {
        $found = [];
        foreach ((array) $this->contract['paths'] as $path => $item) {
            foreach ((array) $item as $method => $operation) {
                if (is_array($operation) && is_string($operation['operationId'] ?? null)) {
                    $found[$operation['operationId']] = [...$operation, '_method' => strtoupper((string) $method), '_path' => (string) $path];
                }
            }
        }

        return $found;
    }

    /**
     * The world, made by {@see self::world()}: who stands in each relationship, and to which records.
     */
    protected function holderWorld(): HolderWorld
    {
        return $this->world;
    }

    /**
     * The callers of the run, made by {@see self::world()}.
     */
    protected function callers(): HolderCallers
    {
        return $this->callers;
    }

    /**
     * The contract of the code run against, read by {@see self::world()}.
     *
     * @return array<string, mixed>
     */
    protected function contract(): array
    {
        return $this->contract;
    }

    /**
     * The bodies of the askers that take one, by asker: `bodies.json`.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function bodies(): array
    {
        $bodies = (array) json_decode((string) file_get_contents(self::BODIES), true, flags: JSON_THROW_ON_ERROR);
        // A grant names a certification its person does not hold, so it is judged alike whichever
        // certifications the sample set gives that person.
        if (is_array($bodies['grantCertification'] ?? null)) {
            $bodies['grantCertification']['certificationId'] = '@certificationNotHeld';
        }

        return $bodies;
    }

    /**
     * Make one call and give its answer.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  array<string, string>  $values  The path's values.
     * @param  string  $token  The caller's token.
     * @param  ?\Closure(): string  $swap  Gives, inside the call's transaction, the token the call is made with instead.
     * @param  list<string>  $leaveOut  The headers the call is made without.
     */
    private function cell(HolderAsker $asker, array $values, string $token, ?\Closure $swap = null, array $leaveOut = []): string
    {
        $this->lastError = [];
        $this->lastAnswer = [];
        $body = $asker->body === null ? null : $this->filled($asker->body, $values);
        $query = (string) ($body[self::QUERY] ?? '');
        $values = [...$values, ...(array) ($body[self::PATH] ?? [])];
        $binary = isset($body[self::BINARY]) ? $this->binary((string) $body[self::BINARY]) : null;
        unset($body[self::QUERY], $body[self::PATH], $body[self::BINARY]);
        if ($body === [] && ($asker->method === 'GET' || $asker->method === 'DELETE' || $binary !== null)) {
            $body = null;
        }
        $query = $asker->type === HolderAsker::INCLUDE ? 'include='.$asker->what : $query;
        $uri = $this->uri($asker->path, $values).($query === '' ? '' : '?'.$query);
        $headers = ['Authorization' => 'Bearer '.$token];
        if ($asker->method !== 'GET') {
            $headers['Idempotency-Key'] = (string) Str::uuid();
        }
        $db = $this->app->make(ConnectionInterface::class);
        if (in_array($asker->name, self::REAL_TOKEN, true)) {
            // A sign-in proves its second factor outside any transaction, so the real token is made first.
            $headers['Authorization'] = 'Bearer '.$this->callers->realToken($token);
        }
        $own = $this->keepsOwnTransactions($asker);
        if (! $own) {
            $db->beginTransaction();
        }
        try {
            if ($asker->ifMatch) {
                $tagged = $this->withTagOfWritten($asker->method, $uri, $body, ['Authorization' => 'Bearer '.$this->callers->tokenOf('systemAdmin')]);
                if (isset($tagged['If-Match'])) {
                    $headers['If-Match'] = $tagged['If-Match'];
                }
            }
            if ($swap !== null) {
                $headers['Authorization'] = 'Bearer '.$swap();
            }
            foreach ($leaveOut as $header) {
                unset($headers[$header]);
            }
            $this->forgetBetweenCalls();
            $type = $binary !== null ? 'application/octet-stream' : ($body === null ? null : 'application/json');
            $response = $this->call($asker->method, $uri, [], [], [], $this->transformHeadersToServerVars($type === null ? $headers : [...$headers, 'Content-Type' => $type]), $binary ?? ($body === null ? '' : json_encode((object) $body, JSON_THROW_ON_ERROR)));
            $this->assertHeadersAsDeclared($response);
            $status = $response->getStatusCode();
            $answer = json_decode((string) $response->getContent(), true);
            $this->lastAnswer = is_array($answer) ? $answer : [];
            if ($status >= 400) {
                $this->lastError = is_array($answer) && is_array($answer['error'] ?? null) ? $answer['error'] : [];
                $code = is_array($answer) ? ($answer['error']['code'] ?? null) : null;
                if (getenv('MH_HOLDERS_DEBUG') !== false) {
                    fwrite(STDERR, $asker->name.' '.$uri.' '.$status.' '.json_encode([$answer['error']['devMessage'] ?? $answer, $answer['error']['fields'] ?? null])."\n");
                }

                return $status.(is_string($code) ? ':'.$code : '');
            }
            if ($asker->type === HolderAsker::FIELD || $asker->type === HolderAsker::INCLUDE) {
                return self::holds($answer, $asker->what) ? 'shown' : 'absent';
            }

            return (string) $status;
        } catch (\Throwable $thrown) {
            if (getenv('MH_HOLDERS_DEBUG') !== false) {
                fwrite(STDERR, $asker->name.' '.$uri.' thrown '.$thrown->getMessage()."\n");
            }

            return 'thrown:'.class_basename($thrown);
        } finally {
            while (! $own && $db->transactionLevel() > 0) {
                $db->rollBack();
            }
        }
    }

    /**
     * Whether an answer holds a field of a name, at any depth.
     *
     * @param  array<mixed>|string|int|float|bool|null  $answer  The answer, decoded.
     * @param  string  $field  The field's name.
     */
    private static function holds(array|string|int|float|bool|null $answer, string $field): bool
    {
        if (! is_array($answer)) {
            return false;
        }
        if (array_key_exists($field, $answer)) {
            return true;
        }
        foreach ($answer as $child) {
            if (self::holds($child, $field)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Clear what one call leaves for the next: the rate limits' counts, the memo of what a caller holds and the
     * form requests the input step bound.
     */
    private function forgetBetweenCalls(): void
    {
        $this->app->make('cache')->store()->clear();
        // The input step binds the form request it made into the application, which a test keeps between
        // calls as no real request does, so each one bound is forgotten.
        $bound = (new \ReflectionProperty(Container::class, 'instances'))->getValue($this->app);
        foreach (array_keys(is_array($bound) ? $bound : []) as $abstract) {
            if (is_string($abstract) && is_subclass_of($abstract, FormRequest::class)) {
                $this->app->forgetInstance($abstract);
            }
        }
        if ($this->app->bound(GrantsCache::class)) {
            $this->app->make(GrantsCache::class)->forget();
        }
    }

    /**
     * A body with each placeholder given its value. A string that is a placeholder whole is replaced:
     * `@personId` by the path's record where the path names it and the world's choice for everyone
     * otherwise, `@personId.2` by the world's second record of the type, `@date+30` and `@date-30` by the
     * day so many days from now, `@time+30:2` by the moment so many days and hours from now, on the hour,
     * `@certificationNotHeld` by the first certification the path's person does not hold, and `@{}` by an
     * empty object.
     *
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $values  The path's values.
     * @return array<string, mixed>
     */
    private function filled(array $body, array $values): array
    {
        array_walk_recursive($body, function (mixed &$value) use ($values): void {
            if (is_string($value) && str_starts_with($value, '@')) {
                $value = $this->placeholder(substr($value, 1), $values) ?? $value;
            }
        });

        return $body;
    }

    /**
     * The value of one placeholder, without its `@`; null where the world has none.
     *
     * @param  string  $name  The placeholder.
     * @param  array<string, string>  $values  The path's values.
     */
    private function placeholder(string $name, array $values): string|\stdClass|null
    {
        $now = CarbonImmutable::now();
        if ($name === '{}') {
            return new \stdClass;
        }
        if (preg_match('/^date([+-]\d+)$/', $name, $match) === 1) {
            // A day is the organization's: today in its time zone, which is not the clock's day near midnight.
            return CarbonImmutable::parse($this->app->make(MembershipDays::class)->today())->addDays((int) $match[1])->toDateString();
        }
        if (preg_match('/^time([+-]\d+):(\d+)$/', $name, $match) === 1) {
            return $now->startOfDay()->addDays((int) $match[1])->addHours((int) $match[2])->utc()->toIso8601ZuluString();
        }
        if (preg_match('/^(\w+)\.(\d)$/', $name, $match) === 1) {
            return $this->world->nth($match[1], (int) $match[2] - 1, $this->listed(...));
        }
        if (preg_match('/^\w+$/', $name) !== 1) {
            return null;
        }
        if ($name === 'certificationNotHeld') {
            $held = isset($values['personId']) ? $this->world->certificationNotHeldBy($values['personId']) : null;

            return $held ?? ($this->world->choose(['certificationId'], [], $this->listed(...))['certificationId'] ?? null);
        }

        return $values[$name] ?? ($this->world->choose([$name], [], $this->listed(...))[$name] ?? null);
    }

    /**
     * The bytes of a body that is a file: the reader's stand-in release program, or a small picture.
     *
     * @param  string  $what  `releaseProgram` or `picture`.
     */
    private function binary(string $what): string
    {
        if ($what === 'releaseProgram') {
            return ReleaseFixture::program();
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 1200, 800, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", 1200), 800))).$chunk('IEND', '');
    }

    /**
     * A parameter's candidates from the list the API gives All permissions at the path before it: its first
     * rows' ids, or their keys for a parameter that names a key. A list whose path begins the asker's own
     * path is asked first, so a plugin of a payment path is a payment plugin. Where no list stands at the
     * path before it, the record before that path is read, and the field named by the parameter's plural
     * gives the keys, leaving out those of the core's own sections of a plugin's page, which no read of a
     * section reaches (INT-6).
     *
     * @param  string  $parameter  The parameter.
     * @param  array<string, string>  $before  The values of the parameters before it.
     * @return list<string>
     */
    private function listed(string $parameter, array $before): array
    {
        $lists = [];
        foreach ((array) $this->contract['paths'] as $path => $item) {
            $at = strpos((string) $path, '{'.$parameter.'}');
            if ($at === false || ! isset($item['get'])) {
                continue;
            }
            $list = rtrim(substr((string) $path, 0, $at), '/');
            if (! isset($this->contract['paths'][$list]['get']) || preg_match_all('/\{(\w+)\}/', $list, $names) !== count(array_intersect($names[1], array_keys($before)))) {
                continue;
            }
            $lists[$list] = str_starts_with($this->askerPath, $list.'/') ? 0 : 1;
        }
        asort($lists);
        $base = lcfirst((string) preg_replace('/(Id|Key)$/', '', $parameter));
        if ($lists === []) {
            return $this->listedInRecord($parameter, $base.'s', $before);
        }
        $fields = str_ends_with($parameter, 'Key') ? ['key', $base, 'id', 'name'] : ['id', 'key', $base, 'name', 'version'];
        foreach (array_keys($lists) as $list) {
            $answer = $this->callOperationAsAdmin((string) $this->contract['paths'][$list]['get']['operationId'], $before, null);
            $items = $answer['items'] ?? $answer;
            $found = [];
            foreach (is_array($items) && array_is_list($items) ? $items : [] as $row) {
                foreach ($fields as $field) {
                    if (is_array($row) && is_string($row[$field] ?? null)) {
                        $found[] = $row[$field];

                        break;
                    }
                }
            }
            if ($found !== []) {
                return $found;
            }
        }

        return [];
    }

    /**
     * A key parameter's candidates from the record before the list it stands under, which has no read: the
     * keys of the items of the record's field of that list's name, leaving out the core's own sections of a
     * plugin's page.
     *
     * @param  string  $parameter  The parameter.
     * @param  string  $field  The record's field that lists the items: the parameter's plural.
     * @param  array<string, string>  $before  The values of the parameters before it.
     * @return list<string>
     */
    private function listedInRecord(string $parameter, string $field, array $before): array
    {
        if (! str_ends_with($parameter, 'Key')) {
            return [];
        }
        foreach ((array) $this->contract['paths'] as $path => $item) {
            $at = strpos((string) $path, '/'.$field.'/{'.$parameter.'}');
            $record = $at === false ? null : substr((string) $path, 0, $at);
            if ($record === null || ! isset($item['get']) || ! isset($this->contract['paths'][$record]['get']) || preg_match_all('/\{(\w+)\}/', $record, $names) !== count(array_intersect($names[1], array_keys($before)))) {
                continue;
            }
            $answer = $this->callOperationAsAdmin((string) $this->contract['paths'][$record]['get']['operationId'], $before, null);
            $found = [];
            foreach (is_array($answer[$field] ?? null) && array_is_list($answer[$field]) ? $answer[$field] : [] as $row) {
                if (is_array($row) && is_string($row['key'] ?? null) && ! in_array($row['key'], PluginPage::CORE_KEYS, true)) {
                    $found[] = $row['key'];
                }
            }
            if (getenv('MH_HOLDERS_DEBUG') !== false) {
                fwrite(STDERR, $parameter.' under '.$this->uri($record, $before).': '.json_encode($found)."\n");
            }

            return $found;
        }

        return [];
    }

    /**
     * Call an operation by its id as All permissions, or as the caller of a token given, to make the world,
     * and give its answer.
     *
     * @param  string  $operationId  The operation, by its id.
     * @param  array<string, string>  $params  Its path's values.
     * @param  ?array<string, mixed>  $body  Its body, with the world's placeholders.
     * @param  ?string  $token  The caller's token; All permissions where null.
     * @return array<string, mixed>
     *
     * @throws \LogicException When it is refused.
     */
    protected function asAdmin(string $operationId, array $params, ?array $body, ?string $token = null): array
    {
        $answer = $this->callOperationAsAdmin($operationId, $params, $body, $token);
        if (isset($answer['error'])) {
            throw new \LogicException($operationId.' was refused: '.json_encode($answer['error']));
        }

        return $answer;
    }

    /**
     * Call an operation by its id as All permissions, or as the caller of a token given, and give its
     * answer, decoded.
     *
     * @param  string  $operationId  The operation, by its id.
     * @param  array<string, string>  $params  Its path's values.
     * @param  ?array<string, mixed>  $body  Its body, with the world's placeholders.
     * @param  ?string  $token  The caller's token; All permissions where null.
     * @return array<string, mixed>
     */
    private function callOperationAsAdmin(string $operationId, array $params, ?array $body, ?string $token = null): array
    {
        $operation = (new HolderAskers($this->contract, []))->operations()[$operationId] ?? throw new \LogicException('No operation '.$operationId.' in the contract.');
        $body = $body === null ? null : $this->filled($body, $params);
        $binary = isset($body[self::BINARY]) ? $this->binary((string) $body[self::BINARY]) : null;
        $query = (string) ($body[self::QUERY] ?? '');
        $tagOf = isset($body[self::TAG_OF]) ? (string) $body[self::TAG_OF] : null;
        unset($body[self::BINARY], $body[self::QUERY], $body[self::TAG_OF]);
        $uri = $this->uri($operation['path'], $params).($query === '' ? '' : '?'.$query);
        $headers = ['Authorization' => 'Bearer '.($token ?? $this->callers->tokenOf('systemAdmin')), 'Idempotency-Key' => (string) Str::uuid()];
        if ($tagOf !== null) {
            // A part made for the first time is guarded by its record's tag, read at the record's own path.
            $headers = $this->withTagOf($this->uri($tagOf, $params), [...$headers, 'Authorization' => 'Bearer '.$this->callers->tokenOf('systemAdmin')]);
            $headers['Authorization'] = 'Bearer '.($token ?? $this->callers->tokenOf('systemAdmin'));
        } elseif ($operation['ifMatch']) {
            $headers = $this->withTagOfWritten($operation['method'], $uri, $body, [...$headers, 'Authorization' => 'Bearer '.$this->callers->tokenOf('systemAdmin')]);
            $headers['Authorization'] = 'Bearer '.($token ?? $this->callers->tokenOf('systemAdmin'));
        }
        $this->forgetBetweenCalls();
        $type = $binary !== null ? 'application/octet-stream' : 'application/json';
        $response = $this->call($operation['method'], $uri, [], [], [], $this->transformHeadersToServerVars([...$headers, 'Content-Type' => $type]), $binary ?? ($body === null ? '' : json_encode((object) $body, JSON_THROW_ON_ERROR)));
        $this->assertHeadersAsDeclared($response);

        return (array) json_decode((string) $response->getContent(), true);
    }

    /**
     * A path with its values put in.
     *
     * @param  string  $path  The path, `/api/v1/...` with `{name}` for each value.
     * @param  array<string, string>  $values  The values.
     */
    private function uri(string $path, array $values): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $match): string => rawurlencode($values[$match[1]] ?? $match[0]), $path);
    }

    /**
     * Whether an asker's operation keeps its own transactions, by its route's middleware.
     *
     * @param  HolderAsker  $asker  The asker.
     */
    protected function keepsOwnTransactions(HolderAsker $asker): bool
    {
        try {
            $route = $this->app->make('router')->getRoutes()->match(Request::create(preg_replace('/\{\w+\}/', 'x', $asker->path) ?? $asker->path, $asker->method));
        } catch (\Throwable) {
            return false;
        }

        return in_array(KeepsOwnTransactions::class, $route->gatherMiddleware(), true);
    }

    /**
     * The subject everyone is asked about, and a member in good standing who stands in no relationship to
     * them: the first two adults by name with a membership not canceled who are on no household, are
     * nobody's guardian and hold no role.
     *
     * @param  ConnectionInterface  $db  The run's database.
     * @return array{0: int, 1: int}
     *
     * @throws \LogicException When the sample set holds fewer than two.
     */
    private function members(ConnectionInterface $db): array
    {
        $found = array_map(static fn (object $row): int => (int) ((array) $row)['id'], $db->select(
            'select p.id from people p where p.merged_into_person_id is null and p.date_of_birth < '.HolderWorld::now().' - interval \'18 years\''
            .' and exists (select 1 from memberships m where m.person_id = p.id and m.canceled_at is null and (m.ends_on is null or m.ends_on > '.HolderWorld::now().'))'
            .' and not exists (select 1 from household_members x where x.person_id = p.id) and not exists (select 1 from guardianships g where g.guardian_person_id = p.id or g.person_id = p.id)'
            .' and exists (select 1 from registrations r where r.person_id = p.id) and '.HolderWorld::noRole()
            // One with a saved payment method and a membership that renews is preferred, so a path of either names theirs.
            .' order by exists (select 1 from payment_methods s where s.person_id = p.id and s.ended_at is null) desc,'
            .' exists (select 1 from memberships r where r.person_id = p.id and r.canceled_at is null and r.assignment_reason is null) desc, p.display_name limit 2',
        ));
        if (count($found) < 2) {
            throw new \LogicException('The sample set holds fewer than two members to ask about.');
        }

        return [$found[0], $found[1]];
    }
}
