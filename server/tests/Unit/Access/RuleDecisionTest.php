<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Access\WaiverStatus;
use App\Enums\Certifications\CertificationState;
use App\Enums\EventGround\AgeLine;
use App\Enums\EventGround\RegistrationState;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Memberships\Standing;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessWords;
use App\Support\Access\AgeLineInForce;
use App\Support\Access\PlaceCertifications;
use App\Support\Access\RegistrationAccess;
use App\Support\Access\RuleVerdict;
use App\Support\Areas\AreaChain;
use App\Support\EventGround\EventAccess;
use App\Support\Events\MeetingSpan;
use App\Support\People\AgeBand;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStandings;
use Tests\Support\Access\ScriptedStepsFiveAndSix;

/**
 * The decider's step 8, the rules plugins add (docs/design.md ACC-2, ACC-3, INT-10, P5), with a scripted
 * set of rules: none asks nothing and changes nothing; an allow and no opinion change neither an answer
 * that allowed nor one that refused; a denial refuses an answer that allowed, its plugin and code kept, and
 * never lets in one refused at any earlier step, a class pass's among them; a failure refuses with its own
 * reason and no code; each rule's reason comes in the rules' order after every earlier reason; no rule is
 * asked where the answer ended before it; the request holds public ids alone, the moment in UTC; and each
 * reason has its two lines.
 */
final class RuleDecisionTest extends TestCase
{
    /** The row key of the class pass asked about. */
    private const int PASS = 7;

    private \DateTimeImmutable $at;

    private ScriptedStandings $standings;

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
        $this->standings = new ScriptedStandings;
        $this->standings->standing = Standing::Good;
        $this->registrations = new ScriptedAccessRegistrations;
        $this->certifications = new ScriptedAccessCertifications;
        $this->steps = new ScriptedStepsFiveAndSix;
        $this->decision = new AccessDecision($this->standings, $this->registrations, new ScriptedAccessDoors, $this->certifications, ...$this->steps->parts());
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
        $answer = $this->badge();

