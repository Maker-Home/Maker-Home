<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Access\AccessPresence;
use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRecords;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\Requirements\RequirementType;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Services\Areas\AreaRequirements;
use App\Services\Areas\Areas;
use App\Services\Documents\DocumentBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessSettings;
use App\Support\Access\AccessWords;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Documents\DocumentChange;
use App\Support\People\NewPerson;
use App\Support\People\PeopleSettings;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use App\Support\Requirements\RequirementToSet;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCheckFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\SettingFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Certifications\CertificationsTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Badges\BadgeCodes;

/**
 * Steps 5 and 6 of the one decision, end to end (docs/design.md ACC-2, ACC-3, ACC-8, ACC-14, ACC-30, AGR-3,
 * AGR-4, AGR-8, AGE-1, AGE-2, AGE-4, AGE-5, AGE-10, HW-10): through the decider and through `POST
 * /access/check` with the lines a reader shows, the clock stopped and the organization in a zone far from the
 * server's. Every area at the top the test makes lists its own agreement. The agreements a place requires:
 * current, never signed, a person under 18 with one of their two parts, a signature run out, a sign-again day
 * passed, an agreement two levels up, a shop's own beside its building's, hardware placed nowhere and a tool
 * in no area, an area that lists nothing, and an ID check listed, which no reader asks; each not current in
 * named by the tool's read and by the check. Age: each line at each band's edge, an unknown age, a stricter
 * area two levels up, a tool in no area, the age a place lets people in from, and a certification that
 * lifts nothing. Presence: a guardian's allowed scan inside the window, at its edge and past it, at a tool
 * and an area inside the area, at another area, refused, after the moment, another adult, a tie ended and
 * none on record. The reasons in order, in a reader's answer and in the portal's, and a check's statements
 * the same however deep the place.
 */
final class AgreementAndAgeCheckTest extends CertificationsTestCase
{
    /** The organization's zone, ten hours behind the server's. */
    private const string ZONE = 'Pacific/Honolulu';

    private SignedAgreementFixture $signedAgreements;

    /** @var array<string, string|int|null> Each setting the test set, by name, to its stored value before; null where none was stored. */
    private array $settingsBefore = [];

    private Document $placeAgreement;

    /** @var array{person: Person, headers: array<string, string>} */
    private array $keeper;

