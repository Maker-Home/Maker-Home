<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Certifications\CertificationState;
use App\Enums\Hardware\HardwareLocationType;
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
use App\Support\Access\AccessWords;
use App\Support\Access\AgeLineInForce;
use App\Support\Access\PlaceCertifications;
use App\Support\Access\RegistrationAccess;
use App\Support\Access\RuleVerdict;
use App\Support\Areas\AreaChain;
use App\Support\People\AgeBand;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\TimeSpan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStatuses;
use Tests\Support\Access\ScriptedStepsFiveAndSix;

/**
 * The decider's step 8, the rules plugins add (docs/design.md ACC-2, ACC-3, INT-10, P5), with a scripted
 * set of rules: none asks nothing and changes nothing; an allow and no opinion change neither an answer
 * that allowed nor one that refused; a denial refuses an answer that allowed, its plugin and code kept, and
 * never lets in one refused at any earlier step, a session pass's among them; a failure refuses with its own
 * reason and no code; each rule's reason comes in the rules' order after every earlier reason; no rule is
 * asked where the answer ended before it; the request holds public ids alone, the moment in UTC; and each
 * reason has its two lines.
 */
final class RuleDecisionTest extends TestCase
{
    /** The row key of the session pass asked about. */
    private const int PASS = 7;

    private \DateTimeImmutable $at;

    private ScriptedStatuses $statuses;

    private ScriptedAccessRegistrations $registrations;

    private ScriptedAccessCertifications $certifications;

    private ScriptedStepsFiveAndSix $steps;

    private AccessDecision $decision;

    private Person $person;

    private Area $building;

    private Area $room;