        $this->assertTrue($answer->allowed);
        $this->assertSame([], $answer->ruleRefusals);
        $this->assertSame([], $this->steps->rules->asked, 'No request is built where no rule may be asked.');
    }

    public function test_an_allow_and_no_opinion_change_neither_an_answer_that_allowed_nor_one_that_refused(): void
    {
        $this->steps->rules->answer('First', AccessRuleVerdict::allow());
        $this->steps->rules->answer('Second', AccessRuleVerdict::noOpinion());

        $allowed = $this->badge();
        $this->standings->standing = Standing::Lapsed;
        $refused = $this->badge();

        $this->assertSame([true, [], null, []], [$allowed->allowed, $allowed->reasons, $allowed->notice, $allowed->ruleRefusals]);
        $this->assertSame([false, [AccessReason::MembershipLapsed], []], [$refused->allowed, $refused->reasons, $refused->ruleRefusals]);
        $this->assertCount(2, $this->steps->rules->asked, 'Asked at each.');
    }

    public function test_an_allow_keeps_what_an_answer_that_allowed_also_tells(): void
    {
        $this->steps->rules->answer('First', AccessRuleVerdict::allow());
        $this->standings->standing = Standing::Grace;

        $this->assertSame(AccessNotice::PaymentOverdue, $this->badge()->notice);
    }

    public function test_a_denial_refuses_an_answer_that_allowed_with_its_plugin_and_code_and_tells_nothing_more(): void
    {
        $this->steps->rules->answer('Counting', AccessRuleVerdict::deny('tooManyToday', 'Three entries today already.'));
        $this->standings->standing = Standing::Grace;

        $answer = $this->badge();

        $this->assertSame([false, [AccessReason::RuleDenied], null], [$answer->allowed, $answer->reasons, $answer->notice]);
        $this->assertCount(1, $answer->ruleRefusals);
        $this->assertSame(['Counting', 'tooManyToday', 'Three entries today already.'], [$answer->ruleRefusals[0]->plugin, $answer->ruleRefusals[0]->code(), $answer->ruleRefusals[0]->words()]);
        $this->assertSame($answer->ruleRefusals[0], $answer->firstRuleRefusal());
        $this->assertSame(['Not allowed now', 'Ask an admin'], self::lines($answer));
    }

    public function test_a_denial_takes_away_the_notice_of_a_certification_due_and_of_a_waiver_not_asked(): void
    {
        $this->steps->rules->answer('Counting', AccessRuleVerdict::deny('tooManyToday', 'Three entries today.'));
        $this->certifications->asked = new PlaceCertifications([$this->certification(5)], []);
        $this->certifications->standings = [5 => CertificationState::DueForRenewal];

        $due = $this->badge();

        $this->assertSame([false, null, false], [$due->allowed, $due->notice, $due->waiverNotAsked]);
    }

    public function test_a_failure_refuses_with_its_own_reason_and_no_code(): void
    {
        $this->steps->rules->answer('Broken', AccessRuleVerdict::failed('The access rule of the Broken plugin failed, so it counts as a denial.'));

        $answer = $this->badge();

        $this->assertSame([false, [AccessReason::RuleFailed]], [$answer->allowed, $answer->reasons]);
        $this->assertSame(['Broken', null], [$answer->ruleRefusals[0]->plugin, $answer->ruleRefusals[0]->code()]);
        $this->assertSame(["Can't check now", 'Ask an admin'], self::lines($answer));
    }

    public function test_each_rule_that_refuses_adds_its_reason_in_the_rules_order_and_one_that_allows_between_takes_nothing_away(): void
    {
        $this->steps->rules->answer('Alpha', AccessRuleVerdict::deny('first', 'The first refuses.'));
        $this->steps->rules->answer('Beta', AccessRuleVerdict::allow());
        $this->steps->rules->answer('Gamma', AccessRuleVerdict::failed('The access rule of the Gamma plugin failed, so it counts as a denial.'));

        $answer = $this->badge();

        $this->assertSame([AccessReason::RuleDenied, AccessReason::RuleFailed], $answer->reasons);
        $this->assertSame(['Alpha', 'Gamma'], array_map(static fn (RuleVerdict $refusal): string => $refusal->plugin, $answer->ruleRefusals));
        $this->assertSame('Alpha', $answer->firstRuleRefusal()?->plugin);
    }

    public function test_a_rule_never_lets_in_an_answer_refused_at_any_earlier_step(): void
    {
        $cases = [
            'out of service' => [fn (): AccessAnswer => $this->badge(inService: false), [AccessReason::OutOfService]],
            'in use' => [fn (): AccessAnswer => $this->badge(inUse: true), [AccessReason::InUse]],
            'no membership' => [function (): AccessAnswer {
                $this->standings->standing = null;

                return $this->badge();
            }, [AccessReason::NoMembership]],
            'pending' => [function (): AccessAnswer {
                $this->standings->standing = Standing::Pending;

                return $this->badge();
            }, [AccessReason::MembershipPending]],
            'waiver' => [function (): AccessAnswer {
                $this->steps->agreements->status = WaiverStatus::NotCurrent;

                return $this->badge();
            }, [AccessReason::AgreementMissing]],
            'age' => [function (): AccessAnswer {
                $this->linesInForce(AgeLine::NotAtAll);

                return $this->badge();
            }, [AccessReason::AgeLimit]],
            'certification' => [function (): AccessAnswer {
                $this->certifications->asked = new PlaceCertifications([$this->certification(5)], []);

                return $this->badge();
            }, [AccessReason::CertificationMissing]],
            'class pass not valid here' => [function (): AccessAnswer {
                $this->registrations->passes[self::PASS] = $this->registration([3]);

                return $this->pass($this->room);
            }, [AccessReason::PassNotValidHere]],
            'class pass and its waiver' => [function (): AccessAnswer {
                $this->registrations->passes[self::PASS] = $this->registration([2]);
                $this->steps->agreements->status = WaiverStatus::NotCurrent;

                return $this->pass($this->room);
            }, [AccessReason::AgreementMissing]],
        ];

        foreach ($cases as $case => [$ask, $before]) {
            $this->fresh();
            $this->steps->rules->answer('Lenient', AccessRuleVerdict::allow());
            $this->assertSame([false, $before], [$ask()->allowed, $ask()->reasons], "Allowed by a rule, {$case} still refuses with its own reasons alone.");

            $this->fresh();
            $this->steps->rules->answer('Lenient', AccessRuleVerdict::allow());
            $this->steps->rules->answer('Strict', AccessRuleVerdict::deny('closed', 'Closed.'));
            $answer = $ask();
            $this->assertSame([false, [...$before, AccessReason::RuleDenied]], [$answer->allowed, $answer->reasons], "Denied by a rule, {$case} keeps its own reasons first.");
            $this->assertSame(['Strict'], array_map(static fn (RuleVerdict $refusal): string => $refusal->plugin, $answer->ruleRefusals));
            $this->assertNotSame([], $this->steps->rules->asked, "The rules are asked after {$case}.");
        }
    }

    public function test_the_reasons_come_in_order_with_the_rules_last(): void
    {
        $this->standings->standing = Standing::Lapsed;
        $this->steps->agreements->status = WaiverStatus::NotCurrent;
        $this->linesInForce(AgeLine::NotAtAll);
        $this->certifications->asked = new PlaceCertifications([$this->certification(5)], []);
        $this->steps->rules->answer('Alpha', AccessRuleVerdict::failed('The access rule of the Alpha plugin failed, so it counts as a denial.'));
        $this->steps->rules->answer('Beta', AccessRuleVerdict::deny('closed', 'Closed.'));

        $answer = $this->badge(inService: false, inUse: true);

        $this->assertSame([
            AccessReason::OutOfService, AccessReason::InUse, AccessReason::MembershipLapsed, AccessReason::AgreementMissing,
            AccessReason::AgeLimit, AccessReason::CertificationMissing, AccessReason::RuleFailed, AccessReason::RuleDenied,
        ], $answer->reasons);
        $this->assertCount(1, $answer->shortfalls);
        $this->assertSame(['Out of service', 'Ask an admin'], self::lines($answer), 'A reader shows the first.');
    }

    public function test_an_hour_and_a_pass_window_keep_when_the_place_opens_after_a_rule(): void
    {
        $this->steps->rules->answer('Strict', AccessRuleVerdict::deny('closed', 'Closed.'));
        $this->registrations->passes[self::PASS] = $this->registration([2]);

        $early = $this->pass($this->room, $this->at->modify('-1 hour'));

        $this->assertSame([AccessReason::PassNotValidNow, AccessReason::RuleDenied], $early->reasons);
        $this->assertEquals($this->at->modify('-15 minutes'), $early->opensAt);
    }

    public function test_no_rule_is_asked_where_the_answer_ended_before_it(): void
    {
        $this->steps->rules->answer('Strict', AccessRuleVerdict::deny('closed', 'Closed.'));
        $this->registrations->passes[self::PASS] = $this->registration([2]);
        $cases = [
            'unknown' => [new AccessQuestion(null, $this->at, true, null, AccessCredentialType::Badge, 1, $this->lathe), AccessReason::CredentialUnknown],
            'credential refused' => [new AccessQuestion($this->person, $this->at, true, AccessReason::BadgeReplayed, AccessCredentialType::Badge, 1, $this->lathe), AccessReason::BadgeReplayed],
            'pass out of service' => [new AccessQuestion($this->person, $this->at, false, null, AccessCredentialType::ClassPass, self::PASS, $this->room), AccessReason::OutOfService],
            'pass at a tool in use' => [new AccessQuestion($this->person, $this->at, true, null, AccessCredentialType::ClassPass, self::PASS, $this->lathe, inUse: true), AccessReason::InUse],
            'pass not found' => [new AccessQuestion($this->person, $this->at, true, null, AccessCredentialType::ClassPass, 99, $this->room), AccessReason::CredentialUnknown],
        ];

        foreach ($cases as $case => [$question, $reason]) {
            $this->assertSame([$reason], $this->decision->decide($question)->reasons, $case);
        }
        $this->standings->standing = Standing::Suspended;
        $this->assertSame([AccessReason::Suspended], $this->badge()->reasons);
        $this->assertSame([AccessReason::Suspended], $this->pass($this->room)->reasons, 'A suspension ends a pass\'s answer too.');
        $this->assertSame([], $this->steps->rules->asked);
    }

    public function test_a_rule_is_asked_with_public_ids_alone_the_chain_nearest_first_and_the_moment_in_utc(): void
    {
        $this->steps->rules->answer('Reading', AccessRuleVerdict::noOpinion());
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

        $this->assertThrows(static fn (): AccessAnswer => new AccessAnswer(false, [AccessReason::RuleDenied], null), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessAnswer => new AccessAnswer(false, [AccessReason::Suspended], null, ruleRefusals: [$denied]), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessAnswer => new AccessAnswer(false, [AccessReason::RuleFailed], null, ruleRefusals: [$denied]), \InvalidArgumentException::class);
        $this->assertSame([$denied], (new AccessAnswer(false, [AccessReason::RuleDenied], null, ruleRefusals: [$denied]))->ruleRefusals);
        $this->assertNull(AccessAnswer::allowed()->firstRuleRefusal());
        $this->assertNull((new RuleVerdict('Lenient', AccessRuleVerdict::allow()))->reason());
        $this->assertNull((new RuleVerdict('Quiet', AccessRuleVerdict::noOpinion()))->reason());
    }

    /**
     * Ask about the person's badge at the lathe.
     *
     * @param  bool  $inService  Whether the lathe is in service.
     * @param  bool  $inUse  Whether it is in use.
     */
    private function badge(bool $inService = true, bool $inUse = false): AccessAnswer
    {
        return $this->decision->decide(new AccessQuestion($this->person, $this->at, $inService, null, AccessCredentialType::Badge, 1, $this->lathe, new AreaChain([$this->room, $this->building]), $inUse));
    }

    /**
     * Ask about the person's class pass at a place.
     *
     * @param  Tool|Area  $place  Where.
     * @param  ?\DateTimeImmutable  $at  When; the test's moment where none is given.
     */
    private function pass(Tool|Area $place, ?\DateTimeImmutable $at = null): AccessAnswer
    {
        return $this->decision->decide(new AccessQuestion($this->person, $at ?? $this->at, true, null, AccessCredentialType::ClassPass, self::PASS, $place, new AreaChain([$this->room, $this->building])));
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
     * A confirmed registration whose class names some areas, with one meeting of two hours at the test's
     * moment and a quarter of an hour either side.
     *
     * @param  list<int>  $areas  The areas it names, by row key.
     */
    private function registration(array $areas): RegistrationAccess
    {
        return new RegistrationAccess(1, RegistrationState::Confirmed, false, false, true, new EventAccess($areas, [], 900, 900, false), [new MeetingSpan($this->at, $this->at->modify('+2 hours'))]);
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
     * @param  AccessAnswer  $answer  The answer.
     * @return list<string>
     */
    private static function lines(AccessAnswer $answer): array
    {
        $lines = AccessWords::of($answer, '');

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
