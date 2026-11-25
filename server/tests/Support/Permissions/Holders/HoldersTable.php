<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\HookAnnouncer;
use App\Contracts\Hooks\HostResolver;
use App\Contracts\Permissions\HoldingsCache;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Audit\MigrationWindow;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Api\PathRecords;
use App\Support\Audit\Actor;
use App\Support\Refusal;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SignIn\ExchangedLink;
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
use Tests\Support\FakeActorContext;
use Tests\Support\HardwareReleases\ReleaseFixture;
use Tests\Support\Hooks\FixedHostResolver;
use Tests\TestRun;

/**
 * The table of holders (the permissions overhaul's check that no caller gains or loses): every asker of a
 * permission, asked by every type of caller, on the sample set, each answer written as its status and, for a
 * refusal, its code. A test that extends this either writes the table from the code it runs on, or asks the
 * code again and fails every cell that differs.
 *
 * The world is the sample set, loaded once into the run's database, and what the callers make for
 * themselves. Every call is made as a client makes it, with a body where the asker has one in `bodies.json`,
 * a fresh `Idempotency-Key` on every write and the record's current tag in `If-Match` where the operation
 * takes one, read as All permissions just before the call. Each call runs inside a transaction that is rolled
 * back, with the rate limits' counts and the memo of what a caller holds cleared before it; the operations
 * whose route keeps its own transactions are called last.
 *
 * A cell is the status (`200`), the status and the refusal's code (`403:permissionMissing`), `shown` or
 * `absent` for a field or an include, or `-` where the caller cannot be made for that asker: a relationship
 * that reaches no record of the path, or one nobody in the world stands in.
 *
 * Where an operation's path names two records reached by different relationships, it is called as a caller
 * who stands in both at once and in each alone; those rows are `holderPairs.tsv`.
 *
 * Two variables help whoever mends the table: `MH_HOLDERS_ONLY`, a pattern, asks only the askers whose name
 * matches it, and `MH_HOLDERS_DEBUG` prints each refusal's message as it is answered.
 */
abstract class HoldersTable extends ApiTestCase
{
    /** The table, beside this class. */
    protected const string TABLE = __DIR__.'/holders.tsv';

    /** The pairs' table, beside this class. */
    protected const string PAIRS = __DIR__.'/holderPairs.tsv';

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

    /** The table of the records each type of single-purpose link is issued for. */
    private const array LINK_TABLES = [
        'payOverdue' => 'recovery_cases',
        'confirmSubscription' => 'list_subscription_requests',
        'manageSubscriptions' => 'message_addresses',
        'stopDonation' => 'recurring_items',
        'manageRegistration' => 'event_registrations',
        'confirmRegistrationAddress' => 'event_registrations',
        'waitlistEntry' => 'event_waitlist_entries',
        'membershipInvitation' => 'membership_invitations',
        'signatureRequest' => 'signature_requests',
        'noShowAppeal' => 'event_registrations',
    ];

    /** The askers that read the caller's own token row, called with a real token of each caller. */
    private const array REAL_TOKEN = ['readCurrentToken', 'revokeCurrentToken'];

    /** @var array<string, list<array{0: string, 1: array<string, list<int>>}>> The records each type of link stands for, by type, read once. */
    private array $linkSubjects = [];

    /** The path of the asker being asked, whose own lists are read first for a parameter that has no table. */
    private string $askerPath = '';

    /** @var list<string> What could not be called, with the reason, for the run's report. */
    protected array $uncalled = [];

    /** @var array<string, mixed> The error of the refusal the last call was answered, decoded; empty after an answer of success. */
    private array $lastError = [];

    /** @var array<string, array<string, mixed>> The error each caller of the last row asked was answered, by column; empty after a success. */
    protected array $rowErrors = [];

    /**
     * The table needs the run's database, wherever the test that extends it stands.
     */
    #[\Override]
    protected function usesDatabase(): bool
    {
        return true;
    }