    private Tool $lathe;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->fresh();
    }

    /**
     * Everything passing, and no rule.
     */
    private function fresh(): void
    {
        $this->at = new \DateTimeImmutable('@2000000000');
        $this->statuses = new ScriptedStatuses;
        $this->statuses->standing = MembershipStatus::Good;
        $this->registrations = new ScriptedAccessRegistrations;
        $this->certifications = new ScriptedAccessCertifications;
        $this->steps = new ScriptedStepsFiveAndSix;
        $this->decision = new AccessDecision($this->statuses, $this->registrations, new ScriptedAccessDoors, $this->certifications, ...$this->steps->parts());
        $this->person = new Person;
        $this->person->id = 1;
        $this->person->public_id = 'personPublicId';
        $this->building = $this->area(1, null, 'buildingPublicId');
        $this->room = $this->area(2, 1, 'roomPublicId');
        $this->lathe = new Tool;
        $this->lathe->id = 11;
        $this->lathe->area_id = 2;
        $this->lathe->public_id = 'lathePublicId';
    }

    public function test_with_no_rule_nothing_is_asked_and_the_answer_is_as_before(): void
    {
        $result = $this->badge();

        $this->assertTrue($result->allowed);
        $this->assertSame([], $result->ruleRefusals);
        $this->assertSame([], $this->steps->rules->asked, 'No request is built where no rule may be asked.');
    }

    public function test_an_allow_and_no_opinion_change_neither_an_answer_that_allowed_nor_one_that_refused(): void
    {
        $this->steps->rules->respond('First', AccessRuleVerdict::allow());
        $this->steps->rules->respond('Second', AccessRuleVerdict::noOpinion());

        $allowed = $this->badge();
        $this->statuses->standing = MembershipStatus::Lapsed;
        $refused = $this->badge();

        $this->assertSame([true, [], null, []], [$allowed->allowed, $allowed->reasons, $allowed->notice, $allowed->ruleRefusals]);
        $this->assertSame([false, [AccessReason::MembershipLapsed], []], [$refused->allowed, $refused->reasons, $refused->ruleRefusals]);
        $this->assertCount(2, $this->steps->rules->asked, 'Asked at each.');
    }

    public function test_an_allow_keeps_what_an_answer_that_allowed_also_tells(): void
    {
        $this->steps->rules->respond('First', AccessRuleVerdict::allow());
        $this->statuses->standing = MembershipStatus::Grace;

        $this->assertSame(AccessNotice::PaymentOverdue, $this->badge()->notice);
    }

    public function test_a_denial_refuses_an_answer_that_allowed_with_its_plugin_and_code_and_tells_nothing_more(): void
    {
        $this->steps->rules->respond('Counting', AccessRuleVerdict::deny('tooManyToday', 'Three entries today already.'));
        $this->statuses->standing = MembershipStatus::Grace;

        $result = $this->badge();

        $this->assertSame([false, [AccessReason::RuleDenied], null], [$result->allowed, $result->reasons, $result->notice]);
        $this->assertCount(1, $result->ruleRefusals);
        $this->assertSame(['Counting', 'tooManyToday', 'Three entries today already.'], [$result->ruleRefusals[0]->plugin, $result->ruleRefusals[0]->code(), $result->ruleRefusals[0]->words()]);
        $this->assertSame($result->ruleRefusals[0], $result->firstRuleRefusal());
        $this->assertSame(['Not allowed now', 'Ask an admin'], self::lines($result));
    }

    public function test_a_denial_takes_away_the_notice_of_a_certification_due_and_of_agreements_not_asked(): void
    {
        $this->steps->rules->respond('Counting', AccessRuleVerdict::deny('tooManyToday', 'Three entries today.'));
        $this->certifications->asked = new PlaceCertifications([$this->certification(5)], []);
        $this->certifications->statuses = [5 => CertificationState::DueForRenewal];

        $due = $this->badge();

        $this->assertSame([false, null, false], [$due->allowed, $due->notice, $due->agreementsNotAsked]);
    }

    public function test_a_failure_refuses_with_its_own_reason_and_no_code(): void
    {
        $this->steps->rules->respond('Broken', AccessRuleVerdict::failed('The access rule of the Broken plugin failed, so it counts as a denial.'));

        $result = $this->badge();

        $this->assertSame([false, [AccessReason::RuleFailed]], [$result->allowed, $result->reasons]);
        $this->assertSame(['Broken', null], [$result->ruleRefusals[0]->plugin, $result->ruleRefusals[0]->code()]);
        $this->assertSame(["Can't check now", 'Ask an admin'], self::lines($result));
    }

    public function test_each_rule_that_refuses_adds_its_reason_in_the_rules_order_and_one_that_allows_between_takes_nothing_away(): void
    {
        $this->steps->rules->respond('Alpha', AccessRuleVerdict::deny('first', 'The first refuses.'));
        $this->steps->rules->respond('Beta', AccessRuleVerdict::allow());
        $this->steps->rules->respond('Gamma', AccessRuleVerdict::failed('The access rule of the Gamma plugin failed, so it counts as a denial.'));

        $result = $this->badge();

        $this->assertSame([AccessReason::RuleDenied, AccessReason::RuleFailed], $result->reasons);
        $this->assertSame(['Alpha', 'Gamma'], array_map(static fn (RuleVerdict $refusal): string => $refusal->plugin, $result->ruleRefusals));
        $this->assertSame('Alpha', $result->firstRuleRefusal()?->plugin);
    }

    public function test_a_rule_never_lets_in_an_answer_refused_at_any_earlier_step(): void
    {
        $cases = [
            'out of service' => [fn (): AccessResult => $this->badge(inService: false), [AccessReason::OutOfService]],
            'in use' => [fn (): AccessResult => $this->badge(inUse: true), [AccessReason::InUse]],
            'no membership' => [function (): AccessResult {
                $this->statuses->standing = null;

                return $this->badge();
            }, [AccessReason::NoMembership]],
            'pending' => [function (): AccessResult {
                $this->statuses->standing = MembershipStatus::Pending;

                return $this->badge();
            }, [AccessReason::MembershipPending]],
            'agreements' => [function (): AccessResult {
                $this->steps->agreements->notCurrentInOne();

                return $this->badge();
            }, [AccessReason::AgreementMissing]],
            'age' => [function (): AccessResult {
                $this->linesInForce(AgeLine::NotAtAll);

                return $this->badge();
            }, [AccessReason::AgeLimit]],
            'certification' => [function (): AccessResult {
                $this->certifications->asked = new PlaceCertifications([$this->certification(5)], []);

                return $this->badge();
            }, [AccessReason::CertificationMissing]],
            'session pass not valid here' => [function (): AccessResult {
                $this->registrations->passes[self::PASS] = $this->registration([3]);

                return $this->pass($this->room);
            }, [AccessReason::PassNotValidHere]],
            'session pass and its agreements' => [function (): AccessResult {
                $this->registrations->passes[self::PASS] = $this->registration([2]);
                $this->steps->agreements->notCurrentInOne();

                return $this->pass($this->room);
            }, [AccessReason::AgreementMissing]],
        ];

        foreach ($cases as $case => [$ask, $before]) {
            $this->fresh();
            $this->steps->rules->respond('Lenient', AccessRuleVerdict::allow());
            $this->assertSame([false, $before], [$ask()->allowed, $ask()->reasons], "Allowed by a rule, {$case} still refuses with its own reasons alone.");

            $this->fresh();
            $this->steps->rules->respond('Lenient', AccessRuleVerdict::allow());
            $this->steps->rules->respond('Strict', AccessRuleVerdict::deny('closed', 'Closed.'));
            $result = $ask();
            $this->assertSame([false, [...$before, AccessReason::RuleDenied]], [$result->allowed, $result->reasons], "Denied by a rule, {$case} keeps its own reasons first.");
            $this->assertSame(['Strict'], array_map(static fn (RuleVerdict $refusal): string => $refusal->plugin, $result->ruleRefusals));
            $this->assertNotSame([], $this->steps->rules->asked, "The rules are asked after {$case}.");
        }
    }

    public function test_the_reasons_come_in_order_with_the_rules_last(): void
    {
        $this->statuses->standing = MembershipStatus::Lapsed;
        $this->steps->agreements->notCurrentInOne();
        $this->linesInForce(AgeLine::NotAtAll);
        $this->certifications->asked = new PlaceCertifications([$this->certification(5)], []);
        $this->steps->rules->respond('Alpha', AccessRuleVerdict::failed('The access rule of the Alpha plugin failed, so it counts as a denial.'));
        $this->steps->rules->respond('Beta', AccessRuleVerdict::deny('closed', 'Closed.'));

        $result = $this->badge(inService: false, inUse: true);

        $this->assertSame([
            AccessReason::OutOfService, AccessReason::InUse, AccessReason::MembershipLapsed, AccessReason::AgreementMissing,
            AccessReason::AgeLimit, AccessReason::CertificationMissing, AccessReason::RuleFailed, AccessReason::RuleDenied,
        ], $result->reasons);
        $this->assertCount(1, $result->shortfalls);
        $this->assertSame(['Out of service', 'Ask an admin'], self::lines($result), 'A reader shows the first.');
    }

    public function test_an_hour_and_a_pass_window_keep_when_the_place_opens_after_a_rule(): void
    {
        $this->steps->rules->respond('Strict', AccessRuleVerdict::deny('closed', 'Closed.'));
        $this->registrations->passes[self::PASS] = $this->registration([2]);

        $early = $this->pass($this->room, $this->at->modify('-1 hour'));

        $this->assertSame([AccessReason::PassNotValidNow, AccessReason::RuleDenied], $early->reasons);
        $this->assertEquals($this->at->modify('-15 minutes'), $early->opensAt);
    }

    public function test_no_rule_is_asked_where_the_answer_ended_before_it(): void
    {
        $this->steps->rules->respond('Strict', AccessRuleVerdict::deny('closed', 'Closed.'));
        $this->registrations->passes[self::PASS] = $this->registration([2]);
        $cases = [
            'unknown' => [new AccessQuestion(null, $this->at, true, null, AccessCredentialType::Badge, 1, $this->lathe), AccessReason::CredentialUnknown],
            'credential refused' => [new AccessQuestion($this->person, $this->at, true, AccessReason::BadgeReplayed, AccessCredentialType::Badge, 1, $this->lathe), AccessReason::BadgeReplayed],
            'pass out of service' => [new AccessQuestion($this->person, $this->at, false, null, AccessCredentialType::SessionPass, self::PASS, $this->room), AccessReason::OutOfService],
            'pass at a tool in use' => [new AccessQuestion($this->person, $this->at, true, null, AccessCredentialType::SessionPass, self::PASS, $this->lathe, inUse: true), AccessReason::InUse],
            'pass not found' => [new AccessQuestion($this->person, $this->at, true, null, AccessCredentialType::SessionPass, 99, $this->room), AccessReason::CredentialUnknown],
        ];

        foreach ($cases as $case => [$question, $reason]) {
            $this->assertSame([$reason], $this->decision->decide($question)->reasons, $case);
        }
        $this->statuses->standing = MembershipStatus::Suspended;
        $this->assertSame([AccessReason::Suspended], $this->badge()->reasons);
        $this->assertSame([AccessReason::Suspended], $this->pass($this->room)->reasons, 'A suspension ends a pass\'s answer too.');
        $this->assertSame([], $this->steps->rules->asked);
    }

    public function test_a_rule_is_asked_with_public_ids_alone_the_chain_nearest_first_and_the_moment_in_utc(): void
    {
        $this->steps->rules->respond('Reading', AccessRuleVerdict::noOpinion());
        $local = $this->at->setTimezone(new \DateTimeZone('Pacific/Honolulu'));

        $this->decision->decide(new AccessQuestion($this->person, $local, true, null, AccessCredentialType::Badge, 1, $this->lathe, new AreaChain([$this->room, $this->building])));
        $this->decision->decide(new AccessQuestion($this->person, $this->at, true, null, AccessCredentialType::AccessCard, 4, $this->room, new AreaChain([$this->room, $this->building])));
        $this->decision->decide(new AccessQuestion($this->person, $this->at, true, null, AccessCredentialType::Badge, 1));

        [$atTool, $atArea, $nowhere] = $this->steps->rules->asked;
        $this->assertSame(['personPublicId', HardwareLocationType::Tool, 'lathePublicId', ['roomPublicId', 'buildingPublicId'], AccessCredentialType::Badge], [$atTool->personId, $atTool->placeType, $atTool->placeId, $atTool->areaIds, $atTool->credentialType]);
        $this->assertSame([0, $this->at->getTimestamp()], [$atTool->at->getOffset(), $atTool->at->getTimestamp()]);
        $this->assertSame([HardwareLocationType::Area, 'roomPublicId', ['roomPublicId', 'buildingPublicId'], AccessCredentialType::AccessCard], [$atArea->placeType, $atArea->placeId, $atArea->areaIds, $atArea->credentialType]);
        $this->assertSame([null, null, []], [$nowhere->placeType, $nowhere->placeId, $nowhere->areaIds]);
    }

    public function test_an_answer_holds_a_rule_for_each_reason_of_a_rule_and_none_for_another(): void
    {
        $denied = new RuleVerdict('Strict', AccessRuleVerdict::deny('closed', 'Closed.'));

        $this->assertThrows(static fn (): AccessResult => new AccessResult(false, [AccessReason::RuleDenied], null), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessResult => new AccessResult(false, [AccessReason::Suspended], null, ruleRefusals: [$denied]), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessResult => new AccessResult(false, [AccessReason::RuleFailed], null, ruleRefusals: [$denied]), \InvalidArgumentException::class);
        $this->assertSame([$denied], (new AccessResult(false, [AccessReason::RuleDenied], null, ruleRefusals: [$denied]))->ruleRefusals);
        $this->assertNull(AccessResult::allowed()->firstRuleRefusal());
        $this->assertNull((new RuleVerdict('Lenient', AccessRuleVerdict::allow()))->reason());
        $this->assertNull((new RuleVerdict('Quiet', AccessRuleVerdict::noOpinion()))->reason());
    }

    /**
     * Ask about the person's badge at the lathe.
     *
     * @param  bool  $inService  Whether the lathe is in service.
     * @param  bool  $inUse  Whether it is in use.
     */
    private function badge(bool $inService = true, bool $inUse = false): AccessResult
    {
        return $this->decision->decide(new AccessQuestion($this->person, $this->at, $inService, null, AccessCredentialType::Badge, 1, $this->lathe, new AreaChain([$this->room, $this->building]), $inUse));
    }

    /**
     * Ask about the person's session pass at a place.
     *
     * @param  Tool|Area  $place  Where.
     * @param  ?\DateTimeImmutable  $at  When; the test's moment where none is given.
     */
    private function pass(Tool|Area $place, ?\DateTimeImmutable $at = null): AccessResult
    {
        return $this->decision->decide(new AccessQuestion($this->person, $at ?? $this->at, true, null, AccessCredentialType::SessionPass, self::PASS, $place, new AreaChain([$this->room, $this->building])));
    }

    /**
     * Give every place the one line for every band.
     *
     * @param  AgeLine  $line  The line.
     */
    private function linesInForce(AgeLine $line): void
    {
        $this->steps->ages->band = new AgeBand(18, null);
        $this->steps->ageLines->lines = [new AgeLineInForce(new AgeBand(18, null), AgeLine::Alone, $line, null)];
    }

    /**
     * A confirmed registration whose class names some areas, two hours long from the test's
     * moment and a quarter of an hour either side.
     *
     * @param  list<int>  $areas  The areas it names, by row key.
     */
    private function registration(array $areas): RegistrationAccess
    {
        return new RegistrationAccess(1, RegistrationState::Confirmed, false, false, true, new SessionAccess($areas, [], 900, 900, false), new TimeSpan($this->at, $this->at->modify('+2 hours')), [], null);
    }

    /**
     * An area with a row key and a public id.
     *
     * @param  int  $key  Its row key.
     * @param  ?int  $parent  The area it is inside; null for the top.
     * @param  string  $publicId  Its public id.
     */
    private function area(int $key, ?int $parent, string $publicId): Area
    {
        $area = new Area;
        $area->id = $key;
        $area->parent_id = $parent;
        $area->public_id = $publicId;

        return $area;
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
        $certification->name = 'A certification of the test';

        return $certification;
    }

    /**
     * The two lines of an answer, for a person of no name.
     *
     * @param  AccessResult  $result  The answer.
     * @return list<string>
     */
    private static function lines(AccessResult $result): array
    {
        $lines = AccessWords::of($result, '');

        return [$lines->line1, $lines->line2];
    }

    /**
     * Assert some work throws.
     *
     * @param  \Closure(): mixed  $work  The work.
     * @param  class-string<\Throwable>  $class  What it throws.
     */
    private function assertThrows(\Closure $work, string $class): void
    {
        try {
            $work();
        } catch (\Throwable $thrown) {
            $this->assertInstanceOf($class, $thrown);

            return;
        }
        $this->fail("Nothing was thrown, where {$class} was expected.");
    }
}
