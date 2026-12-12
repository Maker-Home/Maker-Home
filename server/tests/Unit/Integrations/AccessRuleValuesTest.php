<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Contracts\Capabilities\PluginNonsense;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Integrations\AccessRuleDecision;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The access rule contract's values (docs/design.md INT-10, INT-11): a verdict allows, denies with a code
 * of its form and short words of printable characters, or has no opinion, and a denial that breaks the form is nonsense the guard
 * records; only the rules' caller says a rule failed. A request names a place by its type and id together
 * and its moment in UTC.
 */
final class AccessRuleValuesTest extends TestCase
{
    public function test_each_verdict_says_what_it_answered(): void
    {
        $denied = AccessRuleVerdict::deny('twoPeopleNeeded', 'Nobody else is at the tool.');

        $this->assertSame([AccessRuleDecision::Allow, null, null], [AccessRuleVerdict::allow()->outcome, AccessRuleVerdict::allow()->code, AccessRuleVerdict::allow()->words]);
        $this->assertSame([AccessRuleDecision::NoOpinion, null, null], [AccessRuleVerdict::noOpinion()->outcome, AccessRuleVerdict::noOpinion()->code, AccessRuleVerdict::noOpinion()->words]);
        $this->assertSame([AccessRuleDecision::Deny, 'twoPeopleNeeded', 'Nobody else is at the tool.'], [$denied->outcome, $denied->code, $denied->words]);
        $this->assertFalse($denied->isFailed());
        $failed = AccessRuleVerdict::failed('The rule of a sample plugin failed.');
        $this->assertTrue($failed->isFailed());
        $this->assertSame([AccessRuleDecision::Failed, null], [$failed->outcome, $failed->code]);
    }

    public function test_a_denial_takes_a_code_of_one_to_sixty_four_letters_and_digits_and_words_of_two_hundred(): void
    {
        $this->assertSame('a', AccessRuleVerdict::deny('a', '')->code);
        $this->assertSame('Z'.str_repeat('9', 63), AccessRuleVerdict::deny('Z'.str_repeat('9', 63), 'x')->code);
        $this->assertSame(AccessRuleVerdict::WORDS_MAX_LENGTH, mb_strlen((string) AccessRuleVerdict::deny('code', str_repeat('é', AccessRuleVerdict::WORDS_MAX_LENGTH))->words));
    }

    /**
     * Denials that break the form.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function malformed(): array
    {
        return [
            'an empty code' => ['', 'Why.'],
            'a code that starts with a digit' => ['2people', 'Why.'],
            'a code with a space' => ['two people', 'Why.'],
            'a code with a dash' => ['two-people', 'Why.'],
            'a code of sixty-five' => ['a'.str_repeat('b', 64), 'Why.'],
            'a code with a new line at its end' => ["twoPeople\n", 'Why.'],
            'words of two hundred and one' => ['twoPeople', str_repeat('x', AccessRuleVerdict::WORDS_MAX_LENGTH + 1)],
            'words with a line break' => ['twoPeople', "Two are needed.\nAsk at the desk."],
            'words with a tab' => ['twoPeople', "Two\tare needed."],
            'words with a control character' => ['twoPeople', "Two are needed.\x1b[2J"],
            'words with a line separator' => ['twoPeople', "Two are needed.\u{2028}Ask at the desk."],
            'words that are not text' => ['twoPeople', "Two are needed \xff."],
        ];
    }

    #[DataProvider('malformed')]
    public function test_a_denial_that_breaks_the_form_is_nonsense(string $code, string $words): void
    {
        $this->expectException(PluginNonsense::class);

        AccessRuleVerdict::deny($code, $words);
    }

    public function test_a_request_names_its_place_by_type_and_id_together_and_its_moment_in_utc(): void
    {
        $at = new \DateTimeImmutable('@1800000000');

        $atTool = new AccessRuleRequest('person', HardwareLocationType::Tool, 'tool', ['room', 'building'], $at, AccessCredentialType::Badge);
        $nowhere = new AccessRuleRequest('person', null, null, [], $at, null);

        $this->assertSame([HardwareLocationType::Tool, 'tool', ['room', 'building']], [$atTool->placeType, $atTool->placeId, $atTool->areaIds]);
        $this->assertNull($nowhere->placeType);
        foreach ([
            static fn (): AccessRuleRequest => new AccessRuleRequest('person', HardwareLocationType::Area, null, [], $at, null),
            static fn (): AccessRuleRequest => new AccessRuleRequest('person', null, 'area', [], $at, null),
            static fn (): AccessRuleRequest => new AccessRuleRequest('person', null, null, [], $at->setTimezone(new \DateTimeZone('America/New_York')), null),
        ] as $make) {
            try {
                $make();
                $this->fail('A request that breaks its rules is refused.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