    /**
     * Make the world in an empty database of the test's own. The table was measured on the sample set alone,
     * and the run's database keeps what every earlier test of the run left (a plugin, a directory sync, a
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
        $this->app->instance(CallerIdentifier::class, new HolderCallerIdentifier($this->identifier, $this->app->make(CallerIdentifier::class)));
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
        $this->app->instance(HookAnnouncer::class, new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class)));
        $this->app->instance(HostResolver::class, new FixedHostResolver(HolderMakings::LISTENER));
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
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        foreach ([PluginRegistry::class, PaymentMethods::class, Charger::class] as $part) {
            $this->app->forgetInstance($part);
        }
        // The world is loaded at the same place in the week on any day ({@see HolderClock}), and the clock runs on
        // from there while the table asks.
        HolderClock::stop(new \DateTimeZone(SampleSetWords::ORGANIZATION['timeZone']));
        $this->app->make(ActorContext::class)->actingAs(
            new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'),
            fn (): array => $this->app->make(SampleSetLoader::class)->load(SampleSize::whole()),
        );
        HolderClock::runOn();
        $this->contract = (array) json_decode((string) file_get_contents(dirname(base_path()).'/api/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        $bodies = $this->bodies();
        $db = $this->app->make(ConnectionInterface::class);
        [$subject, $goodStanding] = $this->members($db);
        $this->world = new HolderWorld($db, $this->app->make(PathRecords::class), $subject);
        $this->callers = new HolderCallers($this->app, $this->identifier, $db);
        $this->callers->make($goodStanding, fn (string $operationId, array $params, ?array $body): array => $this->asAdmin($operationId, $params, $body), $this->contract, $this->world);
        $makings = new HolderMakings($this->app, $db, $this->world, $this->callers);
        $call = fn (string $operationId, array $params, ?array $body, ?string $token = null): array => $this->asAdmin($operationId, $params, $body, $token);
        $this->uncalled = [...$this->uncalled, ...$makings->make($call), ...$this->madeBeyond($makings, $call)];
        $askers = (new HolderAskers($this->contract, $bodies))->all();
        $only = (string) getenv('MH_HOLDERS_ONLY');
        if ($only !== '') {
            $askers = array_values(array_filter($askers, static fn (HolderAsker $asker): bool => preg_match('/'.$only.'/', $asker->name) === 1));
        }

        return $askers;
    }

    /**
     * Ask every asker of every caller.
     *
     * @return array{rows: array<string, array<string, string>>, pairs: list<array{0: string, 1: string, 2: string}>, operations: array<string, string>}
     */
    protected function measure(): array
    {
        $askers = $this->world();
        $last = array_values(array_filter($askers, fn (HolderAsker $asker): bool => $this->keepsOwnTransactions($asker)));
        $first = array_values(array_filter($askers, fn (HolderAsker $asker): bool => ! $this->keepsOwnTransactions($asker)));
        $rows = [];
        $pairs = [];
        $operations = [];
        foreach ([...$first, ...$last] as $asker) {
            $operations[$asker->name] = $asker->operationId;
            try {
                $rows[$asker->name] = $this->row($asker);
                if ($asker->type === HolderAsker::OPERATION) {
                    $pairs = [...$pairs, ...$this->pairs($asker)];
                }
            } catch (\Throwable $thrown) {
                $this->uncalled[] = $asker->name.': the world could not be made for it: '.$thrown->getMessage();
                $rows[$asker->name] = [];
            }
        }
        ksort($rows);

        return ['rows' => $rows, 'pairs' => $pairs, 'operations' => $operations];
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
        $this->askerPath = $asker->path;
        $everyone = $this->world->choose($asker->parameters(), [], $this->listed(...)) ?? $otherwise;
        if ($everyone === null) {
            return ['answer' => '-', 'permission' => null];
        }
        $answer = $this->cell($asker, $everyone, $token, null);

        return ['answer' => $answer, 'permission' => is_string($this->lastError['permission'] ?? null) ? $this->lastError['permission'] : null];
    }

    /**
     * The callers of the run, made by {@see self::world()}.
     */
    protected function callers(): HolderCallers
    {
        return $this->callers;
    }

    /**
     * What a table that extends this one makes beyond the world, once the world is made; nothing for the table of
     * holders, whose world stays the sample set's.
     *
     * @param  HolderMakings  $makings  Makes records as an admin would.
     * @param  \Closure(string, array<string, string>, ?array<string, mixed>, ?string=): array<string, mixed>  $call  Calls an operation as All permissions.
     * @return list<string> What could not be made, with the reason.
     */
    protected function madeBeyond(HolderMakings $makings, \Closure $call): array
    {
        return [];
    }

