<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Certifications\CertificationState;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\RegistrationState;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessResult;
use App\Support\Access\AccessSettings;
use App\Support\Access\AccessWords;
use App\Support\Access\AgeLineInForce;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Access\PlaceCertifications;
use App\Support\Access\RegistrationAccess;
use App\Support\Areas\AreaChain;
use App\Support\People\AgeBand;
use App\Support\PublicId;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\TimeSpan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStatuses;
use Tests\Support\Access\ScriptedStepsFiveAndSix;

/**
 * The decider's steps 5 and 6 (docs/design.md ACC-2, ACC-3, ACC-30, AGR-4, AGE-1, AGE-4, AGE-5, AGE-10, EVT-34):
 * the agreements the place requires, current in all, not current in some and named in the place's order, or
 * none required, asked at every place with the chain the asker read and at none with an empty chain; the line in force for
 * the person's band, at a tool or an area and never at no place, nothing asked where every line is alone,
 * an unknown age refused where one is not, the age from which a place lets people in named, and a guardian
 * asked for where present, at the area the place is; and the reasons of both collected in ACC-2's order,
 * after a session pass's own. The words of each reason fit a reader's line.
 */
final class AgreementAndAgeDecisionTest extends TestCase
{
    /** The moment of every question. */
    private \DateTimeImmutable $at;

    private ScriptedStatuses $statuses;

    private ScriptedAccessRegistrations $registrations;

    private ScriptedAccessCertifications $certifications;

    private ScriptedStepsFiveAndSix $steps;

    private ScriptedAccessDoors $doors;

    private AccessDecision $decision;

    private Person $person;

