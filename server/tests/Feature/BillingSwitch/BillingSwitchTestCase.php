<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Memberships\Memberships;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Http\Requests\BillingSwitch\ListBillerSwitchesRequest;
use App\Http\Requests\BillingSwitch\SwitchMembershipBillerRequest;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\DueAccounts;
use App\Services\BillingSwitch\BillerSwitches;
use App\Services\BillingSwitch\BillerSwitchList;
use App\Services\BillingSwitch\BillerSwitchReadiness;
use App\Services\BillingSwitch\SourceStandings;
use App\Services\Imports\ImportedMembershipRecords;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Audit\Actor;
use App\Support\Imports\ImportedMembership;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportTally;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;

/**
 * The base of the billing switch's tests, on the billing schedule's base: real people, memberships,
 * ledger, schedule, charger and worker, a fake payment plugin, and an import source of each test's own,
 * placed as a plugin folder and reached through the registry. A membership the source bills is written as
 * an import run writes it: its span through the memberships part, its link and the source's own record
 * of it through the import part, and a refresh of its holder as a run of the source that finished. The
 * clock is stopped by every test.
 */
abstract class BillingSwitchTestCase extends BillingTestCase
{
    /** What an admin who reads the list and switches memberships is given. */
    protected const array SWITCHES = [Permission::MoneyBillerSwitchView, Permission::MoneyBillerSwitchRecordHandedOverMethods, Permission::MoneyBillerSwitchSwitchBiller, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView];

    /** The services of the part, made afresh after the plugins are read. */
    private const array PART = [SourceStandings::class, BillerSwitchReadiness::class, BillerSwitchList::class, BillerSwitches::class, ImportRuns::class];