    /** Each person's badge, a phone enrolled for them at their first code. */
    private ?BadgeCodes $badges = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->setting(PeopleSettings::TIME_ZONE, self::ZONE);
        $this->signedAgreements = $this->app->make(SignedAgreementFixture::class);
        $this->placeAgreement = $this->signedAgreements->agreement();
        // The stored settings outlive a test, so the day another test set is not read here.
        $this->setting(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, '');
        $this->keeper = $this->keeper();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // The stored settings outlive a test: each one set here is put back, so no later test reads this zone.
        $fixture = $this->app->make(SettingFixture::class);
        $store = $this->app->make(SettingsStore::class);
        foreach ($this->settingsBefore as $name => $before) {
            if ($before !== null) {
                $fixture->set($name, $before);
            } elseif (($declaration = $store->declared($name)) !== null) {
                DB::transaction(static fn (): bool|Refusal => $store->unset($declaration));
            }
        }
        parent::tearDown();
    }

    public function test_the_agreement_lets_in_whoever_is_current_and_refuses_with_its_lines_naming_it_otherwise(): void
    {
        $door = $this->area($this->keeper['headers']);
        $reader = $this->readerAt('area', $door);
        $signed = $this->member($this->born(34));
        $never = $this->member($this->born(34), signs: false);
        $guardian = $this->member($this->born(42));
        $own = $this->member($this->born(12), signs: false, guardian: $guardian);
        $theirs = $this->member($this->born(12), signs: false, guardian: $guardian);
        $this->signedAgreements->sign($this->placeAgreement, $own, null);
        $this->signedAgreements->sign($this->placeAgreement, $theirs, $guardian, own: false);

        $this->assertSame([true, 'Go ahead', []], $this->lines($this->scan($this->badgeOf($signed), $reader), 'allowed', 'line2', 'missingAgreements'));
        $this->assertSame(['agreementMissing', 'Not signed yet', 'Sign on your phone', [['id' => $this->placeAgreement->public_id, 'name' => 'Liability release']]], self::withoutTags($this->lines($this->scan($this->badgeOf($never), $reader), 'reason', 'line1', 'line2', 'missingAgreements')), 'Never signed: the check names it.');
        $this->assertSame('agreementMissing', $this->scan($this->badgeOf($own), $reader)->json('reason'), 'Under 18, their own part alone.');
        $this->assertSame('agreementMissing', $this->scan($this->badgeOf($theirs), $reader)->json('reason'), 'Under 18, the guardian\'s part alone.');
        $this->signedAgreements->sign($this->placeAgreement, $own, $guardian, own: false);
        $this->assertTrue($this->scan($this->badgeOf($own), $reader)->json('allowed'), 'Both parts.');

        $lasting = $this->signedAgreements->agreement(1);
        $this->signedAgreements->requireOn($this->areaOf($door), $lasting);
        $short = $this->member($this->born(34), signs: false);
        $this->signedAgreements->sign($lasting, $short);
        $this->assertTrue($this->scan($this->badgeOf($short), $reader)->json('allowed'));
        $this->travel(2)->days();
        $this->assertSame('agreementMissing', $this->scan($this->badgeOf($short), $reader)->json('reason'), 'Its signature ran out.');

        $this->signedAgreements->requireOn($this->areaOf($door), $this->placeAgreement);
        $this->assertTrue($this->scan($this->badgeOf($signed), $reader)->json('allowed'));
        $book = $this->app->make(TestAgreements::class);
        $day = CarbonImmutable::now(self::ZONE)->addDay()->format('Y-m-d');
        DB::transaction(fn (): mixed => $book->publish($this->placeAgreement, "A sample agreement, again.\nYou take part at your own risk.", $day));
        $this->assertTrue($this->scan($this->badgeOf($signed), $reader)->json('allowed'), 'Until the sign-again day has passed.');
        $this->travel(3)->days();
        $this->assertSame('agreementMissing', $this->scan($this->badgeOf($signed), $reader)->json('reason'), 'The sign-again day passed.');

        $this->signedAgreements->requireOn($this->areaOf($door));
        $this->assertSame([true, 'Go ahead'], $this->lines($this->scan($this->badgeOf($never), $reader), 'allowed', 'line2'), 'An area that lists nothing asks nothing, of a person who signed nothing.');
    }

    public function test_a_members_only_agreement_on_the_area_at_the_top_is_asked_of_members_alone_and_its_set_is_read_once_for_two(): void
    {
        $door = $this->area($this->keeper['headers']);
        $reader = $this->readerAt('area', $door);
        $membersOnly = $this->signedAgreements->agreement(title: 'Members agreement');
        $this->forMembers($membersOnly);
        $this->signedAgreements->requireOn($this->areaOf($door), $this->placeAgreement, $membersOnly);
        $member = $this->member($this->born(34));
        $nonmember = $this->member($this->born(34), member: false);
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $this->assertSame(['agreementMissing', [['id' => $membersOnly->public_id, 'name' => 'Members agreement']]], self::withoutTags($this->lines($this->scan($this->badgeOf($member), $reader), 'reason', 'missingAgreements')), 'A member is asked the members\' agreement, and refused naming it.');
        $asked = $this->ask($member, $this->areaOf($door), $now);
        $this->assertSame([AccessReason::AgreementMissing], $asked->reasons, 'An ask is answered alike.');
        $this->assertSame([$membersOnly->public_id], array_map(static fn (AgreementNotCurrent $missing): string => $missing->id->value, $asked->missingAgreements));
        $this->assertNotContains(AccessReason::AgreementMissing, $this->ask($nonmember, $this->areaOf($door), $now)->reasons, 'A nonmember is not asked it.');
        $this->signedAgreements->sign($membersOnly, $member);
        $this->assertTrue($this->scan($this->badgeOf($member), $reader)->json('allowed'));

        $imported = $this->member($this->born(34));
        $this->brought($imported);
        $this->setting(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, CarbonImmutable::parse($this->app->make(MembershipDays::class)->today())->addDays(7)->format('Y-m-d'));
        $this->assertTrue($this->scan($this->badgeOf($imported), $reader)->json('allowed'), 'The import\'s grace is unchanged.');
        $this->setting(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, '');

        $one = $this->statementsOfAsk($member, $door);
        $second = $this->signedAgreements->agreement(title: 'Members shop rules');
        $this->forMembers($second);
        $this->signedAgreements->requireOn($this->areaOf($door), $this->placeAgreement, $membersOnly, $second);
        $this->signedAgreements->sign($second, $member);
        $this->assertSame($one, $this->statementsOfAsk($member, $door), 'Two agreements for members read the set once, as one does.');
        // Made for everyone again, so no later test at these areas meets an agreement for a set.
        $this->app->make(DocumentBook::class)->change($membersOnly, new DocumentChange(true, null), null);
        $this->app->make(DocumentBook::class)->change($second, new DocumentChange(true, null), null);
    }

    public function test_an_id_check_listed_on_a_doors_area_is_never_asked_at_the_door(): void
    {
        $door = $this->area($this->keeper['headers']);
        $reader = $this->readerAt('area', $door);
        $area = $this->areaOf($door);
        $requirements = $this->app->make(AreaRequirements::class);
        $areas = $this->app->make(Areas::class);
        $placeAgreement = $this->placeAgreement;
        DB::transaction(static function () use ($requirements, $areas, $area, $placeAgreement): void {
            $requirements->set($areas->inUseForUpdate($area->public_id) ?? $area, [new RequirementToSet(RequirementType::IdentityCheck), new RequirementToSet(RequirementType::Agreement, $placeAgreement)]);
        });
        $member = $this->member($this->born(34));

        $this->assertSame([true, 'Go ahead'], $this->lines($this->scan($this->badgeOf($member), $reader), 'allowed', 'line2'), 'A member with no ID check on record, current in the agreement.');
        $this->assertSame([$this->placeAgreement->id], array_map(static fn (Document $agreement): int => $agreement->id, $requirements->agreementsAt($area->chain())), 'The agreement alone is read for the door.');
    }

    public function test_a_place_asks_what_every_area_above_it_lists_and_names_only_what_the_person_is_not_current_in(): void
    {
        [$top, $middle, $shop] = $this->chain($this->keeper['headers'], 3);
        $saw = $this->tool($this->keeper['headers'], $shop);
        $shopRules = $this->signedAgreements->agreement();
        $this->signedAgreements->requireOn($this->areaOf($shop), $shopRules);
        $atSaw = $this->readerAt('tool', $saw);
        $atMiddle = $this->readerAt('area', $middle);
        $building = $this->member($this->born(34));
        $both = $this->member($this->born(34));
        $this->signedAgreements->sign($shopRules, $both);
        $none = $this->member($this->born(34), signs: false);

        $portal = $this->callOperation('GET', '/api/v1/tools/'.$saw, headers: $this->callers->signedIn($none)['headers'])->assertStatus(200);
        $this->assertSame([[$shopRules->public_id, $this->placeAgreement->public_id], ['agreementMissing']], [array_column((array) $portal->json('yours.missingAgreements'), 'id'), $portal->json('yours.reasons')], 'The tool\'s read names each, the nearest area\'s first: the one two levels up is asked at a tool below.');
        $this->assertSame(['agreementMissing', [['id' => $shopRules->public_id, 'name' => 'Liability release']]], self::withoutTags($this->lines($this->scan($this->badgeOf($building), $atSaw), 'reason', 'missingAgreements')), 'Current in the top area\'s alone: the shop\'s own is named, and only it.');
        $this->assertTrue($this->scan($this->badgeOf($building), $atMiddle)->json('allowed'), 'The area between asks the top area\'s alone.');
        $this->assertTrue($this->scan($this->badgeOf($both), $atSaw)->json('allowed'), 'Current in both.');
        $this->assertSame('agreementMissing', $this->scan($this->badgeOf($none), $atMiddle)->json('reason'));
    }

    public function test_hardware_placed_nowhere_and_a_tool_in_no_area_ask_what_every_area_at_the_top_lists(): void
    {
        $this->area($this->keeper['headers']);
        $loose = $this->tool($this->keeper['headers']);
        $atLoose = $this->readerAt('tool', $loose);
        $nowhere = $this->reader($this->keeper['headers'])['key'];
        $person = $this->member($this->born(34), signs: false);

        foreach ([$atLoose, $nowhere] as $reader) {
            $refused = $this->scan($this->badgeOf($person), $reader);
            $this->assertSame('agreementMissing', $refused->json('reason'));
            $this->assertContains($this->placeAgreement->public_id, array_column((array) $refused->json('missingAgreements'), 'id'), 'Among what the areas at the top list, the test\'s own.');
        }
        $this->assertContains($this->placeAgreement->public_id, array_column((array) $this->callOperation('GET', '/api/v1/tools/'.$loose, headers: $this->callers->signedIn($person)['headers'])->assertStatus(200)->json('yours.missingAgreements'), 'id'));
        $this->signedAgreements->current($person);
        $this->assertTrue($this->scan($this->badgeOf($person), $atLoose)->json('allowed'));
        $this->assertTrue($this->scan($this->badgeOf($person), $nowhere)->json('allowed'));
    }

    public function test_an_imported_member_in_good_standing_is_let_in_without_the_agreements_until_the_day_and_the_record_says_so(): void
    {
        $building = $this->area($this->keeper['headers']);
        $door = $this->area($this->keeper['headers'], $building);
        $shopRules = $this->signedAgreements->agreement();
        $this->signedAgreements->requireOn($this->areaOf($door), $shopRules);
        $reader = $this->readerAt('area', $door);
        $imported = $this->member($this->born(34));
        $this->brought($imported);
        $local = $this->member($this->born(34));
        $lapsing = $this->member($this->born(34));
        $this->brought($lapsing);
        $days = $this->app->make(MembershipDays::class);

        $this->assertSame(['agreementMissing', 'Not signed yet', 'Sign on your phone'], $this->lines($this->scan($this->badgeOf($imported), $reader)), 'With no day set, everyone is asked the shop\'s own.');
        $this->assertFalse($this->lastRecordOf($imported)->agreements_not_asked);

        $this->setting(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, CarbonImmutable::parse($days->today())->addDays(70)->format('Y-m-d'));
        $this->assertSame([true, 'Go ahead'], $this->lines($this->scan($this->badgeOf($imported), $reader), 'allowed', 'line2'), 'Before the day, a badge of an imported member in good standing, not current in the shop\'s own.');
        $this->assertTrue($this->lastRecordOf($imported)->agreements_not_asked, 'The record says the agreements were not asked.');
        $this->assertSame('agreementMissing', $this->scan($this->badgeOf($local), $reader)->json('reason'), 'A person not from the import is always asked.');

        $this->travel(60)->days();
        $this->assertSame([AccessReason::MembershipLapsed, AccessReason::AgreementMissing], $this->ask($lapsing, $this->areaOf($door), CarbonImmutable::now()->toDateTimeImmutable())->reasons, 'Not in good standing: refused for standing, as ever, and asked for the agreements.');
        $this->assertSame(['membershipLapsed', []], $this->lines($this->scan($this->badgeOf($lapsing), $reader), 'reason', 'missingAgreements'), 'Refused for standing: the check names no agreement, which would be a second fact about the person.');
        $this->assertFalse($this->lastRecordOf($lapsing)->agreements_not_asked);

        $this->setting(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, $days->today());
        $fresh = $this->member($this->born(34));
        $this->brought($fresh);
        $this->assertSame('agreementMissing', $this->scan($this->badgeOf($fresh), $reader)->json('reason'), 'On the day itself, asked.');
        $this->assertFalse($this->lastRecordOf($fresh)->agreements_not_asked);
        $this->setting(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, '');
    }

    public function test_the_record_says_the_agreements_were_not_asked_only_where_the_check_let_the_member_in(): void
    {
        $room = $this->area($this->keeper['headers']);
        $saw = $this->tool($this->keeper['headers'], $room);
        $certification = $this->certification($this->keeper['headers']);
        $this->callOperationFromRead('PUT', '/api/v1/tools/'.$saw.'/requirements', ['certificationIds' => [$certification]], $this->keeper['headers'])->assertStatus(200);
        $uncertified = $this->member($this->born(34), signs: false);
        $certified = $this->member($this->born(34), signs: false);
        $this->brought($uncertified);
        $this->brought($certified);
        $this->grant($this->keeper['headers'], $certified, $certification)->assertStatus(200);
        $this->setting(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, CarbonImmutable::parse($this->app->make(MembershipDays::class)->today())->addDays(7)->format('Y-m-d'));
        $reader = $this->readerAt('tool', $saw);

        $this->assertSame('certificationMissing', $this->scan($this->badgeOf($uncertified), $reader)->json('reason'));
        $this->assertFalse($this->lastRecordOf($uncertified)->agreements_not_asked, 'Refused for another step: nobody was let past the agreements.');
        $this->assertTrue($this->scan($this->badgeOf($certified), $reader)->json('allowed'));
        $this->assertTrue($this->lastRecordOf($certified)->agreements_not_asked, 'Let in without the agreements.');
        $this->setting(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, '');
    }

    public function test_where_no_area_up_the_chain_has_a_reader_the_refusal_says_to_ask_an_admin(): void
    {
        $building = $this->area($this->keeper['headers']);
        $room = $this->area($this->keeper['headers'], $building);
        $saw = $this->tool($this->keeper['headers'], $room);
        $this->setLines('areas/'.$building, ['withGuardian', 'alone', 'alone']);
        $guardian = $this->member($this->born(42));
        $child = $this->member($this->born(12), guardian: $guardian);

        $this->assertSame(['guardianRequired', 'Guardian needed', 'Ask an admin'], $this->lines($this->scan($this->badgeOf($child), $this->readerAt('tool', $saw))), 'No door up the chain has a reader, so there is nowhere for the guardian to scan in.');
    }

    public function test_each_line_holds_from_the_first_moment_of_a_birthday_in_the_organizations_zone(): void
    {
        $room = $this->area($this->keeper['headers']);
        $this->setLines('areas/'.$room, ['notAtAll', 'withGuardian', 'alone']);
        $place = $this->areaOf($room);
        // The people sign at noon where the organization is, so each moment asked about below comes after their
        // signatures at whatever hour this runs: the last one is midnight on the server's clock, an evening hour there.
        $this->travelTo(CarbonImmutable::instance($this->ages()->today())->setTime(12, 0));
        $tomorrow = $this->ages()->today()->modify('+1 day');
        $guardian = $this->member($this->born(42));
        $turning16 = $this->member(CarbonImmutable::instance($tomorrow)->subYearsNoOverflow(16)->toDateTimeImmutable(), guardian: $guardian);
        $turning18 = $this->member(CarbonImmutable::instance($tomorrow)->subYearsNoOverflow(18)->toDateTimeImmutable(), guardian: $guardian);
        $before = $tomorrow->modify('-1 second');

        $fifteen = $this->ask($turning16, $place, $before);
        $this->assertSame([[AccessReason::AgeLimit], 16], [$fifteen->reasons, $fifteen->oldEnoughFrom]);
        $this->assertSame(['Not old enough', 'Ages 16 and up'], self::words($fifteen));
        $this->assertSame([AccessReason::GuardianRequired], $this->ask($turning16, $place, $tomorrow)->reasons, 'At 16 the line asks for the guardian.');
        $this->assertSame([AccessReason::GuardianRequired], $this->ask($turning18, $place, $before)->reasons);
        $this->assertSame([AccessReason::AgreementMissing], $this->ask($turning18, $place, $tomorrow)->reasons, 'At 18 the line is alone; the signatures given under 18 stop counting that day, so they sign as an adult.');
        $this->assertSame([AccessReason::GuardianRequired], $this->ask($turning18, $place, new \DateTimeImmutable($tomorrow->format('Y-m-d'), new \DateTimeZone('UTC')))->reasons, 'Midnight on the server\'s clock is still the day before where the organization is.');
    }

    public function test_an_unknown_age_is_refused_only_where_a_line_is_not_alone(): void
    {
        $strict = $this->area($this->keeper['headers']);
        $open = $this->area($this->keeper['headers']);
        $this->setLines('areas/'.$strict, ['alone', 'withGuardian', 'alone']);
        $this->setLines('areas/'.$open, ['alone', 'alone', 'alone']);
        $person = $this->member(null);

        $this->assertSame(['ageLimit', 'Birth date needed', 'Ask an admin'], $this->lines($this->scan($this->badgeOf($person), $this->readerAt('area', $strict))));
        $this->assertTrue($this->scan($this->badgeOf($person), $this->readerAt('area', $open))->json('allowed'), 'Every line alone: no age is asked.');
    }

    public function test_the_strictest_line_above_holds_and_a_certification_lifts_nothing(): void
    {
        [$top, , $room] = $this->chain($this->keeper['headers'], 3);
        $saw = $this->tool($this->keeper['headers'], $room);
        $loose = $this->tool($this->keeper['headers']);
        $this->setLines('areas/'.$top, ['notAtAll', 'alone', 'alone']);
        $this->setLines('tools/'.$saw, ['withGuardian', 'alone', 'alone']);
        $this->setLines('tools/'.$loose, ['notAtAll', 'notAtAll', 'notAtAll']);
        $certification = $this->certification($this->keeper['headers']);
        $this->callOperationFromRead('PUT', '/api/v1/tools/'.$saw.'/requirements', ['certificationIds' => [$certification]], $this->keeper['headers'])->assertStatus(200);
        $guardian = $this->member($this->born(42));
        $young = $this->member($this->born(15), guardian: $guardian);
        $adult = $this->member($this->born(30));
        $this->signedAgreements->current($adult);
        $this->grant($this->keeper['headers'], $young, $certification)->assertStatus(200);

        $this->assertSame(['ageLimit', 'Not old enough', 'Ages 16 and up'], $this->lines($this->scan($this->badgeOf($young), $this->readerAt('tool', $saw))), 'The top area two levels up is stricter than the tool, and the certification held lifts nothing.');
        $this->assertSame(['ageLimit', 'Not old enough', 'Ask an admin'], $this->lines($this->scan($this->badgeOf($adult), $this->readerAt('tool', $loose))), 'A tool in no area with its own lines, which let no band in.');
    }

    public function test_a_guardian_counts_as_present_by_an_allowed_scan_inside_the_area_within_the_window(): void
    {
        $building = $this->area($this->keeper['headers']);
        $room = $this->area($this->keeper['headers'], $building);
        $saw = $this->tool($this->keeper['headers'], $room);
        $elsewhere = $this->area($this->keeper['headers']);
        $this->setLines('areas/'.$building, ['withGuardian', 'alone', 'alone']);
        $guardian = $this->member($this->born(42));
        $child = $this->member($this->born(12), guardian: $guardian);
        $stranger = $this->member($this->born(40));
        $atBuilding = $this->readerAt('area', $building);
        $atSaw = $this->readerAt('tool', $saw);
        $atRoom = $this->readerAt('area', $room);
        $atElsewhere = $this->readerAt('area', $elsewhere);
        $place = $this->areaOf($building);

        $this->assertSame(['guardianRequired', 'Guardian needed', 'Guardian scans first'], $this->lines($this->scan($this->badgeOf($child), $atBuilding)));
        $this->scan($this->badgeOf($stranger), $atBuilding)->assertJsonPath('allowed', true);
        $this->assertSame('guardianRequired', $this->scan($this->badgeOf($child), $atBuilding)->json('reason'), 'Another adult who is no guardian.');
        $this->scan($this->badgeOf($guardian), $atElsewhere)->assertJsonPath('allowed', true);
        $this->assertSame('guardianRequired', $this->scan($this->badgeOf($child), $atBuilding)->json('reason'), 'At another area.');

        $this->travel(1)->hours();
        $scanned = CarbonImmutable::now();
        $this->scan($this->badgeOf($guardian), $atBuilding)->assertJsonPath('allowed', true);
        $this->assertSame([true, 'Go ahead'], $this->lines($this->scan($this->badgeOf($child), $atBuilding), 'allowed', 'line2'));
        $this->assertTrue($this->ask($child, $place, $scanned->addSeconds(900)->toDateTimeImmutable())->allowed, 'At the very edge of the window.');
        $this->assertSame([AccessReason::GuardianRequired], $this->ask($child, $place, $scanned->addSeconds(901)->toDateTimeImmutable())->reasons, 'Just outside it.');
        $this->assertSame([AccessReason::GuardianRequired], $this->ask($child, $place, $scanned->subSecond()->toDateTimeImmutable())->reasons, 'A scan after the moment counts for nothing.');
        $this->setting(AccessSettings::GUARDIAN_PRESENCE_SECONDS, 60);
        $this->assertSame([AccessReason::GuardianRequired], $this->ask($child, $place, $scanned->addSeconds(61)->toDateTimeImmutable())->reasons, 'The window is the setting.');
        $this->setting(AccessSettings::GUARDIAN_PRESENCE_SECONDS, AccessSettings::DEFAULT_GUARDIAN_PRESENCE_SECONDS);

        $this->travel(1)->hours();
        $this->scan($this->badgeOf($guardian), $atSaw)->assertJsonPath('allowed', true);
        $this->assertTrue($this->scan($this->badgeOf($child), $atBuilding)->json('allowed'), 'At a tool inside the area.');
        $this->travel(1)->hours();
        $this->scan($this->badgeOf($guardian), $atRoom)->assertJsonPath('allowed', true);
        $this->assertTrue($this->scan($this->badgeOf($child), $atBuilding)->json('allowed'), 'At an area inside it.');

        $this->travel(1)->hours();
        $this->signedAgreements->requireOn($this->areaOf($building), $this->placeAgreement, $this->signedAgreements->agreement());
        $this->assertSame('agreementMissing', $this->scan($this->badgeOf($guardian), $atBuilding)->json('reason'));
        $this->signedAgreements->requireOn($this->areaOf($building), $this->placeAgreement);
        $this->assertSame('guardianRequired', $this->scan($this->badgeOf($child), $atBuilding)->json('reason'), 'A refused scan counts for nothing.');

        $this->travel(1)->hours();
        $this->scan($this->badgeOf($guardian), $atBuilding)->assertJsonPath('allowed', true);
        $guardianships = $this->app->make(Guardianships::class);
        $this->assertTrue(DB::transaction(static fn (): bool => $guardianships->remove($guardian, $child)));
        $this->assertSame(['guardianRequired', 'Guardian needed', 'Ask an admin'], $this->lines($this->scan($this->badgeOf($child), $atBuilding)), 'The tie ended: no guardian on record.');
    }

    public function test_a_guardian_at_the_building_counts_at_a_tool_whose_room_has_no_reader_and_not_where_it_has_one(): void
    {
        $building = $this->area($this->keeper['headers']);
        $withReader = $this->area($this->keeper['headers'], $building);
        $withoutReader = $this->area($this->keeper['headers'], $building);
        $sawWith = $this->tool($this->keeper['headers'], $withReader);
        $sawWithout = $this->tool($this->keeper['headers'], $withoutReader);
        $this->setLines('areas/'.$building, ['withGuardian', 'alone', 'alone']);
        $atBuilding = $this->readerAt('area', $building);
        $this->readerAt('area', $withReader);
        [$atSawWith, $atSawWithout] = [$this->readerAt('tool', $sawWith), $this->readerAt('tool', $sawWithout)];
        $guardian = $this->member($this->born(42));
        $child = $this->member($this->born(12), guardian: $guardian);

        $this->scan($this->badgeOf($guardian), $atBuilding)->assertJsonPath('allowed', true);

        $this->assertSame(['guardianRequired', 'Guardian needed', 'Guardian scans first'], $this->lines($this->scan($this->badgeOf($child), $atSawWith)), 'The room has its own reader: a scan at the building\'s door is not one in the room.');
        $this->assertSame([true, 'Go ahead'], $this->lines($this->scan($this->badgeOf($child), $atSawWithout), 'allowed', 'line2'), 'Nobody badges into a room with no reader: the building is the nearest area that has one.');
    }

    public function test_presence_is_one_statement_and_counts_only_an_allowed_scan_inside_the_place_within_the_seconds(): void
    {
        $building = $this->area($this->keeper['headers']);
        $room = $this->area($this->keeper['headers'], $building);
        $inner = $this->area($this->keeper['headers'], $room);
        $saw = $this->tool($this->keeper['headers'], $inner);
        [$atSaw, $atRoom, $atOther] = [$this->readerAt('tool', $saw), $this->readerAt('area', $room), $this->readerAt('area', $this->area($this->keeper['headers']))];
        $one = $this->member($this->born(40));
        $two = $this->member($this->born(40));
        $three = $this->member($this->born(40), signs: false);
        $this->scan($this->badgeOf($one), $atSaw)->assertJsonPath('allowed', true);
        $this->scan($this->badgeOf($two), $atRoom)->assertJsonPath('allowed', true);
        $this->scan($this->badgeOf($two), $atOther)->assertJsonPath('allowed', true);
        $this->scan($this->badgeOf($three), $atSaw)->assertJsonPath('allowed', false);
        $presence = $this->app->make(AccessPresence::class);
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $people = [$three, $two, $one];
        $place = $this->areaOf($building);

        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements++;
        });
        $atBuilding = $presence->presentAmong($people, $place, 0, $now);
        $this->assertSame(1, $statements, 'One statement, three levels deep.');
        $this->assertSame([$two->id, $one->id], array_map(static fn (Person $person): int => $person->id, $atBuilding), 'In the order given; the refused scan is not there.');
        $this->assertSame([$one->id], array_map(static fn (Person $person): int => $person->id, $presence->presentAmong($people, $this->toolOf($saw), 0, $now)), 'At a tool, a scan at that tool.');
        $this->assertSame([$one->id], array_map(static fn (Person $person): int => $person->id, $presence->presentAmong($people, $this->areaOf($inner), 0, $now)));
        $this->assertSame([], $presence->presentAmong($people, $this->areaOf($building), 60, $now->modify('-1 second')), 'Nothing after the moment.');
        $this->assertSame([], $presence->presentAmong($people, $this->areaOf($building), 59, $now->modify('+60 seconds')), 'Nothing older than the seconds.');
        $this->assertCount(2, $presence->presentAmong($people, $this->areaOf($building), 60, $now->modify('+60 seconds')), 'The edge counts.');
    }

    public function test_every_reason_comes_in_order_at_the_reader_and_in_the_portal(): void
    {
        $room = $this->area($this->keeper['headers']);
        $saw = $this->tool($this->keeper['headers'], $room);
        $this->setLines('tools/'.$saw, ['notAtAll', 'alone', 'alone']);
        $certification = $this->certification($this->keeper['headers']);
        $this->callOperationFromRead('PUT', '/api/v1/tools/'.$saw.'/requirements', ['certificationIds' => [$certification]], $this->keeper['headers'])->assertStatus(200);
        $guardian = $this->member($this->born(42));
        $young = $this->member($this->born(15), signs: false, guardian: $guardian);
        $this->signedAgreements->sign($this->placeAgreement, $young, null);
        $reader = $this->readerAt('tool', $saw);
        $pending = $this->app->make(AccessCheckFixture::class)->pending();

        $this->assertSame(['agreementMissing', 'Not signed yet', 'Sign on your phone'], $this->lines($this->scan($this->badgeOf($young), $reader)), 'The reader shows the first.');
        $portal = $this->callOperation('GET', '/api/v1/tools/'.$saw, headers: $this->callers->signedIn($young)['headers'])->assertStatus(200);
        $this->assertSame([false, ['agreementMissing', 'ageLimit', 'certificationMissing'], [['id' => $this->placeAgreement->public_id, 'name' => 'Liability release']]], [$portal->json('yours.allowed'), $portal->json('yours.reasons'), self::withoutTags($portal->json('yours.missingAgreements'))], 'Under 18 with their own part alone: the tool\'s read names the agreement.');

        $this->callOperationFromRead('POST', '/api/v1/tools/'.$saw.'/takeOutOfService', ['reason' => 'Blade being replaced'], $this->keeper['headers'])->assertStatus(200);
        $marked = $this->callOperation('GET', '/api/v1/tools/'.$saw, headers: $this->callers->signedIn($young)['headers'])->assertStatus(200);
        $this->assertSame(['outOfService', 'agreementMissing', 'ageLimit', 'certificationMissing'], $marked->json('yours.reasons'));
        $this->assertSame([AccessReason::OutOfService, AccessReason::MembershipPending, AccessReason::CertificationMissing], $this->ask($pending, $this->toolOf($saw), CarbonImmutable::now()->toDateTimeImmutable(), false)->reasons, 'An adult current in the agreement: neither step adds a reason.');
        $this->assertSame([AccessReason::OutOfService, AccessReason::NoMembership, AccessReason::AgreementMissing, AccessReason::CertificationMissing], $this->ask($this->member($this->born(30), signs: false, member: false), $this->toolOf($saw), CarbonImmutable::now()->toDateTimeImmutable(), false)->reasons, 'With no membership and not current in the agreement.');
    }

    public function test_a_check_with_a_guardian_costs_the_same_however_deep_the_tool(): void
    {
        $guardian = $this->member($this->born(42));
        $child = $this->member($this->born(12), guardian: $guardian);
        $counts = [];
        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements++;
        });
        foreach ([1, 4] as $levels) {
            $chain = $this->chain($this->keeper['headers'], $levels);
            $tool = $this->tool($this->keeper['headers'], $chain[$levels - 1]);
            // On only, so the second scan is decided in full, as an extension, and is no scan off.
            $this->callOperationFromRead('PATCH', '/api/v1/tools/'.$tool, ['sessionMode' => 'onOnly'], $this->keeper['headers'])->assertStatus(200);
            $this->setLines('areas/'.$chain[0], ['withGuardian', 'alone', 'alone']);
            $reader = $this->readerAt('tool', $tool);
            $this->scan($this->badgeOf($guardian), $this->readerAt('area', $chain[$levels - 1]))->assertJsonPath('allowed', true);
            $this->scan($this->badgeOf($child), $reader)->assertJsonPath('allowed', true);
            $before = $statements;
            $this->scan($this->badgeOf($child), $reader)->assertJsonPath('allowed', true);
            $counts[$levels] = $statements - $before;
        }

        $this->assertSame($counts[1], $counts[4], 'Four levels cost what one does.');
    }

    /**
     * Make an area through the operation; one at the top lists the test's own agreement.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  ?string  $parentId  The area it goes inside; null for the top.
     * @return string Its id.
     */
    #[\Override]
    protected function area(array $as, ?string $parentId = null): string
    {
        $id = parent::area($as, $parentId);
        if ($parentId === null) {
            $this->signedAgreements->requireOn($this->areaOf($id), $this->placeAgreement);
        }

        return $id;
    }

    /**
     * A person in good standing, current in the test's own agreement by their own signature and their
     * guardian's where they have one, unless told not to sign.
     *
     * @param  ?\DateTimeImmutable  $born  Their date of birth; null for none on record.
     * @param  bool  $signs  Whether they sign the agreement, with their guardian beside them.
     * @param  ?Person  $guardian  The guardian on record tied to them; null for none.
     * @param  bool  $member  Whether they are a member in good standing; false for no membership.
     */
    private function member(?\DateTimeImmutable $born, bool $signs = true, ?Person $guardian = null, bool $member = true): Person
    {
        $id = $this->ids->next()->value;
        $person = $this->app->make(PersonRecords::class)->create(new NewPerson('Sample Person '.$id, $born, "person-{$id}@example.org"));
        if ($guardian !== null) {
            $this->assertTrue($this->app->make(Guardianships::class)->add($guardian, $person));
        }
        if ($member) {
            $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $person);
        }
        if ($signs) {
            $this->signedAgreements->sign($this->placeAgreement, $person, $guardian);
        }

        return $person;
    }

    /**
     * Make an agreement for the members in good standing alone.
     *
     * @param  Document  $agreement  The agreement.
     */
    private function forMembers(Document $agreement): void
    {
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentBook::class)->change($agreement, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::GoodStanding)), null));
    }

    /**
     * How many statements the decider's answer for a person at an area takes, after a first answer has read what is
     * read once.
     *
     * @param  Person  $person  The person.
     * @param  string  $areaId  The area.
     */
    private function statementsOfAsk(Person $person, string $areaId): int
    {
        $area = $this->areaOf($areaId);
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $this->ask($person, $area, $now);
        $statements = 0;
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements++;
        });
        $this->assertTrue($this->ask($person, $area, $now)->allowed);
        $counted = $statements;

        return $counted;
    }

    /**
     * A new code of a person's badge, as their phone shows it now.
     *
     * @param  Person  $person  Whose it is.
     */
    private function badgeOf(Person $person): string
    {
        $this->badges ??= $this->app->make(BadgeCodes::class);

        return $this->badges->codeOf($person);
    }

    /**
     * Link a person from an import source of the test's own, as the move brings them.
     *
     * @param  Person  $person  The person.
     */
    private function brought(Person $person): void
    {
        DB::transaction(static function () use ($person): void {
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.bin2hex(random_bytes(5)), 'person_id' => $person->id]))->save();
        });
    }

    /**
     * The last access record of a person.
     *
     * @param  Person  $person  The person.
     */
    private function lastRecordOf(Person $person): AccessRecord
    {
        return (new AccessRecord)->newQuery()->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();
    }

    /**
     * The day a person of an age today was born, in the organization's zone.
     *
     * @param  int  $years  The age.
     */
    private function born(int $years): \DateTimeImmutable
    {
        return CarbonImmutable::instance($this->ages()->today())->subYearsNoOverflow($years)->toDateTimeImmutable();
    }

    /**
     * The ages part.
     */
    private function ages(): PersonAges
    {
        return $this->app->make(PersonAges::class);
    }

    /**
     * Ask the decider about a person's badge at a place and a moment.
     *
     * @param  Person  $person  The person.
     * @param  Tool|Area  $place  Where.
     * @param  \DateTimeImmutable  $at  When.
     * @param  bool  $inService  Whether the place is in service.
     */
    private function ask(Person $person, Tool|Area $place, \DateTimeImmutable $at, bool $inService = true): AccessAnswer
    {
        return $this->app->make(AccessDecision::class)->decide(new AccessQuestion($person, $at, $inService, null, AccessCredentialType::Badge, 1, $place));
    }

    /**
     * Set a setting, and read the settings again. The value stored before is kept, for {@see tearDown()}.
     *
     * @param  string  $name  The setting.
     * @param  string|int  $value  Its value.
     */
    private function setting(string $name, string|int $value): void
    {
        if (! array_key_exists($name, $this->settingsBefore)) {
            $stored = $this->app->make(StoredSettings::class);
            $this->settingsBefore[$name] = ! DB::table('settings')->where('name', $name)->exists() ? null : (is_int($value) ? $stored->storedInteger($name) : $stored->storedText($name));
        }
        $this->app->make(SettingFixture::class)->set($name, $value);
        $this->app->make(StoredSettings::class)->refresh();
    }

    /**
     * Set a tool's or an area's lines for the bands from 0, 16 and 18, through the operation.
     *
     * @param  string  $path  `tools/<id>` or `areas/<id>`.
     * @param  array{0: string, 1: string, 2: string}  $lines  The three lines.
     */
    private function setLines(string $path, array $lines): void
    {
        $this->callOperation('PUT', '/api/v1/'.$path.'/ageLines', ['ageLines' => array_map(static fn (int $from, string $line): array => ['fromAge' => $from, 'line' => $line], [0, 16, 18], $lines)], $this->withTagOf('/api/v1/'.$path, $this->keeper['headers']))->assertStatus(200);
    }

    /**
     * A reader added, set up and located at a tool or an area: its key.
     *
     * @param  string  $type  `tool` or `area`.
     * @param  string  $placeId  The place.
     */
    private function readerAt(string $type, string $placeId): string
    {
        $reader = $this->reader($this->keeper['headers']);
        $this->locate($this->keeper['headers'], $reader['id'], $type, $placeId)->assertStatus(200);

        return $reader['key'];
    }

    /**
     * Check a code with start, as a reader does.
     *
     * @param  string  $code  What was scanned.
     * @param  string  $key  The reader's key.
     * @return TestResponse<Response>
     */
    private function scan(string $code, string $key): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $code, 'action' => 'start'], $this->withKey($key))->assertStatus(200);
    }

    /**
     * Some fields of a reader's answer, each line at most a reader's line.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     * @param  string  ...$fields  The fields; the reason and the two lines where none are named.
     * @return list<mixed>
     */
    private function lines(TestResponse $answer, string ...$fields): array
    {
        foreach (['line1', 'line2'] as $line) {
            $this->assertLessThanOrEqual(AccessWords::LONGEST, mb_strlen((string) $answer->json($line)));
        }

        return array_map(static fn (string $field): mixed => $answer->json($field), $fields === [] ? ['reason', 'line1', 'line2'] : array_values($fields));
    }

    /**
     * The two lines a reader shows for an answer.
     *
     * @param  AccessAnswer  $answer  The answer.
     * @return list<string>
     */
    private static function words(AccessAnswer $answer): array
    {
        $lines = AccessWords::of($answer, '');

        return [$lines->line1, $lines->line2];
    }

    /**
     * An area by its id.
     *
     * @param  string  $id  The id.
     */
    private function areaOf(string $id): Area
    {
        return (new Area)->newQuery()->where('public_id', $id)->firstOrFail();
    }

    /**
     * A tool by its id.
     *
     * @param  string  $id  The id.
     */
    private function toolOf(string $id): Tool
    {
        return (new Tool)->newQuery()->where('public_id', $id)->firstOrFail();
    }
}