    private Person $guardian;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->at = new \DateTimeImmutable('@2000000000');
        $this->statuses = new ScriptedStatuses;
        $this->statuses->standing = MembershipStatus::Good;
        $this->registrations = new ScriptedAccessRegistrations;
        $this->certifications = new ScriptedAccessCertifications;
        $this->steps = new ScriptedStepsFiveAndSix;
        $this->doors = new ScriptedAccessDoors;
        $this->decision = new AccessDecision($this->statuses, $this->registrations, $this->doors, $this->certifications, ...$this->steps->parts());
        $this->person = new Person;
        $this->person->id = 1;
        $this->guardian = new Person;
        $this->guardian->id = 2;
    }

    public function test_the_agreements_are_asked_at_every_place_and_at_none_and_refuse_naming_each_not_current_in(): void
    {
        $building = $this->area(1, null);
        $shop = $this->area(2, 1);
        $shopChain = new AreaChain([$shop, $building]);
        $missing = [self::agreement('Shop rules'), self::agreement('Liability waiver')];
        foreach ([[null, null], [$building, new AreaChain([$building])], [$shop, $shopChain], [$this->tool(11, 2), $shopChain], [$this->tool(12, null), null]] as [$place, $chain]) {
            $this->steps->agreements->notCurrent = [];
            $this->steps->agreements->chains = [];
            $this->assertTrue($this->ask($place, $chain)->allowed, 'Current in all, or none required.');

            $this->steps->agreements->notCurrent = $missing;
            $refused = $this->ask($place, $chain);
            $this->assertSame([[AccessReason::AgreementMissing], $missing], [$refused->reasons, $refused->missingAgreements], 'Each not current in, in the place\'s order.');
            $this->assertSame(['Not signed yet', 'Sign on your phone'], self::lines($refused), 'The reader names no document.');
            $this->assertSame([$chain === null ? [] : $chain->areas], array_values(array_unique(array_map(static fn (AreaChain $asked): array => $asked->areas, $this->steps->agreements->chains), SORT_REGULAR)), 'The chain the asker read; empty at no place and at a tool in no area.');
        }
        $this->assertSame([$this->at], array_values(array_unique($this->steps->agreements->askedAt, SORT_REGULAR)), 'Asked at the moment of the question.');
    }

    public function test_age_is_asked_at_a_tool_or_an_area_and_nothing_at_no_place_or_where_every_line_is_alone(): void
    {
        $this->given(AgeLine::NotAtAll, AgeLine::NotAtAll, AgeLine::NotAtAll);
        $this->assertTrue($this->ask(null)->allowed, 'At no place no line is read.');
        $this->assertSame(0, $this->steps->ageLines->asked);

        $this->given(AgeLine::Alone, AgeLine::Alone, AgeLine::Alone);
        $this->assertTrue($this->ask($this->area(1, null))->allowed, 'Every line alone: no age is asked, so none on record does.');
        $this->assertSame([], $this->steps->ages->askedAt);

        $this->given(AgeLine::Alone, AgeLine::WithGuardian, AgeLine::Alone);
        $unknown = $this->ask($this->area(1, null));
        $this->assertSame([[AccessReason::AgeLimit], true, null], [$unknown->reasons, $unknown->birthDateMissing, $unknown->oldEnoughFrom]);
        $this->assertSame(['Birth date needed', 'Ask an admin'], self::lines($unknown), 'No date of birth, and a line there is not alone.');
        $this->assertSame([$this->at], $this->steps->ages->askedAt, 'The band on the day of the moment.');
    }

    public function test_a_line_not_at_all_names_the_youngest_older_band_it_lets_in_or_says_to_ask_an_admin(): void
    {
        $tool = $this->tool(11, null);
        $this->steps->ages->band = new AgeBand(0, 16);
        $this->given(AgeLine::NotAtAll, AgeLine::WithGuardian, AgeLine::Alone);
        $sixteen = $this->ask($tool);
        $this->assertSame([[AccessReason::AgeLimit], false, 16], [$sixteen->reasons, $sixteen->birthDateMissing, $sixteen->oldEnoughFrom]);
        $this->assertSame(['Not old enough', 'Ages 16 and up'], self::lines($sixteen));

        $this->given(AgeLine::NotAtAll, AgeLine::NotAtAll, AgeLine::Alone);
        $this->assertSame(['Not old enough', 'Ages 18 and up'], self::lines($this->ask($tool)));

        $this->steps->ages->band = new AgeBand(16, 18);
        $this->given(AgeLine::NotAtAll, AgeLine::NotAtAll, AgeLine::NotAtAll);
        $none = $this->ask($tool);
        $this->assertSame([null, ['Not old enough', 'Ask an admin']], [$none->oldEnoughFrom, self::lines($none)], 'No older band is let in.');

        $this->steps->ages->band = new AgeBand(18, null);
        $this->given(AgeLine::NotAtAll, AgeLine::NotAtAll, AgeLine::Alone);
        $this->assertTrue($this->ask($tool)->allowed, 'The person\'s own band is alone.');
    }

    public function test_a_line_with_a_guardian_lets_in_while_one_is_present_at_the_area_the_place_is(): void
    {
        $this->steps->ages->band = new AgeBand(16, 18);
        $this->given(AgeLine::NotAtAll, AgeLine::WithGuardian, AgeLine::Alone);
        $room = $this->area(2, 1);
        $saw = $this->tool(11, 2);
        $loose = $this->tool(12, null);

        $none = $this->ask($room);
        $this->assertSame([[AccessReason::GuardianRequired], true], [$none->reasons, $none->noGuardianOnRecord]);
        $this->assertSame(['Guardian needed', 'Ask an admin'], self::lines($none));
        $this->assertSame([], $this->steps->presence->questions, 'With no guardian on record, presence is not asked.');

        $this->steps->guardians->guardians = [$this->guardian];
        $away = $this->ask($room);
        $this->assertSame([[AccessReason::GuardianRequired], false], [$away->reasons, $away->noGuardianOnRecord]);
        $this->assertSame(['Guardian needed', 'Guardian scans first'], self::lines($away));

        $this->steps->presence->present = [$this->guardian];
        $this->steps->settings->set(AccessSettings::GUARDIAN_PRESENCE_SECONDS, 600);
        $this->steps->presence->questions = [];
        $this->assertTrue($this->ask($room)->allowed);
        $this->assertTrue($this->ask($saw, new AreaChain([$room, $this->area(1, null)]))->allowed);
        $this->assertTrue($this->ask($loose, new AreaChain([]))->allowed);
        $this->assertSame(
            [[2, Area::class, 600, $this->at], [2, Area::class, 600, $this->at], [12, Tool::class, 600, $this->at]],
            array_map(static fn (array $question): array => [$question['place']->id, $question['place']::class, $question['seconds'], $question['at']], $this->steps->presence->questions),
            'The area itself, the area the tool is in, and the tool itself where it is in no area, over the setting\'s seconds up to the moment.',
        );
    }

    public function test_a_tools_guardian_is_asked_for_at_the_nearest_area_up_its_chain_that_has_a_reader(): void
    {
        $this->steps->ages->band = new AgeBand(0, 16);
        $this->given(AgeLine::WithGuardian, AgeLine::Alone, AgeLine::Alone);
        $this->steps->guardians->guardians = [$this->guardian];
        $building = $this->area(1, null);
        $room = $this->area(2, 1);
        $chain = new AreaChain([$room, $building]);
        $saw = $this->tool(11, 2);

        foreach ([[[1], 1, 'Guardian scans first'], [[2, 1], 2, 'Guardian scans first'], [[], 2, 'Ask an admin']] as [$withReader, $asked, $line2]) {
            $this->doors->withReader = $withReader;
            $this->steps->presence->questions = [];
            $this->assertSame(['Guardian needed', $line2], self::lines($this->ask($saw, $chain)), 'Where no area up the chain has a reader, there is nowhere to scan in.');
            $this->assertSame([$asked], array_map(static fn (array $question): int => $question['place']->id, $this->steps->presence->questions), 'Readers at '.json_encode($withReader).': the nearest, the tool\'s own area first, and its own where none has one.');
        }
    }

    public function test_an_imported_member_in_good_standing_is_not_asked_for_the_agreements_before_the_day_and_says_so(): void
    {
        $door = $this->area(1, null);
        $this->steps->agreements->notCurrentInOne();
        $this->steps->imports->imported = [1];
        $day = '2033-05-18';
        $this->assertSame($day, $this->steps->days->dayOf($this->at), 'The moment falls on that day.');

        $this->assertSame([AccessReason::AgreementMissing], $this->ask($door)->reasons, 'With no day set, everyone is asked.');
        $this->assertSame([], $this->steps->imports->asked, 'And the import is not read.');

        $this->steps->settings->set(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, '2033-05-19');
        $passed = $this->ask($door);
        $this->assertSame([true, true], [$passed->allowed, $passed->agreementsNotAsked], 'Before the day: let in, and the agreements were not asked.');
        $this->assertSame(['Welcome', 'Go ahead'], self::lines($passed));
        foreach ([AccessCredentialType::Badge, AccessCredentialType::AccessCard] as $type) {
            $this->assertTrue($this->decision->decide(new AccessQuestion($this->person, $this->at, true, null, $type, 1, $door, new AreaChain([$door])))->agreementsNotAsked, $type->value);
        }
        $this->registrations->passes[7] = new RegistrationAccess(1, RegistrationState::Confirmed, false, false, true, new SessionAccess([1], [], 7200, 900, false), new TimeSpan($this->at->modify('+1 hour'), $this->at->modify('+3 hours')), [], null);
        $this->assertSame([true, true], [$this->pass($door, true)->allowed, $this->pass($door, true)->agreementsNotAsked], 'A session pass of the same member: the grace is the person\'s.');

        $this->steps->ages->band = new AgeBand(0, 16);
        $this->given(AgeLine::NotAtAll, AgeLine::Alone, AgeLine::Alone);
        $young = $this->ask($door);
        $this->assertSame([[AccessReason::AgeLimit], false], [$young->reasons, $young->agreementsNotAsked], 'The age step is untouched, and a refusal says nothing of the agreements not asked.');
        $this->given(AgeLine::Alone, AgeLine::Alone, AgeLine::Alone);

        $this->steps->settings->set(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, $day);
        $this->assertSame([[AccessReason::AgreementMissing], false], [$this->ask($door)->reasons, $this->ask($door)->agreementsNotAsked], 'On the day itself, asked.');

        $this->steps->settings->set(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, '2033-05-19');
        foreach ([[MembershipStatus::Grace, [AccessReason::AgreementMissing]], [MembershipStatus::Lapsed, [AccessReason::MembershipLapsed, AccessReason::AgreementMissing]], [MembershipStatus::Pending, [AccessReason::MembershipPending, AccessReason::AgreementMissing]]] as [$standing, $reasons]) {
            $this->statuses->standing = $standing;
            $this->assertSame($reasons, $this->ask($door)->reasons, $standing->value.': only good standing is passed over.');
        }
        $this->statuses->standing = MembershipStatus::Good;
        $this->steps->imports->imported = [];
        $this->assertSame([AccessReason::AgreementMissing], $this->ask($door)->reasons, 'A person not from the import is always asked.');
        $this->steps->imports->imported = [1];
        $this->steps->agreements->notCurrent = [];
        $this->assertFalse($this->ask($door)->agreementsNotAsked, 'Current in all: the agreements were asked.');
    }

    public function test_no_certification_lifts_a_line_and_the_reasons_come_in_the_order_of_the_steps(): void
    {
        $tool = $this->tool(11, null);
        $this->steps->ages->band = new AgeBand(0, 16);
        $this->given(AgeLine::NotAtAll, AgeLine::Alone, AgeLine::Alone);
        $held = $this->certification(5);
        $this->certifications->asked = new PlaceCertifications([$held], []);
        $this->certifications->statuses = [5 => CertificationState::Current];
        $this->assertSame([AccessReason::AgeLimit], $this->ask($tool)->reasons, 'Holding the tool\'s certification lifts nothing (AGE-10).');

        $this->certifications->statuses = [];
        $this->steps->agreements->notCurrentInOne();
        $this->statuses->standing = MembershipStatus::Lapsed;
        $all = $this->ask($tool, null, false);
        $this->assertSame([AccessReason::OutOfService, AccessReason::MembershipLapsed, AccessReason::AgreementMissing, AccessReason::AgeLimit, AccessReason::CertificationMissing], $all->reasons);
        $this->assertSame([false, 16], [$all->birthDateMissing, $all->oldEnoughFrom], 'What the words need is kept with the reasons.');
        $this->assertSame(['Out of service', 'Ask an admin'], self::lines($all), 'A reader shows the first.');

        $this->statuses->standing = MembershipStatus::Grace;
        $this->steps->agreements->notCurrent = [];
        $this->given(AgeLine::Alone, AgeLine::Alone, AgeLine::Alone);
        $this->certifications->statuses = [5 => CertificationState::Current];
        $allowed = $this->ask($tool);
        $this->assertSame([true, AccessNotice::PaymentOverdue], [$allowed->allowed, $allowed->notice], 'Nothing found: the notice is kept.');
    }

    public function test_a_session_pass_takes_both_steps_after_its_own_and_a_place_out_of_service_still_answers_alone(): void
    {
        $door = $this->area(2, null);
        $this->registrations->passes[7] = new RegistrationAccess(1, RegistrationState::Confirmed, false, false, true, new SessionAccess([2], [], 900, 900, false), new TimeSpan($this->at->modify('+1 hour'), $this->at->modify('+3 hours')), [], null);
        $this->steps->agreements->notCurrentInOne();
        $this->steps->ages->band = new AgeBand(0, 16);
        $this->given(AgeLine::WithGuardian, AgeLine::Alone, AgeLine::Alone);

        $early = $this->pass($door, true);
        $this->assertSame([AccessReason::PassNotValidNow, AccessReason::AgreementMissing, AccessReason::GuardianRequired], $early->reasons);
        $this->assertEquals($this->at->modify('+45 minutes'), $early->opensAt, 'The pass\'s own reason keeps when its window opens.');

        $this->registrations->passes[7] = new RegistrationAccess(1, RegistrationState::Confirmed, false, false, true, new SessionAccess([2], [], 7200, 900, false), new TimeSpan($this->at->modify('+1 hour'), $this->at->modify('+3 hours')), [], null);
        $this->assertSame([AccessReason::AgreementMissing, AccessReason::GuardianRequired], $this->pass($door, true)->reasons, 'In its window, the agreements and the age are its reasons.');
        $this->assertSame([AccessReason::OutOfService], $this->pass($door, false)->reasons, 'Out of service is the one reason, and the registration is not read.');
    }

    public function test_an_answer_keeps_what_the_words_need_with_its_reason_alone(): void
    {
        foreach ([
            static fn (): AccessResult => new AccessResult(false, [AccessReason::NoMembership], null, missingAgreements: [self::agreement('Shop rules')]),
            static fn (): AccessResult => new AccessResult(false, [AccessReason::AgreementMissing], null),
            static fn (): AccessResult => new AccessResult(false, [AccessReason::NoMembership], null, birthDateMissing: true),
            static fn (): AccessResult => new AccessResult(false, [AccessReason::NoMembership], null, oldEnoughFrom: 16),
            static fn (): AccessResult => new AccessResult(false, [AccessReason::AgeLimit], null, birthDateMissing: true, oldEnoughFrom: 16),
            static fn (): AccessResult => new AccessResult(false, [AccessReason::AgeLimit], null, oldEnoughFrom: 0),
            static fn (): AccessResult => new AccessResult(false, [AccessReason::AgeLimit], null, noGuardianOnRecord: true),
            static fn (): AccessResult => new AccessResult(true, [], null, missingAgreements: [self::agreement('Shop rules')]),
            static fn (): AccessResult => AccessResult::agreementsMissing([self::agreement('Shop rules')])->withAgreementsNotAsked(),
        ] as $index => $made) {
            try {
                $made();
                $this->fail("Answer {$index} does not fit together.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $later = new AccessResult(false, [AccessReason::NoMembership, AccessReason::GuardianRequired], null, noGuardianOnRecord: true);
        $this->assertSame(['No membership', 'Join to use this'], self::lines($later), 'Kept with a later reason, it words only that one.');
    }

    public function test_every_line_of_the_three_reasons_fits_a_readers_line(): void
    {
        foreach ([
            AccessResult::agreementsMissing([self::agreement(str_repeat('A long title ', 20))]), AccessResult::ageLimit(true, null),
            AccessResult::ageLimit(false, null), AccessResult::ageLimit(false, 999), AccessResult::guardianRequired(true), AccessResult::guardianRequired(false),
        ] as $answer) {
            foreach (self::lines($answer) as $line) {
                $this->assertLessThanOrEqual(AccessWords::LONGEST, mb_strlen($line), $line);
                $this->assertNotSame('', $line);
            }
        }
    }

    /**
     * Ask about the person by their badge.
     *
     * @param  Tool|Area|null  $place  Where.
     * @param  ?AreaChain  $chain  The place's chain, as the asker read it.
     * @param  bool  $inService  Whether the place is in service.
     */
    private function ask(Tool|Area|null $place, ?AreaChain $chain = null, bool $inService = true): AccessResult
    {
        return $this->decision->decide(new AccessQuestion($this->person, $this->at, $inService, null, AccessCredentialType::Badge, 1, $place, $chain ?? self::chainOf($place)));
    }

    /**
     * Ask about the person's session pass, row key 7.
     *
     * @param  Area  $place  Where.
     * @param  bool  $inService  Whether the place is in service.
     */
    private function pass(Area $place, bool $inService): AccessResult
    {
        return $this->decision->decide(new AccessQuestion($this->person, $this->at, $inService, null, AccessCredentialType::SessionPass, 7, $place, self::chainOf($place)));
    }

    /**
     * A place's chain as an asker reads it, where a test gives none: an area alone, and nothing for a tool,
     * which the decider reads as in no area, or no place.
     *
     * @param  Tool|Area|null  $place  The place.
     */
    private static function chainOf(Tool|Area|null $place): ?AreaChain
    {
        return $place instanceof Area ? new AreaChain([$place]) : null;
    }

    /**
     * An agreement not current in, of its own.
     *
     * @param  string  $title  Its title.
     */
    private static function agreement(string $title): AgreementNotCurrent
    {
        return new AgreementNotCurrent(PublicId::fromStream(random_bytes(...)), $title);
    }

    /**
     * Give every place lines in force for the three bands 0, 16 and 18.
     *
     * @param  AgeLine  $under16  The line from 0.
     * @param  AgeLine  $under18  The line from 16.
     * @param  AgeLine  $adult  The line from 18.
     */
    private function given(AgeLine $under16, AgeLine $under18, AgeLine $adult): void
    {
        $this->steps->ageLines->lines = [
            new AgeLineInForce(new AgeBand(0, 16), AgeLine::Alone, $under16, null),
            new AgeLineInForce(new AgeBand(16, 18), AgeLine::Alone, $under18, null),
            new AgeLineInForce(new AgeBand(18, null), AgeLine::Alone, $adult, null),
        ];
    }

    /**
     * The two lines of an answer, for a person of no name.
     *
     * @param  AccessResult  $answer  The answer.
     * @return list<string>
     */
    private static function lines(AccessResult $answer): array
    {
        $lines = AccessWords::of($answer, '');

        return [$lines->line1, $lines->line2];
    }

    /**
     * An area with a row key, inside another or at the top.
     *
     * @param  int  $key  Its row key.
     * @param  ?int  $parent  The area it is inside; null for the top.
     */
    private function area(int $key, ?int $parent): Area
    {
        $area = new Area;
        $area->id = $key;
        $area->parent_id = $parent;

        return $area;
    }

    /**
     * A tool with a row key, in an area or none.
     *
     * @param  int  $key  Its row key.
     * @param  ?int  $area  The area it is in; null for none.
     */
    private function tool(int $key, ?int $area): Tool
    {
        $tool = new Tool;
        $tool->id = $key;
        $tool->area_id = $area;

        return $tool;
    }

    /**
     * A certification with a row key.
     *
     * @param  int  $key  Its row key.
     */
    private function certification(int $key): Certification
    {
        $certification = new Certification;
        $certification->id = $key;
        $certification->name = 'Sample certification';

        return $certification;
    }
}
