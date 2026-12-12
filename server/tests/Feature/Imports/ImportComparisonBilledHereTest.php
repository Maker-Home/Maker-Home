<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A run's comparison for memberships this system bills (docs/design.md MIG-42, MIG-3, R493): the billing
 * switch's roll decides. A record the source keeps switched off is a difference only where the roll
 * wants it in force there, and a record in force only where the roll wants it not in force there.
 */
final class ImportComparisonBilledHereTest extends ImportsTestCase
{
    /** What a record in force here differs by, where the roll wants it not in force there. */
    private const string IN_FORCE_THERE = 'The source has it in force, and here its person does not stand good or in grace.';

    /** What a record switched off differs by, where the roll wants it in force there. */
    private const string SWITCHED_OFF_THERE = 'The source has disabled it, and its standing here does not say so.';

    public function test_a_record_switched_off_is_a_difference_only_where_the_roll_wants_it_in_force(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan(1, 30)]);
        $this->held->hold($source->name(), self::personRecord('g1', 'Gale Sample'), self::personRecord('g2', 'Glen Sample'), $this->record('g1:level', 'g1', true), $this->record('g2:level', 'g2', true));
        $this->importFrom($source);
        $this->billedHere($source, 'g1:level');
        $this->suspend($this->billedHere($source, 'g2:level'));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('g1', 'Gale Sample'), self::personRecord('g2', 'Glen Sample'), $this->record('g1:level', 'g1', false), $this->record('g2:level', 'g2', false));
        $run = $this->importFrom($source);

        $this->assertSame(['g1:level'], $this->listedFor($run, self::SWITCHED_OFF_THERE), 'Wanted in force there, a record switched off differs; wanted not in force, it agrees.');
        $this->assertContains(['memberships the source has disabled, against those of them good or in grace here', 2, 1], $this->comparison($run));
    }

    public function test_a_record_in_force_is_a_difference_only_where_the_roll_wants_it_not_in_force(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan(1, 30)]);
        $this->held->hold($source->name(), self::personRecord('h1', 'Hale Sample'), self::personRecord('h2', 'Holt Sample'), $this->record('h1:level', 'h1', true), $this->record('h2:level', 'h2', true));
        $this->importFrom($source);
        $this->billedHere($source, 'h1:level');
        $this->suspend($this->billedHere($source, 'h2:level'));

        $run = $this->importFrom($source);

        $this->assertSame(['h2:level'], $this->listedFor($run, self::IN_FORCE_THERE), 'Wanted not in force there, a record in force differs; wanted in force, it agrees.');
    }

    /**
     * A membership record as the source gives it, paid through a fortnight from today.
     *
     * @param  string  $externalId  The source's id for the record.
     * @param  string  $personRef  The source's id for its person.
     * @param  bool  $inForce  Whether the source has it switched on.
     */
    private function record(string $externalId, string $personRef, bool $inForce): ImportedRecord
    {
        return new ImportedRecord(ImportType::Memberships, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::PLAN_REFERENCE => 'level',
            ImportFields::PAID_THROUGH => $this->day(15),
            ImportFields::IN_FORCE => $inForce,
            ImportFields::MEMBER_SINCE => $this->day(-400),
            ImportFields::RENEWS_AUTOMATICALLY => false,
        ]);
    }

    /**
     * The membership a source's record is linked to, handed to this system to bill.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the record.
     */
    private function billedHere(InstalledPlugin $source, string $externalId): Membership
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Membership->value)->where('source_reference', $externalId)->sole();
        $membership = $this->stored(Membership::class)->whereKey($link->localId())->sole();
        $this->actors->actingAs(FakeActorContext::person(), fn (): true => DB::transaction(fn (): true => $this->app->make(MembershipRepository::class)->changeBiller($membership, MembershipBiller::Here)));

        return $this->stored(Membership::class)->whereKey($membership->id)->sole();
    }

    /**
     * Suspend the holder of a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function suspend(Membership $membership): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($this->stored(Person::class)->whereKey($membership->person_id)->sole(), 'A test of the roll.', ActedBy::person($this->people->person())));
    }

    /**
     * The source's ids of the records a run listed as a difference for one reason.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  string  $reason  The reason.
     * @return list<string>
     */
    private function listedFor(ImportRunRecord $run, string $reason): array
    {
        $listed = array_map(static fn (array $difference): string => $difference[1], array_values(array_filter($this->differencesOf($run), static fn (array $difference): bool => $difference[2] === $reason)));
        sort($listed);

        return $listed;
    }
}