    /**
     * The world of the run, made by {@see self::world()}.
     */
    protected function holderWorld(): HolderWorld
    {
        return $this->world;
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
     * The bodies of the askers that take one, by asker: `bodies.json`. A test that runs on code whose bodies
     * differ from the code the table was written on gives the bodies of its own code here.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function bodies(): array
    {
        $bodies = (array) json_decode((string) file_get_contents(self::BODIES), true, flags: JSON_THROW_ON_ERROR);
        // A grant names a certification its person does not hold, so it is judged as the table measured it
        // whichever certifications the sample set gives that person.
        if (is_array($bodies['grantCertification'] ?? null)) {
            $bodies['grantCertification']['certificationId'] = '@certificationNotHeld';
        }

        return $bodies;
    }

    /**
     * The table as it was written: each asker's cell for every caller, by asker and caller, and each pair's.
     *
     * @return array{rows: array<string, array<string, string>>, pairs: array<string, string>}
     */
    protected function table(): array
    {
        $lines = file(self::TABLE, FILE_IGNORE_NEW_LINES) ?: [];
        $header = explode("\t", (string) array_shift($lines));
        array_shift($header);
        $rows = [];
        foreach ($lines as $line) {
            $cells = explode("\t", $line);
            $asker = (string) array_shift($cells);
            $rows[$asker] = array_combine($header, $cells);
        }
        $pairs = [];
        foreach (array_slice(file(self::PAIRS, FILE_IGNORE_NEW_LINES) ?: [], 1) as $line) {
            [$asker, $pair, $answer] = explode("\t", $line);
            $pairs[$asker.' '.$pair] = $answer;
        }

        return ['rows' => $rows, 'pairs' => $pairs];
    }

    /**
     * Ask the code again and give every cell that differs from the tables: the asker, the operation it calls,
     * the caller (or the pair), the table's answer and the answer now. An asker the table holds that was not
     * asked differs as a whole, with the caller `-`.
     *
     * @return list<array{asker: string, operation: string, caller: string, table: string, now: string}>
     */
    protected function differences(): array
    {
        $measured = $this->measure();
        $table = $this->table();
        $differ = [];
        foreach ($table['rows'] as $asker => $cells) {
            if (! isset($measured['rows'][$asker])) {
                if (getenv('MH_HOLDERS_ONLY') === false) {
                    $differ[] = ['asker' => $asker, 'operation' => explode('#', $asker, 2)[0], 'caller' => '-', 'table' => 'asked', 'now' => 'not asked'];
                }

                continue;
            }
            foreach ($cells as $column => $cell) {
                $now = $measured['rows'][$asker][$column] ?? '-';
                if ($now !== $cell) {
                    $differ[] = ['asker' => $asker, 'operation' => $measured['operations'][$asker] ?? $asker, 'caller' => $column, 'table' => $cell, 'now' => $now];
                }
            }
        }
        foreach ($measured['pairs'] as [$asker, $pair, $answer]) {
            if (($table['pairs'][$asker.' '.$pair] ?? '-') !== $answer) {
                $differ[] = ['asker' => $asker, 'operation' => $measured['operations'][$asker] ?? $asker, 'caller' => $pair, 'table' => $table['pairs'][$asker.' '.$pair] ?? '-', 'now' => $answer];
            }
        }

        return $differ;
    }

    /**
     * Write the two tables from what the code answers.
     */
    protected function writeTable(): void
    {
        $measured = $this->measure();
        $columns = HolderCallers::columns();
        $rows = [];
        $pairs = [];
        // Asked of some askers alone, the table keeps every other asker's row as it was.
        if (getenv('MH_HOLDERS_ONLY') !== false && is_file(self::TABLE)) {
            foreach (array_slice(file(self::TABLE, FILE_IGNORE_NEW_LINES) ?: [], 1) as $line) {
                $rows[explode("\t", $line, 2)[0]] = $line;
            }
            foreach (array_slice(file(self::PAIRS, FILE_IGNORE_NEW_LINES) ?: [], 1) as $line) {
                if (! isset($measured['rows'][explode("\t", $line, 2)[0]])) {
                    $pairs[] = $line;
                }
            }
        }
        foreach ($measured['rows'] as $asker => $cells) {
            $rows[$asker] = $asker."\t".implode("\t", array_map(static fn (string $column): string => $cells[$column] ?? '-', $columns));
        }
        ksort($rows);
        file_put_contents(self::TABLE, implode("\n", ['asker'."\t".implode("\t", $columns), ...array_values($rows)])."\n");
        $pairs = [...$pairs, ...array_map(static fn (array $pair): string => implode("\t", $pair), $measured['pairs'])];
        sort($pairs);
        file_put_contents(self::PAIRS, implode("\n", ["asker\tpair\tanswer", ...$pairs])."\n");
        $this->assertNotSame([], $measured['rows']);
        fwrite(STDERR, implode("\n", ['Askers: '.count($measured['rows']).', callers: '.count($columns).', pairs: '.count($measured['pairs']).'.', ...$this->uncalled])."\n");
    }

    /**
     * Ask the code again and fail every cell that differs from the tables, as `asker | caller | table | now`.
     *
     * @param  list<string>  $meantToDiffer  The askers whose rows are meant to differ.
     */
    protected function compareTable(array $meantToDiffer = []): void
    {
        $differ = [];
        foreach ($this->differences() as $cell) {
            if (! in_array($cell['asker'], $meantToDiffer, true)) {
                $differ[] = $cell['asker'].' | '.$cell['caller'].' | '.$cell['table'].' | '.$cell['now'];
            }
        }
        $this->assertSame([], $differ, 'Each cell that differs from the table of holders: asker | caller | table | now.');
    }

    /**
     * One asker's row: its cell for every caller.
     *
     * @param  HolderAsker  $asker  The asker.
     * @return array<string, string>
     */
    protected function row(HolderAsker $asker): array
    {
        $this->askerPath = $asker->path;
        $parameters = $asker->parameters();
        $everyone = $this->world->choose($parameters, [], $this->listed(...));
        if ($everyone === null) {
            $this->uncalled[] = $asker->name.': no record in the world for its path\'s '.$this->missing($parameters).'.';

            return [];
        }
        $reach = $this->reach($parameters, $everyone);
        if (getenv('MH_HOLDERS_DEBUG') !== false) {
            fwrite(STDERR, $asker->name.' '.json_encode($everyone).' reach '.json_encode($reach)."\n");
        }
        $cells = [];
        $this->rowErrors = [];
        foreach (HolderCallers::columns() as $column) {
            $this->lastError = [];
            $cells[$column] = $this->columnCell($asker, $column, $parameters, $everyone, $reach);
            $this->rowErrors[$column] = $this->lastError;
        }

        return $cells;
    }

    /**
     * One caller's cell of an asker's row.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  string  $column  The caller's column.
     * @param  list<string>  $parameters  The path's parameters.
     * @param  array<string, string>  $everyone  The path's values the world chose for everyone.
     * @param  array<string, list<string>>  $reach  The relationships that reach each parameter's record.
     */
    private function columnCell(HolderAsker $asker, string $column, array $parameters, array $everyone, array $reach): string
    {
        if (str_starts_with($column, 'rel:')) {
            return $this->relationshipCell($asker, substr($column, 4), $parameters, $reach);
        }
        $prepare = null;
        if (str_starts_with($column, 'limit:')) {
            [, $limit, $side] = explode(':', $column);
            $target = $this->limitTarget($limit, $everyone, $side === 'in');
            if ($target === null) {
                return '-';
            }
            $prepare = function () use ($limit, $target): ?string {
                $this->callers->limitTo($limit, $target);

                return null;
            };
        } elseif ($column === 'checkInTablet') {
            $prepare = function () use ($everyone): ?string {
                $this->pointTablet($everyone);

                return null;
            };
        }

        return $this->cell($asker, $everyone, $this->callers->tokenOf($column), $prepare);
    }

    /**
     * The path's values and the body a call is made with, from those the world chose: as chosen here. A test
     * that measures what an id of none is answered replaces one of them.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  array<string, string>  $values  The path's values.
     * @param  ?array<string, mixed>  $body  The body, its placeholders filled.
     * @return array{0: array<string, string>, 1: ?array<string, mixed>}
     */
    protected function varied(HolderAsker $asker, array $values, ?array $body): array
    {
        return [$values, $body];
    }

    /**
     * The first of a path's parameters that the world holds no record for, for the run's report.
     *
     * @param  list<string>  $parameters  The path's parameters.
     */
    private function missing(array $parameters): string
    {
        foreach (array_keys($parameters) as $count) {
            if ($this->world->choose(array_slice($parameters, 0, $count + 1), [], $this->listed(...)) === null) {
                return $parameters[$count];
            }
        }

        return 'parameters';
    }

    /**
     * The cell of a relationship's caller: one who stands in it to every record of the path it reaches.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  string  $relationship  The relationship.
     * @param  list<string>  $parameters  The path's parameters.
     * @param  array<string, list<string>>  $reach  The relationships that reach each parameter's record.
     */
    private function relationshipCell(HolderAsker $asker, string $relationship, array $parameters, array $reach): string
    {
        if ($relationship === 'scopeSubject') {
            return $this->scopeSubjectCell($asker, $parameters);
        }
        $reached = array_keys(array_filter($reach, static fn (array $relationships): bool => in_array($relationship, $relationships, true)));
        // A path that names no record is asked of every relationship's caller, since the operation's own code
        // then reads who the caller is; a path whose records the relationship does not reach is not.
        if ($reached === [] && array_filter($reach) !== []) {
            return '-';
        }
        foreach ($this->world->callersOf($relationship) as $caller) {
            // The subject is everyone's person: standing in another relationship too, they would be asked as both.
            if ($relationship !== 'own' && $caller === $this->world->subject) {
                continue;
            }
            $filter = $this->world->filterOf($relationship, $caller);
            $filtered = [];
            $values = $this->world->choose($parameters, array_fill_keys($reached, $filter), $this->listed(...), $filtered);
            if ($values === null || array_diff($reached, $filtered) !== []) {
                continue;
            }
            if (getenv('MH_HOLDERS_DEBUG') !== false) {
                fwrite(STDERR, $asker->name.' rel:'.$relationship.' caller '.$caller.' '.json_encode($values).' stands in '.json_encode($this->standsIn($caller, $values))."\n");
            }

            return $this->cell($asker, $values, $this->callers->personToken($caller), null);
        }

        return '-';
    }

    /**
     * For `MH_HOLDERS_DEBUG`: what the caller is to each of the path's records, by parameter, read from the
     * records: each relationship of a person they stand in to the record's person (the record where it is a
     * person, else the person its row names), as the world's filters reach people; `pays` where the record
     * names them as its payer (`payer_person_id`); and `teaches` where they teach the event the record is of.
     *
     * @param  int  $caller  The caller's person, by key.
     * @param  array<string, string>  $values  The path's values.
     * @return array<string, list<string>>
     */
    private function standsIn(int $caller, array $values): array
    {
        $db = $this->app->make(ConnectionInterface::class);
        $found = [];
        foreach ($values as $parameter => $value) {
            $table = $this->world->tableOf($parameter);
            $row = $table === null ? null : $db->table($table)->where('public_id', $value)->first();
            $row = $row === null ? [] : (array) $row;
            $person = $table === 'people' ? (int) $row['id'] : (isset($row['person_id']) ? (int) $row['person_id'] : null);
            foreach ($person === null ? [] : HolderWorld::OF_PERSON as $relationship) {
                if (in_array($person, $this->world->filterOf($relationship, $caller)['people.id'], true)) {
                    $found[$parameter][] = $relationship;
                }
            }
            $household = isset($row['household_id']) ? $db->table('households')->where('id', $row['household_id'])->value('payer_person_id') : null;
            if ((isset($row['payer_person_id']) && (int) $row['payer_person_id'] === $caller) || ($household !== null && (int) $household === $caller)) {
                $found[$parameter][] = 'pays';
            }
            $event = $table === 'events' ? ($row['id'] ?? null) : ($row['event_id'] ?? null);
            if ($event !== null && $db->table('event_instructors')->where('event_id', $event)->where('person_id', $caller)->exists()) {
                $found[$parameter][] = 'teaches';
            }
        }

        return $found;
    }

    /**
     * The cell of a single-purpose link's token: for each type of link, a token of a link issued for the
     * first record of its type that stands for one, with the path's records chosen among that record, what
     * is under it and its person's records. The answer is the first that lets the call through, else the
     * first given; `-` where no type's record is on the path.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  list<string>  $parameters  The path's parameters.
     */
    private function scopeSubjectCell(HolderAsker $asker, array $parameters): string
    {
        $answers = [];
        foreach (SinglePurposeLinkType::cases() as $type) {
            foreach ($this->linkSubjects($type) as [$publicId, $filter]) {
                $filtered = [];
                $values = $this->world->choose($parameters, array_fill_keys($parameters, $filter), $this->listed(...), $filtered);
                if ($values === null || ($parameters !== [] && $filtered === [])) {
                    continue;
                }
                $answers[] = $this->cell($asker, $values, $this->callers->tokenOf('nobody'), fn (): string => $this->linkToken($type, $publicId));

                break;
            }
        }
        // A type whose link is refused for its record is no caller of the asker.
        $answers = array_values(array_filter($answers, static fn (string $answer): bool => ! str_starts_with($answer, 'thrown:')));
        foreach ($answers as $answer) {
            if (str_starts_with($answer, '2') || $answer === 'shown') {
                return $answer;
            }
        }

        return $answers[0] ?? '-';
    }

    /**
     * The first records a type of link stands for, each with the filter of the records a path may name
     * under it: the record, its person's records, and a case's invoices; read once.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @return list<array{0: string, 1: array<string, list<int>>}>
     */
    private function linkSubjects(SinglePurposeLinkType $type): array
    {
        if (isset($this->linkSubjects[$type->value])) {
            return $this->linkSubjects[$type->value];
        }
        $db = $this->app->make(ConnectionInterface::class);
        $types = $this->app->make(SinglePurposeLinkTypes::class);
        $table = self::LINK_TABLES[$type->value];
        $columns = array_map(static fn (object $row): string => (string) ((array) $row)['column_name'], $db->select('select column_name from information_schema.columns where table_schema = current_schema() and table_name = ?', [$table]));
        $found = [];
        foreach ($db->table($table)->orderBy('created_at')->orderBy('id')->limit(60)->get(['id', 'public_id', ...array_intersect(['person_id'], $columns)])->all() as $row) {
            $row = (array) $row;
            if (count($found) === 3 || ! $types->stands($type, (string) $row['public_id'])) {
                continue;
            }
            $filter = [$table.'.id' => [(int) $row['id']]];
            if (isset($row['person_id'])) {
                $filter['people.id'] = [(int) $row['person_id']];
            }
            if ($type === SinglePurposeLinkType::PayOverdue) {
                $filter['invoices.id'] = array_values(array_map(static fn (object $line): int => (int) ((array) $line)['k'], $db->select('select distinct l.invoice_id as k from invoice_lines l join recovery_case_lines c on c.invoice_line_id = l.id where c.recovery_case_id = ?', [(int) $row['id']])));
            }
            $found[] = [(string) $row['public_id'], $filter];
        }

        return $this->linkSubjects[$type->value] = $found;
    }

    /**
     * A link of a type issued for a record and exchanged for its token, inside the call's transaction.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  string  $recordId  The record's public id.
     *
     * @throws \LogicException When the link is refused.
     */
    private function linkToken(SinglePurposeLinkType $type, string $recordId): string
    {
        $links = $this->app->make(SinglePurposeLinkService::class);
        $exchanged = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($links, $type, $recordId): ExchangedLink|Refusal {
            $secret = $links->issue($type, $recordId);

            return $secret instanceof Refusal ? $secret : $links->exchange($secret, '203.0.113.9');
        });
        if ($exchanged instanceof Refusal) {
            throw new \LogicException('A link was refused: '.$exchanged->devMessage);
        }

        return $exchanged->token;
    }

