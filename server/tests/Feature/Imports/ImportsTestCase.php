<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Authorizer;
use App\Contracts\CallerIdentifier;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Certifications\GrantMethod;
use App\Enums\CredentialType;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\Sessions\ProgramType;
use App\Http\Requests\Imports\ListImportRunsRequest;
use App\Http\Requests\Imports\StartImportRunRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Imports\ImportComparisonRow;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportRuns;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\SignInPages\Passwords;
use App\Support\Api\Caller;
use App\Support\Api\PageRequest;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ReadPause;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Imports\ImportsPermissions;
use Tests\Support\Imports\RecordingReadPause;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\StaticSettings;

/**
 * The base of the imports part's integration and operation tests, with an import source of each test's own, placed
 * as a plugin folder and reached through the registry, that reads what the test holds for it.
 *
 * The hook announcer is the real one, so a test sees what an import would announce. Sources and people are named
 * for each test, since the run's tables keep what every earlier test made.
 */
abstract class ImportsTestCase extends ApiTestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        $this->actors->forget();
        parent::tearDown();
    }

    protected ActorContext $actors;

    protected StaticSettings $settings;

    protected ScriptedCallerIdentifier $callers;

    protected ImportsPermissions $permissions;

    protected HeldRecords $held;

    protected RecordingReadPause $pause;

    protected TestPluginFolders $folders;

    protected PublicIdGenerator $ids;

    protected PersonFixture $people;

    protected MembershipFixture $memberships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->actors = $this->app->make(ActorContext::class);
        $this->actors->actAs(FakeActorContext::person());
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        // Every amount is in the organization's one currency, the run's, as the lines other tests leave are.
        $values[SystemSettings::ORGANIZATION_CURRENCY] = self::RUN_CURRENCY;
        $this->settings = new StaticSettings($values);
        $this->swap(SettingsReader::class, $this->settings);
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new ImportsPermissions;
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->swap(CallerIdentifier::class, $this->callers);
        $this->swap(Authorizer::class, $this->permissions);
        $this->swap(ReauthenticationVerifier::class, $reauthentications);
        $this->held = new HeldRecords;
        $this->swap(HeldRecords::class, $this->held);
        $this->pause = new RecordingReadPause;
        $this->swap(ReadPause::class, $this->pause);
        $this->folders = new TestPluginFolders;
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->people = $this->app->make(PersonFixture::class);
        $this->memberships = $this->app->make(MembershipFixture::class);
    }

    /**
     * Call an operation, as the base class does, then forget the form request the call bound and put
     * back the person acting.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([PagedListRequest::class, ListImportRunsRequest::class, StartImportRunRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * An import source of the test's own, in use, that reads people and memberships, and any more types
     * a test names.
     *
     * @param  list<string>  $moreAbilities  Further abilities it declares, by their values.
     */
    protected function source(array $moreAbilities = []): InstalledPlugin
    {
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '3',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', ...$moreAbilities],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $registry = $this->app->make(PluginRegistry::class);
        $installed = null;
        foreach ($registry->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $enabled = $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($installed, PluginState::InUse)));
        $this->assertInstanceOf(InstalledPlugin::class, $enabled);

        return $enabled;
    }

    /**
     * Place a payment plugin of the test's own, in use, declaring some abilities: by default, that it reports
     * the subscriptions its company runs itself.
     *
     * @param  list<PaymentAbility>  $abilities  What it declares.
     */
    protected function paymentPlugin(array $abilities = [PaymentAbility::ReportsSubscriptions]): InstalledPlugin
    {
        $name = $this->folders->place([
            'capability' => Capability::PaymentInterface->value,
            'contractVersion' => PaymentInterface::VERSION,
            'class' => FakePaymentPlugin::class,
            'abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities),
            'presents' => 'fields',
            'checkoutScript' => 'checkout.js',
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $administration = $this->app->make(PluginAdministration::class);
                $enabled = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static function () use ($administration, $plugin): mixed {
                    $set = $administration->changeSettings($plugin, [FakePaymentPlugin::SECRET_SETTING => 'a sample signing secret']);

                    return $set instanceof InstalledPlugin ? $administration->changeState($set, PluginState::InUse) : $set;
                }));
                $this->assertInstanceOf(InstalledPlugin::class, $enabled);

                return $enabled;
            }
        }
        $this->fail("No plugin {$name} is installed.");
    }

    /**
     * Map a source's plans to plans here.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  array<string, Plan>  $plans  The plans here, by the source's id for each.
     */
    protected function mapPlans(InstalledPlugin $source, array $plans): void
    {
        $map = $this->settings->structured(ImportSettings::PLAN_MAP);
        $map[$source->name()] = array_map(static fn (Plan $plan): string => $plan->public_id, $plans);
        $this->settings->set(ImportSettings::PLAN_MAP, $map);
    }

    /**
     * Set the tags that mark a source's events of type Event.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  list<string>  $tags  The tags.
     */
    protected function markEventTags(InstalledPlugin $source, array $tags): void
    {
        $listed = $this->settings->structured(ImportSettings::EVENT_TAGS);
        $listed[$source->name()] = $tags;
        $this->settings->set(ImportSettings::EVENT_TAGS, $listed);
    }

    /**
     * A person as a source holds them.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $name  The name.
     * @param  array<string, string|int|float|bool|null>  $more  Other fields, by the import's names.
     */
    protected static function personRecord(string $externalId, string $name, array $more = []): ImportedRecord
    {
        return new ImportedRecord(ImportType::People, $externalId, [ImportFields::NAME => $name, ...$more]);
    }

    /**
     * A membership as a source holds it.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for its person.
     * @param  string  $planRef  The source's id for its plan.
     * @param  ?string  $startsOn  The first day of its span.
     * @param  ?string  $paidThrough  Its last paid day.
     * @param  ?string  $standing  The standing the source gives it.
     */
    protected static function membershipRecord(string $externalId, string $personRef, string $planRef, ?string $startsOn, ?string $paidThrough, ?string $standing = null): ImportedRecord
    {
        return new ImportedRecord(ImportType::Memberships, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::PLAN_REFERENCE => $planRef,
            ImportFields::STARTS_ON => $startsOn,
            ImportFields::PAID_THROUGH => $paidThrough,
            ImportFields::STATUS => $standing,
        ]);
    }

    /**
     * Start a run for a person and work it at once, as the mirror does.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  bool  $dryRun  Whether it writes nothing.
     * @param  ?Person  $person  The one person it brings up to date.
     */
    protected function importFrom(InstalledPlugin $source, bool $dryRun = false, ?Person $person = null): ImportRunRecord
    {
        $ended = $this->app->make(ImportEngine::class)->runNow($source, $dryRun, $person, $this->ids->next());
        $this->assertInstanceOf(ImportRunRecord::class, $ended);

        return $ended;
    }

    /**
     * A run as it is stored now.
     *
     * @param  ImportRunRecord  $run  The run as it was read.
     */
    protected function reread(ImportRunRecord $run): ImportRunRecord
    {
        $now = $this->runs()->find($run->publicId->value);
        $this->assertNotNull($now);

        return $now;
    }

    /**
     * What a run could not place, in the order it met them.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<UnplacedEntry>
     */
    protected function unplacedOf(ImportRunRecord $run): array
    {
        return array_values(DB::table('import_unplaced_records')->where('import_run_id', $run->id)->orderBy('id')->get()
            ->map(static fn (object $row): UnplacedEntry => new UnplacedEntry((string) $row->type, (string) $row->source_reference, (string) $row->reason))->all());
    }

    /**
     * What a run could not place, without the differences it listed beside them.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<UnplacedEntry>
     */
    protected function notPlacedOf(ImportRunRecord $run): array
    {
        return array_values(DB::table('import_unplaced_records')->where('import_run_id', $run->id)->where('not_placed', true)->orderBy('id')->get()
            ->map(static fn (object $row): UnplacedEntry => new UnplacedEntry((string) $row->type, (string) $row->source_reference, (string) $row->reason))->all());
    }

    /**
     * The differences a run listed beside what it placed, each with the row key of the person it names.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<array{0: string, 1: string, 2: string, 3: ?int}> Type, reference, reason and person.
     */
    protected function differencesOf(ImportRunRecord $run): array
    {
        return array_values(DB::table('import_unplaced_records')->where('import_run_id', $run->id)->where('not_placed', false)->orderBy('id')->get()
            ->map(static fn (object $row): array => [(string) $row->type, (string) $row->source_reference, (string) $row->reason, $row->person_id === null ? null : (int) $row->person_id])->all());
    }

    /**
     * The first line a run listed of a record, as the run's list reads it.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  string  $type  The line's type.
     * @param  string  $reference  The source's id for the record.
     * @param  ?string  $reason  The line's reason, where the run lists the record more than once; null for its first line.
     */
    protected function entryOf(ImportRunRecord $run, string $type, string $reference, ?string $reason = null): UnplacedEntry
    {
        $page = $this->runs()->unplacedPage($run, new PageRequest(null, PageRequest::MAXIMUM_LIMIT));
        $this->assertNotInstanceOf(Refusal::class, $page);
        foreach ($page->items as $entry) {
            if ($entry->type === $type && $entry->sourceReference === $reference && ($reason === null || $entry->reason === $reason)) {
                return $entry;
            }
        }
        $this->fail("The run lists no {$type} {$reference}.");
    }

    /**
     * The step of the first line a run listed of a record, and where it is done.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  string  $type  The line's type.
     * @param  string  $reference  The source's id for the record.
     * @return array{0: ?string, 1: ?string} The step and where it is done.
     */
    protected function stepOf(ImportRunRecord $run, string $type, string $reference): array
    {
        $line = DB::table('import_unplaced_records')->where('import_run_id', $run->id)->where('type', $type)->where('source_reference', $reference)->orderBy('id')->first(['step', 'step_at']);
        $this->assertNotNull($line, "The run lists {$type} {$reference}.");
        /** @var object{step: ?string, step_at: ?string} $line */

        return [$line->step, $line->step_at];
    }

    /**
     * A run's differences of its sessions alone, as {@see differencesOf()} gives them, without the lines of the
     * programs it made.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<array{0: string, 1: string, 2: string, 3: ?int}>
     */
    protected function eventDifferencesOf(ImportRunRecord $run): array
    {
        return array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === 'events'));
    }

    /**
     * A run's comparison, as lines of measure, source and here.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<array{0: string, 1: int, 2: int}>
     */
    protected function comparison(ImportRunRecord $run): array
    {
        $page = $this->runs()->comparisonPage($run, new PageRequest(null, PageRequest::MAXIMUM_LIMIT));
        $this->assertNotInstanceOf(Refusal::class, $page);
        $this->assertNull($page->nextCursor, 'One page holds the comparison.');

        return array_map(static fn (ImportComparisonRow $line): array => [$line->measure, $line->source, $line->here], $page->items);
    }

    /**
     * The runs.
     */
    protected function runs(): ImportRuns
    {
        return $this->app->make(ImportRuns::class);
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days on; negative goes back.
     */
    protected function day(int $days): string
    {
        return $this->memberships->day($days);
    }

    /**
     * A person signed in with a token of the given scope, holding some permissions.
     *
     * @param  list<Permission>  $permissions  What they hold.
     * @param  TokenScope  $scope  The token's scope.
     * @return array{0: PublicId, 1: array<string, string>} The person, and the header that names them.
     */
    protected function signedIn(array $permissions = [], TokenScope $scope = TokenScope::Everything): array
    {
        $personId = $this->people->person()->publicId();
        $credential = CredentialType::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));
        $this->permissions->grant($personId, ...$permissions);

        return [$personId, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * How many rows a table holds.
     *
     * @param  string  $table  The table.
     */
    protected function rows(string $table): int
    {
        return DB::table($table)->count();
    }

    /**
     * Hold a session to be a session of a program of type event: one the import placed as no class.
     *
     * @param  Session  $session  The session.
     * @param  string  $message  What a failure says.
     */
    protected function assertEventProgram(Session $session, string $message = ''): void
    {
        $this->assertSame(ProgramType::EventProgram, $this->stored(Program::class)->whereKey($session->program_id)->sole()->type, $message);
    }

    /**
     * A query over one of the records, for reading back what a service stored.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model  The record's model.
     * @return Builder<TModel>
     */
    protected function stored(string $model): Builder
    {
        return (new $model)->newQuery();
    }

    /**
     * A second connection to the run's database, standing in for another worker or another request.
     */
    protected function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * How a person's one grant of a certification was made, and by whom.
     *
     * @param  int  $certificationKey  The certification's row key.
     * @param  Person  $person  The holder.
     * @return array{0: GrantMethod, 1: ?int} The method, and the row key of the person who granted it, null for nobody.
     */
    protected function grantOf(int $certificationKey, Person $person): array
    {
        $holding = $this->stored(CertificationHolding::class)->where('certification_id', $certificationKey)->where('person_id', $person->id)->sole();
        $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole();

        return [$grant->method, $grant->granted_by_person_id];
    }

    /**
     * A tail for names, so a test's people are its own.
     */
    protected function tail(): string
    {
        return bin2hex(random_bytes(5));
    }

    /**
     * A person who signs in here: a sign-in address and a password they set, so their details are theirs
     * and no import's (MIG-25).
     */
    protected function signsInHere(): Person
    {
        $person = $this->people->withSignIn();
        DB::transaction(fn (): mixed => $this->app->make(Passwords::class)->set($person, 'a sample password of the tests'));

        return $person;
    }
}
