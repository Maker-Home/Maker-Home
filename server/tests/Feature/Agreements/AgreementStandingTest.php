<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Memberships\StatusCondition;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Documents\DocumentRepository;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipService;
use App\Services\Settings\SettingsStore;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Documents\DocumentChange;
use App\Support\Memberships\CoverStart;
use App\Support\Memberships\MembershipView;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\StatusConditions;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Agreements hold a membership at pending until they are signed (docs/design.md MEM-6, MIG-24, MIG-25,
 * AGR-8, the plan's decision 44): only for a cover that began on or after the day agreements took effect
 * here, a household's cover dated from the person's place in it, only until each agreement required on
 * the day it began is signed once, and as of the day asked. A hold switched on today holds from tomorrow,
 * the day agreements took effect is never moved to today or earlier, and a membership the import source
 * bills is never held. Only a document for everyone holds a cover (AGR-4): one for a set holds nobody, and made
 * for everyone again it holds from the next day, so nothing returns to pending. Nothing later returns a member to pending, and a membership's own standing, which
 * billing reads, is never held. The condition is asked once for a page.
 */
final class AgreementStandingTest extends AgreementsTestCase
{
    private MembershipStatuses $statuses;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->statuses = $this->app->make(MembershipStatuses::class);
    }

    public function test_a_person_held_to_an_agreement_is_pending_until_they_have_signed_and_nothing_later_returns_them_to_pending(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->onlyHolding($this->agreement());
        $this->travelTo(CarbonImmutable::now()->addDay());
        $person = $this->people->person();
        $membership = $this->paidFrom($person, 0, 30);

        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusNow($person)->status);
        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusesNow([$person])[$person->id]);
        $this->assertSame(MembershipStatus::Pending, $this->statuses->getMembershipStatusAt($membership, $this->now()));
        $this->assertSame(MembershipStatus::Good, $this->statuses->getOwnStatusesAt([$membership], $this->now())[$membership->id], 'A membership\'s own standing, which billing reads, is never held.');

        $this->sign($agreement, $person);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getMembershipStatusAt($membership, $this->now()));

        $this->travelTo(CarbonImmutable::now()->addDays(2));
        $this->repository->publish($agreement, 'The second text.');
        $this->agreement();
        $this->travelTo(CarbonImmutable::now()->addDays(2));
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status, 'A new version and a new agreement hold nobody whose cover began before them.');
    }

    public function test_a_member_who_signed_only_the_earlier_version_stays_in_good_standing_after_everyone_must_sign_again(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->onlyHolding($this->agreement());
        $this->travelTo(CarbonImmutable::now()->addDay());
        $person = $this->people->person();
        $this->paidFrom($person, 0, 30);
        $this->sign($agreement, $person);
        $this->repository->publish($agreement, 'The second text.', $this->fixture->day(2));

        $this->travelTo(CarbonImmutable::now()->addDays(3));

        $this->assertFalse($this->signatures->isCurrent($person, $agreement, $this->now()));
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status, 'Nobody returns to pending when a signature stops counting.');
    }

    public function test_a_hold_switched_on_today_holds_no_cover_that_began_today_and_holds_one_that_begins_tomorrow(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $joinedToday = $this->people->person();
        $this->paidFrom($joinedToday, 0, 30);
        $joinsTomorrow = $this->people->person();
        $this->paidFrom($joinsTomorrow, 1, 30);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($joinedToday)->status);

        $agreement = $this->onlyHolding($this->agreement());
        $switchedOn = $this->agreement([]);
        $this->repository->change($switchedOn, [AgreementRequiredFor::Membership], $switchedOn->signing_lifetime_days);
        $this->assertSame($this->fixture->day(1), $this->stored(Document::class)->whereKey($agreement->id)->value('signing_holds_memberships_from'));
        $this->assertSame($this->fixture->day(1), $this->stored(Document::class)->whereKey($switchedOn->id)->value('signing_holds_memberships_from'));

        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($joinedToday)->status, 'A member paid from earlier today does not turn pending when a hold is made the same day.');
        $this->travelTo(CarbonImmutable::now()->addDay());
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($joinedToday)->status);
        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusNow($joinsTomorrow)->status, 'A cover that begins the day after is held.');
    }

    public function test_a_document_for_a_set_holds_no_cover_and_made_for_everyone_again_holds_from_the_next_day(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->onlyHolding($this->agreement());
        $this->travelTo(CarbonImmutable::now()->addDay());
        $person = $this->people->person();
        $this->paidFrom($person, 0, 60);
        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusNow($person)->status, 'Held while the document is for everyone.');

        $this->travelTo(CarbonImmutable::now()->addDays(4));
        $this->audience($agreement, new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status, 'A document for a set holds nobody.');
        $joinedMeanwhile = $this->people->person();
        $this->paidFrom($joinedMeanwhile, 0, 60);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($joinedMeanwhile)->status);
        $this->assertSame([], $this->signatures->listUnsigned(null, $this->now()), 'Joining is asked nothing for it.');

        $this->travelTo(CarbonImmutable::now()->addDays(4));
        $this->audience($agreement, null);
        $this->assertSame($this->fixture->day(1), $this->stored(Document::class)->whereKey($agreement->id)->value('signing_holds_memberships_from'), 'Made for everyone again, it holds from the next day.');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status, 'A cover that began before is not returned to pending.');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($joinedMeanwhile)->status);
        $this->travelTo(CarbonImmutable::now()->addDay());
        $joinsAfter = $this->people->person();
        $this->paidFrom($joinsAfter, 0, 30);
        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusNow($joinsAfter)->status, 'A cover that begins on the hold\'s new day is held.');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status);
    }

    public function test_a_holds_day_switched_on_again_a_day_later_keeps_its_first_day(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->agreement([]);
        $path = "/api/v1/documents/{$agreement->public_id}/signing";
        $this->callOperation('PUT', $path, ['requiredFor' => ['membership'], 'signatureLifetimeDays' => null], $this->withTagOf("/api/v1/documents/{$agreement->public_id}", $as))->assertStatus(200)->assertJsonPath('signing.holdsMembershipsFrom', $this->fixture->day(1));
        $first = $this->fixture->day(1);

        $this->travelTo(CarbonImmutable::now()->addDay());
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $this->callOperation('PUT', $path, ['requiredFor' => ['membership'], 'signatureLifetimeDays' => null], $this->withTagOf("/api/v1/documents/{$agreement->public_id}", $as))->assertStatus(200)->assertJsonPath('signing.holdsMembershipsFrom', $first);

        $this->assertSame($first, $this->stored(Document::class)->whereKey($agreement->id)->value('signing_holds_memberships_from'));
    }

    public function test_the_day_agreements_took_effect_is_never_moved_to_today_or_earlier_and_may_be_written_again(): void
    {
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(AgreementsSettings::HOLD_MEMBERSHIPS_FROM);
        $this->assertNotNull($declaration);
        $set = fn (string $day): object => DB::transaction(static fn (): object => $store->set($declaration, $day));
        $ahead = $this->fixture->day(5);
        $this->assertNotInstanceOf(Refusal::class, $set($ahead));

        foreach ([$this->fixture->day(0), $this->fixture->day(-30)] as $earlier) {
            $refused = $set($earlier);
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame('invalidArgument', $refused->code->value);
        }
        $this->travelTo(CarbonImmutable::now()->addDays(10));
        $this->assertNotInstanceOf(Refusal::class, $set($ahead), 'The day stored, past now, is written again.');
        $this->assertInstanceOf(Refusal::class, $set($this->fixture->day(-1)), 'Moved back from the day stored, it is refused.');

        $this->assertSame($ahead, $store->view($declaration)->value);
        $this->assertNotInstanceOf(Refusal::class, $set(''));
    }

    public function test_in_a_family_plan_only_the_person_who_joined_after_the_hold_and_has_not_signed_is_pending(): void
    {
        $this->holdFrom($this->fixture->day(1));
        $agreement = $this->onlyHolding($this->agreement());
        ['membership' => $membership, 'household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->fixture->family();
        $this->travelTo(CarbonImmutable::now()->addDays(2));
        $joined = $this->people->person();
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $joined));

        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusNow($joined)->status, 'Their cover began with their place in the household, after the hold.');
        $statuses = $this->statuses->getStatusesNow([$payer, $adult, $joined]);
        $this->assertSame([MembershipStatus::Good, MembershipStatus::Good, MembershipStatus::Pending], [$statuses[$payer->id], $statuses[$adult->id], $statuses[$joined->id]]);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getOwnStatusesAt([$membership], $this->now())[$membership->id], 'The membership\'s own standing is good.');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getMembershipStatusAt($membership, $this->now()), 'The payer it is answered as is not held.');

        $this->sign($agreement, $joined);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($joined)->status);
    }

    public function test_a_membership_the_import_source_bills_is_never_held(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $this->onlyHolding($this->agreement());
        $this->travelTo(CarbonImmutable::now()->addDays(3));
        $person = $this->people->person();
        $membership = $this->actors->actingAs(self::importActor(), function () use ($person): Membership {
            $memberships = $this->app->make(MembershipRepository::class);
            $membership = $memberships->create(new NewMembership($person, $this->fixture->plan(), billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day(0), $this->fixture->day(30), MembershipWriter::Import));

            return $membership;
        });

        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status, 'A member who joined at the source after the day is not held here.');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getMembershipStatusAt($membership, $this->now()));
        $billedHere = $this->people->person();
        $this->paidFrom($billedHere, 0, 30);
        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusNow($billedHere)->status);
    }

    public function test_what_joining_asks_to_be_signed_is_what_the_condition_holds_a_cover_for(): void
    {
        $agreement = $this->onlyHolding($this->agreement());
        $this->travelTo(CarbonImmutable::now()->addDay());
        $person = $this->people->person();
        $this->paidFrom($person, 0, 30);

        $this->holdFrom('');
        $this->assertSame([], $this->signatures->listUnsigned($person, $this->now()), 'With the setting empty, joining asks for nothing.');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status);

        $this->holdFrom($this->fixture->day(0));
        $this->assertSame([$this->currentOf($agreement)->id], array_map(static fn (DocumentVersion $version): int => $version->id, $this->signatures->listUnsigned($person, $this->now())));
        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusNow($person)->status);

        $this->holdFrom($this->fixture->day(1));
        $this->assertSame([], $this->signatures->listUnsigned($person, $this->now()), 'A cover beginning before the setting is asked for nothing.');
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status);
    }

    public function test_one_whose_cover_began_before_the_setting_or_before_the_agreement_is_not_held(): void
    {
        $this->holdFrom($this->fixture->day(1));
        $this->onlyHolding($this->agreement());
        $beforeTheSetting = $this->people->person();
        $this->paidFrom($beforeTheSetting, 0, 30);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($beforeTheSetting)->status);

        $this->holdFrom($this->fixture->day(-30));
        $beforeTheAgreement = $this->people->person();
        $this->paidFrom($beforeTheAgreement, -10, 30);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($beforeTheAgreement)->status);

        $this->holdFrom('');
        $this->travelTo(CarbonImmutable::now()->addDay());
        $nobodyHeld = $this->people->person();
        $this->paidFrom($nobodyHeld, 0, 30);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($nobodyHeld)->status, 'With the setting empty, nobody is held.');
    }

    public function test_standing_for_a_day_before_a_signature_reads_pending(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->onlyHolding($this->agreement());
        $this->travelTo(CarbonImmutable::now()->addDay());
        $person = $this->people->person();
        $this->paidFrom($person, 0, 60);
        $dayOne = $this->fixture->day(1);

        $this->travelTo(CarbonImmutable::now()->addDays(3));
        $this->sign($agreement, $person);

        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusOnDate($person, $dayOne)->status);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($person)->status);
    }

    public function test_a_member_who_turns_18_is_not_current_from_the_birthdays_first_moment_and_still_in_good_standing(): void
    {
        $this->organizationBehindUtc();
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->onlyHolding($this->agreement());
        $this->travelTo(CarbonImmutable::now()->addDay());
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(17);
        $this->paidFrom($minor, 0, 400);
        $this->assertSame(MembershipStatus::Pending, $this->statuses->getStatusNow($minor)->status);
        $this->sign($agreement, $minor, $guardian);
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($minor)->status, 'One signature lifts the hold, as standing does not ask for currency.');
        $this->assertFalse($this->signatures->isCurrent($minor, $agreement, $this->now()), 'The child\'s own part is still to sign.');
        $this->sign($agreement, $minor);
        ['lastBefore' => $lastBefore, 'first' => $first] = $this->eighteenthBirthday($minor);

        $this->travelTo($lastBefore);
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()), 'Both signatures count to the last moment before the birthday.');
        $this->travelTo($first);

        $this->assertFalse($this->signatures->isCurrent($minor, $agreement, $this->now()));
        $this->assertSame(MembershipStatus::Good, $this->statuses->getStatusNow($minor)->status);
    }

    public function test_a_list_of_fifty_memberships_asks_the_condition_once(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $this->onlyHolding($this->agreement());
        $this->travelTo(CarbonImmutable::now()->addDay());
        $counting = new class implements StatusCondition
        {
            /** @var list<int> How many covers each call was asked about, in order. */
            public array $calls = [];

            /**
             * Count the call and hold nobody.
             *
             * @param  list<array{covers: list<CoverStart>, at: \DateTimeImmutable}>  $asked  The covers at each moment.
             * @return list<list<CoverStart>>
             */
            #[\Override]
            public function listPendingAt(array $asked): array
            {
                $this->calls[] = array_sum(array_map(static fn (array $one): int => count($one['covers']), $asked));

                return array_fill(0, count($asked), []);
            }
        };
        $this->app->make(StatusConditions::class)->add(static fn (): StatusCondition => $counting);
        $people = [];
        $memberships = [];
        for ($n = 0; $n < 50; $n++) {
            $people[] = $person = $this->people->person();
            $memberships[] = $this->paidFrom($person, 0, 30);
        }

        $views = $this->app->make(MembershipService::class)->views($memberships);
        $this->assertSame([50], $counting->calls);
        $this->assertSame(['pending'], array_values(array_unique(array_map(static fn (MembershipView $view): string => $view->status->value, $views))));

        $statuses = $this->statuses->getStatusesNow($people);
        $this->assertSame([50, 50], $counting->calls);
        $this->assertSame(['pending'], array_values(array_unique(array_map(static fn (?MembershipStatus $status): ?string => $status?->value, array_values($statuses)))));
    }

    /**
     * Make one agreement the only one that holds memberships, as other tests of the run leave theirs.
     *
     * @param  Document  $agreement  The agreement.
     */
    private function onlyHolding(Document $agreement): Document
    {
        foreach ($this->stored(Document::class)->whereNotNull('signing_holds_memberships_from')->whereNull('retired_at')->whereKeyNot($agreement->id)->get() as $other) {
            $this->repository->change($other, [], $other->signing_lifetime_days);
        }

        return $agreement;
    }

    /**
     * Set who a document is for, through the documents' own change.
     *
     * @param  Document  $agreement  The document.
     * @param  ?PeopleSetChoice  $audience  The set; null for everyone.
     */
    private function audience(Document $agreement, ?PeopleSetChoice $audience): void
    {
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($agreement, new DocumentChange(true, $audience), null));
    }

    /**
     * A membership of one person paid over days counted from today.
     *
     * @param  Person  $person  The holder.
     * @param  int  $from  The first day.
     * @param  int  $through  The last paid day.
     */
    private function paidFrom(Person $person, int $from, int $through): Membership
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $memberships->create(new NewMembership($person, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
