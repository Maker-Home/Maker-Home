<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\EnvironmentName;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginState;
use App\Enums\Memberships\MembershipBiller;
use App\Jobs\BillingSwitch\WriteSourceRoll;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\BillingSwitch\SourceRollWrites;
use App\Services\Imports\ImportedMembershipRecords;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\BillingSwitch\BillingSwitchSettings;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Imports\ImportedMembership;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Tasks\TaskFact;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Imports\HeldRecords;

/**
 * The base of the tests of the hourly write of the source's roll (docs/design.md MIG-42, OPS-6): the
 * billing switch's base, with the environment the process runs in chosen by each test, an import source
 * of the test's own that declares it writes its roll, and memberships billed here that its records show
 * otherwise. The clock is stopped by every test.
 */
abstract class SourceRollWritesTestCase extends BillingSwitchTestCase
{
    /** The source's level that the plan of a membership maps to. */
    protected const string LEVEL = 'level-1';

    /**
     * Run as a process in an environment does, by the one name that decides it, read as `MH_ENVIRONMENT`
     * would be: the registry and everything that holds it are made afresh, and the source as it is
     * installed there.
     *
     * @param  ?string  $variable  The value of `MH_ENVIRONMENT`; null for unset.
     */
    protected function inEnvironment(?string $variable): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::fromVariable($variable), $variable));
        foreach ([PluginRegistry::class, ImportRuns::class, ImportEngine::class, SourceRollWrites::class] as $service) {
            $this->app->forgetInstance($service);
        }
        $this->forgetPart();
        $this->source = $this->installed($this->source->name());
    }

    /**
     * Turn writing the source's roll on or off, as an admin does.
     *
     * @param  bool  $on  Whether it is on.
     */
    protected function writing(bool $on): void
    {
        $this->settings->set(BillingSwitchSettings::WRITES_ENABLED, $on);
    }

    /**
     * Use a source of the test's own in place of the base's, which is switched off.
     *
     * @param  array<string, mixed>  $manifest  What its manifest says beyond the base's own.
     */
    protected function useSource(array $manifest): void
    {
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
            ...$manifest,
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->enable($this->source->name(), PluginState::Off);
        $this->source = $this->enable($name, PluginState::InUse);
        $this->forgetPart();
    }

    /**
     * Map the plan of a membership to the source's level.
     *
     * @param  Membership  $membership  The membership.
     */
    protected function mapPlan(Membership $membership): void
    {
        $plan = $this->stored(Plan::class)->whereKey($membership->plan_id)->sole();
        $map = $this->settings->structured(ImportSettings::PLAN_MAP);
        $map[$this->source->name()] = [self::LEVEL => $plan->public_id];
        $this->settings->set(ImportSettings::PLAN_MAP, $map);
    }

    /**
     * A membership the source billed, its person linked there by a reference, switched here today
     * through the API.
     *
     * @param  string  $paidThrough  Its last day paid at the source, `Y-m-d`.
     * @param  ?string  $reference  The source's id for the person's record; its own when null.
     * @return array{0: Person, 1: Membership}
     */
    protected function switched(string $paidThrough, ?string $reference = null): array
    {
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($this->today()), $paidThrough);
        $this->linkPerson($payer, $reference ?? 'contact-'.$payer->public_id);
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->forgetPart();

        return [$payer, $this->reread($membership)];
    }

    /**
     * Link a person to a record of people at the source, as an import does.
     *
     * @param  Person  $person  The person.
     * @param  string  $reference  The source's id for the record.
     */
    protected function linkPerson(Person $person, string $reference): void
    {
        $this->asImport(fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(ImportLinks::class)->link($this->sourceKey(), ImportLinkType::Person, $reference, $person->id)));
    }

    /**
     * Keep what the source's record of a membership says now, as a run keeps it.
     *
     * @param  Membership  $membership  The membership, of one record of the source.
     * @param  ?string  $paidThrough  Its last paid day there, `Y-m-d`; null for none.
     * @param  bool  $inForce  Whether the source has it in force.
     */
    protected function sourceKeeps(Membership $membership, ?string $paidThrough, bool $inForce): void
    {
        $link = $this->membershipLink($membership);
        $this->asImport(fn (): bool => $this->app->make(ImportedMembershipRecords::class)->keep($this->sourceKey(), new ImportedMembership($link->source_reference, (string) $link->person_reference, self::LEVEL, null, $paidThrough, null, true, $inForce, null, false)));
    }

    /**
     * Have the test's fake source hold a person's record and their membership's, as its kept record says,
     * so a refresh of the person brings what the fake holds.
     *
     * @param  Person  $person  The person, linked to the source.
     * @param  Membership  $membership  Their membership, linked to the source.
     * @param  ?string  $paidThrough  The last paid day it holds, `Y-m-d`; null for none.
     * @param  bool  $inForce  Whether it holds it in force.
     */
    protected function holdAtSource(Person $person, Membership $membership, ?string $paidThrough, bool $inForce): void
    {
        $link = $this->membershipLink($membership);
        $reference = $this->app->make(ImportLinks::class)->personReferences($this->sourceKey(), [$person->id])[0] ?? null;
        $this->assertNotNull($reference);
        $this->app->make(HeldRecords::class)->hold(
            $this->source->name(),
            new ImportedRecord(ImportType::People, $reference, [ImportFields::NAME => $person->legal_name, ImportFields::EMAIL => $this->emailOf($person)]),
            new ImportedRecord(ImportType::Memberships, $link->source_reference, [ImportFields::PERSON_REFERENCE => $reference, ImportFields::PLAN_REFERENCE => self::LEVEL, ImportFields::PAID_THROUGH => $paidThrough, ImportFields::IN_FORCE => $inForce, ImportFields::RENEWS_AUTOMATICALLY => false, ImportFields::STANDING => $inForce ? 'good' : 'lapsed']),
        );
        $this->sourceKeeps($membership, $paidThrough, $inForce);
    }

    /**
     * A person's email address on record.
     *
     * @param  Person  $person  The person.
     */
    protected function emailOf(Person $person): string
    {
        $email = $this->app->make(PersonRecords::class)->email($person)?->value;
        $this->assertNotNull($email);

        return $email;
    }

    /**
     * Run the hourly job as the scheduler runs it, in the tick.
     */
    protected function runJob(): void
    {
        $this->app->forgetInstance(SourceRollWrites::class);
        $this->app->call([new WriteSourceRoll, 'handle']);
    }

    /**
     * The ids of the people in the task list Out of step with the source.
     *
     * @return list<string>
     */
    protected function itemIds(): array
    {
        $declared = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SourceOutOfStep);
        $this->assertNotNull($declared);

        return array_map(static fn (TaskFact $fact): string => $fact->recordId->value, $declared->reader()->items());
    }

    /**
     * The live link of a membership to the source.
     *
     * @param  Membership  $membership  The membership.
     */
    private function membershipLink(Membership $membership): ImportLink
    {
        $link = $this->app->make(ImportLinks::class)->to($this->sourceKey(), ImportLinkType::Membership, $membership->id);
        $this->assertNotNull($link);

        return $link;
    }
}