    /**
     * The rows of an operation called as a caller who stands in two relationships at once, each to one record
     * of its path, and as one who stands in each alone, where no one relationship its permission names reaches
     * every record of its path.
     *
     * @param  HolderAsker  $asker  The asker.
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function pairs(HolderAsker $asker): array
    {
        $named = $this->namedRelationships($asker);
        $this->askerPath = $asker->path;
        $parameters = $asker->parameters();
        $everyone = $this->world->choose($parameters, [], $this->listed(...));
        if ($named === [] || $everyone === null) {
            return [];
        }
        $reach = array_filter(array_map(static fn (array $relationships): array => array_values(array_intersect($relationships, $named)), $this->reach($parameters, $everyone)));
        if (count($reach) < 2 || array_intersect(...array_values($reach)) !== []) {
            return [];
        }
        $rows = [];
        [$first, $second] = array_slice(array_keys($reach), 0, 2);
        foreach ($reach[$first] as $one) {
            foreach ($reach[$second] as $other) {
                if ($one === $other) {
                    continue;
                }
                $pair = $one.'@'.$first.'+'.$other.'@'.$second;
                foreach ([[$one, $other], [$one, null], [null, $other]] as [$firstAs, $secondAs]) {
                    $name = $firstAs !== null && $secondAs !== null ? $pair : ($firstAs !== null ? $one.'@'.$first : $other.'@'.$second);
                    $rows[] = [$asker->name, $name, $this->pairCell($asker, $parameters, $first, $firstAs ?? $one, $firstAs !== null, $second, $secondAs ?? $other, $secondAs !== null)];
                }
            }
        }

        return $rows;
    }

    /**
     * One call of a pair: a caller of the first relationship, standing in each relationship given to its
     * record, and to the record chosen for everyone where not.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  list<string>  $parameters  The path's parameters.
     * @param  string  $first  The first record's parameter.
     * @param  string  $one  The relationship to the first record.
     * @param  bool  $standsInOne  Whether the caller stands in it.
     * @param  string  $second  The second record's parameter.
     * @param  string  $other  The relationship to the second record.
     * @param  bool  $standsInOther  Whether the caller stands in it.
     */
    private function pairCell(HolderAsker $asker, array $parameters, string $first, string $one, bool $standsInOne, string $second, string $other, bool $standsInOther): string
    {
        $candidates = array_values(array_unique([...$this->world->callersOf($standsInOne ? $one : $other), ...$this->world->callersOf($other)]));
        foreach ($candidates as $caller) {
            if ($caller === $this->world->subject) {
                continue;
            }
            $filters = [];
            $wanted = [];
            if ($standsInOne) {
                $filters[$first] = $this->world->filterOf($one, $caller);
                $wanted[] = $first;
            }
            if ($standsInOther) {
                $filters[$second] = $this->world->filterOf($other, $caller);
                $wanted[] = $second;
            }
            $filtered = [];
            $values = $this->world->choose($parameters, $filters, $this->listed(...), $filtered);
            if ($values === null || array_diff($wanted, $filtered) !== []) {
                continue;
            }

            return $this->cell($asker, $values, $this->callers->personToken($caller), null);
        }

        return '-';
    }