    protected InstalledPlugin $source;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->instance(HeldRecords::class, new HeldRecords);
        $this->source = $this->enable($name, PluginState::InUse);
        $this->forgetPart();
    }

    /**
     * Call an operation, forgetting the part's form requests after it.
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
        foreach ([ListBillerSwitchesRequest::class, SwitchMembershipBillerRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Forget the part's services, so the next call makes them with what is bound now.
     */
    protected function forgetPart(): void
    {
        foreach (self::PART as $service) {
            $this->app->forgetInstance($service);
        }
    }

    /**
     * The source's plugin record.
     */
    protected function sourceKey(): int
    {
        $key = $this->source->recordId;
        $this->assertNotNull($key);

        return $key;
    }

    /**
     * A membership the source bills, as an import writes it: one span paid there, its record linked, the
     * source's own record of it saying how it renews, and, unless asked not to be, its payer refreshed
     * from the source just now.
     *
     * @param  Person  $payer  Who pays; who holds it too, unless it covers a household.
     * @param  string  $startsOn  The span's first day, `Y-m-d`.
     * @param  ?string  $paidThrough  Its last day, `Y-m-d`; null for a membership with no span.
     * @param  ?bool  $renews  Whether the source says it renews automatically; null where it says nothing.
     * @param  ?Plan  $plan  Its plan; a monthly one when null.
     * @param  ?Household  $household  The household it covers, whose payer is the payer; null for one person's.
     * @param  bool  $refreshed  Whether the source brought it just now.
     */
    protected function fromSource(Person $payer, string $startsOn, ?string $paidThrough, ?bool $renews = false, ?Plan $plan = null, ?Household $household = null, bool $refreshed = true): Membership
    {
        $plan ??= $this->planOf();
        $outsideId = 'member-'.$this->ids->next()->value;
        $personReference = 'contact-'.$payer->public_id;
        $membership = $this->asImport(function () use ($payer, $plan, $household, $startsOn, $paidThrough, $outsideId, $personReference, $renews): Membership {
            $memberships = $this->app->make(Memberships::class);
            $membership = $memberships->open(new NewMembership($payer, $plan, household: $household, billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            if ($paidThrough !== null) {
                $this->assertInstanceOf(MembershipPeriod::class, $memberships->recordPeriod($membership, $startsOn, $paidThrough, MembershipWriter::Import));
            }
            DB::transaction(function () use ($membership, $household, $payer, $outsideId, $personReference): void {
                $links = $this->app->make(ImportLinks::class);
                $links->linkMembership($this->sourceKey(), $outsideId, $membership->id, $personReference);
                if ($household !== null) {
                    $links->link($this->sourceKey(), ImportLinkType::Person, $personReference, $payer->id);
                }
            });
            $this->sourceSays($outsideId, $personReference, $startsOn, $paidThrough, $renews);

            return $membership;
        });
        if ($refreshed) {
            $this->refresh($payer);
        }

        return $this->reread($membership);
    }

    /**
     * What the source says of a membership's record now, kept as a run keeps it.
     *
     * @param  Membership  $membership  The membership, of one record of the source.
     * @param  ?string  $paidThrough  Its last paid day there, `Y-m-d`; null for none.
     * @param  ?bool  $renews  Whether it renews automatically there; null where it says nothing.
     */
    protected function sourceNowSays(Membership $membership, ?string $paidThrough, ?bool $renews): void
    {
        $link = $this->app->make(ImportLinks::class)->to($this->sourceKey(), ImportLinkType::Membership, $membership->id);
        $this->assertNotNull($link);
        $this->asImport(function () use ($link, $paidThrough, $renews): true {
            $this->sourceSays($link->source_reference, (string) $link->person_reference, $paidThrough ?? $this->today(), $paidThrough, $renews);

            return true;
        });
    }

    /**
     * A refresh of one person from the source, run and finished now.
     *
     * @param  Person  $person  Who it brings up to date.
     */
    protected function refresh(Person $person): ImportRunRecord
    {
        $runs = $this->app->make(ImportRuns::class);
        $run = $this->asImport(fn (): ImportRunRecord|Refusal => $runs->start($this->source, false, $person, null, false));
        $this->assertInstanceOf(ImportRunRecord::class, $run);

        return $this->asImport(fn (): ImportRunRecord => $runs->finish($run, new ImportTally, [], null));
    }

    /**
     * Switch a membership's biller through the API, under a fresh idempotency key unless the headers carry one.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipBiller  $to  Who bills it from today.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  ?string  $reason  Why; left out when null.
     * @return TestResponse<Response>
     */
    protected function switchTo(Membership $membership, MembershipBiller $to, array $headers, ?string $reason = null): TestResponse
    {
        $body = ['billedBy' => $to->value];
        if ($reason !== null) {
            $body['reason'] = $reason;
        }

        return $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/switchBiller', $body, ['Idempotency-Key' => 'switch-'.$this->ids->next()->value, ...$headers]);
    }

    /**
     * Switch a membership's biller as an admin who may, through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  MembershipBiller  $to  Who bills it from today.
     * @param  ?string  $reason  Why; left out when null.
     * @return TestResponse<Response>
     */
    protected function switchAsAdmin(Membership $membership, MembershipBiller $to, ?string $reason = null): TestResponse
    {
        [, $as] = $this->signedIn(self::SWITCHES);

        return $this->switchTo($membership, $to, $as, $reason);
    }

    /**
     * A membership as it is stored now.
     *
     * @param  Membership  $membership  The membership.
     */
    protected function reread(Membership $membership): Membership
    {
        return $this->stored(Membership::class)->whereKey($membership->id)->sole();
    }

    /**
     * Today, as the clock stands, in the organization's days.
     */
    protected function today(): string
    {
        return now()->format('Y-m-d');
    }

    /**
     * Run the schedule's hour for this test's payers as the scheduler and the worker would.
     */
    protected function runSchedule(): int
    {
        $this->app->forgetInstance(BillingSchedule::class);
        $this->app->forgetInstance(DueAccounts::class);

        return $this->runHour();
    }

    /**
     * Do some work as an import run does it.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    protected function asImport(\Closure $work): mixed
    {
        return $this->actors->actingAs(new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'import'), $work);
    }

    /**
     * Keep what the source says of a record.
     *
     * @param  string  $outsideId  The source's id for the record.
     * @param  string  $personReference  The source's id for its person's record.
     * @param  string  $startsOn  The first day of its span, `Y-m-d`.
     * @param  ?string  $paidThrough  Its last paid day, `Y-m-d`; null for none.
     * @param  ?bool  $renews  Whether it renews automatically; null where the source says nothing.
     */
    private function sourceSays(string $outsideId, string $personReference, string $startsOn, ?string $paidThrough, ?bool $renews): void
    {
        $this->app->make(ImportedMembershipRecords::class)->keep($this->sourceKey(), new ImportedMembership($outsideId, $personReference, 'level-1', $startsOn, $paidThrough, null, true, true, null, $renews));
    }
}