    /**
     * The relationships the permission an operation asks names in the contract's catalogue.
     *
     * @param  HolderAsker  $asker  The asker.
     * @return list<string>
     */
    private function namedRelationships(HolderAsker $asker): array
    {
        $operations = (new HolderAskers($this->contract, []))->operations();
        $permission = $operations[$asker->operationId]['permission'] ?? 'public';
        $row = $this->contract['x-catalogues']['permissions'][$permission] ?? [];
        $relationships = is_array($row) ? (array) ($row['relationships'] ?? $row['builtInFor'] ?? []) : [];

        return array_values(array_filter($relationships, 'is_string'));
    }

    /**
     * The relationships that reach each parameter's record.
     *
     * @param  list<string>  $parameters  The parameters.
     * @param  array<string, string>  $values  Their values.
     * @return array<string, list<string>>
     */
    private function reach(array $parameters, array $values): array
    {
        $before = [];
        $reach = [];
        foreach ($parameters as $parameter) {
            $reach[$parameter] = $this->world->reaching($parameter, $values[$parameter], $before, HolderCallers::RELATIONSHIPS);
        }

        return $reach;
    }

    /**
     * Make one call and give its cell.
     *
     * @param  HolderAsker  $asker  The asker.
     * @param  array<string, string>  $values  The path's values.
     * @param  string  $token  The caller's token.
     * @param  ?\Closure(): ?string  $prepare  What to set inside the call's transaction before it; a token it gives is called with instead.
     */
    private function cell(HolderAsker $asker, array $values, string $token, ?\Closure $prepare): string
    {
        $this->lastError = [];
        $body = $asker->body === null ? null : $this->filled($asker->body, $values);
        $query = (string) ($body[self::QUERY] ?? '');
        $values = [...$values, ...(array) ($body[self::PATH] ?? [])];
        [$values, $body] = $this->varied($asker, $values, $body);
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
            $swapped = $prepare === null ? null : $prepare();
            if ($swapped !== null) {
                $headers['Authorization'] = 'Bearer '.$swapped;
            }
            $this->forgetBetweenCalls();
            $type = $binary !== null ? 'application/octet-stream' : ($body === null ? null : 'application/json');
            $response = $this->call($asker->method, $uri, [], [], [], $this->transformHeadersToServerVars($type === null ? $headers : [...$headers, 'Content-Type' => $type]), $binary ?? ($body === null ? '' : json_encode((object) $body, JSON_THROW_ON_ERROR)));
            $status = $response->getStatusCode();
            $answer = json_decode((string) $response->getContent(), true);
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
        if ($this->app->bound(HoldingsCache::class)) {
            $this->app->make(HoldingsCache::class)->forget();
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
     * The record of a limited holding's type that a call is under, or another of that type for the call
     * outside the limit; null where the path and the body name none.
     *
     * @param  string  $limit  The type: `area`, `course` or `mailingList`.
     * @param  array<string, string>  $values  The path's values.
     * @param  bool  $within  Whether the record the call is under, or another.
     */
    private function limitTarget(string $limit, array $values, bool $within): ?string
    {
        $table = ['area' => 'areas', 'course' => 'courses', 'mailingList' => 'mailing_lists'][$limit];
        $db = $this->app->make(ConnectionInterface::class);
        $under = $values[$limit.'Id'] ?? null;
        if ($under === null) {
            foreach ($values as $parameter => $value) {
                $source = $this->world->tableOf($parameter);
                if ($source === null) {
                    continue;
                }
                $column = ['area' => 'area_id', 'course' => 'course_id', 'mailingList' => 'mailing_list_id'][$limit];
                $columns = array_map(static fn (object $row): string => (string) ((array) $row)['column_name'], $db->select('select column_name from information_schema.columns where table_schema = current_schema() and table_name = ?', [$source]));
                if (in_array($column, $columns, true)) {
                    $key = $db->table($source)->where('public_id', $value)->value($column);
                    $under = $key === null ? null : (string) $db->table($table)->where('id', $key)->value('public_id');

                    break;
                }
            }
        }
        $under ??= $this->world->choose([$limit.'Id'], [], $this->listed(...))[$limit.'Id'] ?? null;
        if ($under === null || $within) {
            return $under;
        }
        $other = $db->table($table)->where('public_id', '<>', $under)->orderBy('name')->value('public_id');

        return $other === null ? null : (string) $other;
    }

    /**
     * Point the check-in tablet at the class the path names, or at another where it names none.
     *
     * @param  array<string, string>  $values  The path's values.
     */
    private function pointTablet(array $values): void
    {
        $event = $values['eventId'] ?? null;
        if ($event === null && isset($values['meetingId'])) {
            $db = $this->app->make(ConnectionInterface::class);
            $event = (string) $db->table('events')->where('id', $db->table('event_meetings')->where('public_id', $values['meetingId'])->value('event_id'))->value('public_id');
        }
        $event ??= $this->world->choose(['eventId'], [], $this->listed(...))['eventId'] ?? null;
        if ($event !== null) {
            $this->callOperationAsAdmin('pointCheckInTablet', ['eventId' => $event, 'hardwareId' => $this->callers->tabletId()], null);
        }
    }

    /**
     * A parameter's candidates from the list the API gives All permissions at the path before it: its first
     * rows' ids, or their keys for a parameter that names a key. A list whose path begins the asker's own
     * path is asked first, so a plugin of a payment path is a payment plugin.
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
     * Call an operation by its id as All permissions, or as the caller of a token given, outside the table,
     * and give its answer.
     *
     * @param  string  $operationId  The operation, by its id after the overhaul.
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
     * @param  string  $operationId  The operation, by its id after the overhaul.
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
            .' and exists (select 1 from event_registrations r where r.person_id = p.id) and '.HolderWorld::noRole()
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
