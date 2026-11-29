<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessSettings;
use App\Support\Access\AccessUnlock;
use App\Support\Access\HandUnlock;
use App\Support\Access\UnlockQuestion;
use App\Support\Areas\AreaChain;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStandings;
use Tests\Support\Access\ScriptedStepsFiveAndSix;

/**
 * The one decider's second question (docs/design.md EVT-39, ACC-1, ACC-12, HW-9): an area is kept unlocked
 * from a window's opening, included, to the end of its time, not included, cut at the setting's limit;
 * spans that meet run as one; a mark on the area or above it, a demonstration, a draft and a canceled
 * event each keep it locked, and a private event unlocks it; only the area named counts, so a tool,
 * nowhere, another area and an area inside the one named are never unlocked; and the event named is the
 * one whose own span ends last, the lower row key on a tie.
 */
final class UnlockDecisionTest extends TestCase
{
    private const int DOOR = 7;

    private ScriptedStepsFiveAndSix $parts;

    private AccessDecision $decision;

    private \DateTimeImmutable $opens;

    private Area $door;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->parts = new ScriptedStepsFiveAndSix;
        $this->decision = new AccessDecision(new ScriptedStandings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...$this->parts->parts());
        $this->opens = new \DateTimeImmutable('@1000000');
        $this->door = $this->area(self::DOOR, null);
    }

    public function test_a_span_runs_from_its_opening_included_to_its_end_not_included(): void
    {
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 3600);
        $end = $this->opens->modify('+3600 seconds');

        $this->assertNull($this->at($this->opens->modify('-1 second')), 'A second before the window opens it is locked.');
        $this->assertEquals(new AccessUnlock($end, 40), $this->at($this->opens));
        $this->assertEquals(new AccessUnlock($end, 40), $this->at($end->modify('-1 second')));
        $this->assertNull($this->at($end), 'At its end it is locked.');
    }

    public function test_spans_that_meet_run_as_one_and_spans_apart_each_end_on_their_own(): void
    {
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 3600);
        $this->parts->unlocks->give(self::DOOR, 41, $this->opens->modify('+3600 seconds'), 1800);
        $this->parts->unlocks->give(self::DOOR, 42, $this->opens->modify('+7200 seconds'), 600);

        $this->assertEquals(new AccessUnlock($this->opens->modify('+5400 seconds'), 40), $this->at($this->opens->modify('+60 seconds')), 'The later end, naming the event whose own span holds the moment.');
        $this->assertEquals(new AccessUnlock($this->opens->modify('+5400 seconds'), 41), $this->at($this->opens->modify('+3600 seconds')));
        $this->assertNull($this->at($this->opens->modify('+5400 seconds')), 'Between two spans that do not meet it is locked.');
        $this->assertEquals(new AccessUnlock($this->opens->modify('+7800 seconds'), 42), $this->at($this->opens->modify('+7200 seconds')));
    }

    public function test_the_event_named_is_the_one_whose_own_span_ends_last_the_lower_key_on_a_tie(): void
    {
        $this->parts->unlocks->give(self::DOOR, 52, $this->opens, 3600);
        $this->parts->unlocks->give(self::DOOR, 50, $this->opens, 1800);
        $this->parts->unlocks->give(self::DOOR, 51, $this->opens->modify('+600 seconds'), 3000);

        $this->assertEquals(new AccessUnlock($this->opens->modify('+3600 seconds'), 51), $this->at($this->opens->modify('+700 seconds')), 'Two end together: the lower key.');
    }

    public function test_a_mark_on_the_area_or_on_an_area_above_keeps_it_locked(): void
    {
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 3600);
        $building = $this->area(3, null);
        $door = $this->area(self::DOOR, 3);
        $at = $this->opens->modify('+60 seconds');
        $this->assertNotNull($this->decision->unlocked(UnlockQuestion::atArea($door, new AreaChain([$door, $building]), $at, false)));

        $building->out_of_service_since = CarbonImmutable::createFromTimestamp(0);
        $this->assertNull($this->decision->unlocked(UnlockQuestion::atArea($door, new AreaChain([$door, $building]), $at, false)), 'A mark above.');
        $building->out_of_service_since = null;
        $door->out_of_service_since = CarbonImmutable::createFromTimestamp(0);
        $this->assertNull($this->decision->unlocked(UnlockQuestion::atArea($door, new AreaChain([$door, $building]), $at, false)), 'A mark on the area.');
    }

    public function test_a_demonstration_keeps_it_locked(): void
    {
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 3600);

        $this->assertNull($this->decision->unlocked(UnlockQuestion::atArea($this->door, new AreaChain([$this->door]), $this->opens, true)));
    }

    public function test_only_an_event_published_or_private_and_not_canceled_unlocks(): void
    {
        $cases = [
            'a draft' => [false, false, false, false],
            'published' => [true, false, false, true],
            'private' => [false, true, false, true],
            'canceled' => [true, false, true, false],
            'private and canceled' => [false, true, true, false],
        ];
        foreach ($cases as $case => [$published, $private, $canceled, $unlocked]) {
            $this->parts->unlocks->spans = [];
            $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 3600, $published, $private, $canceled);

            $this->assertSame($unlocked, $this->at($this->opens) !== null, $case);
        }
    }

    public function test_a_time_above_the_limit_is_cut_at_the_limit_as_it_stands_now(): void
    {
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS + 3600);
        $this->assertEquals($this->opens->modify('+'.AccessSettings::DEFAULT_DOOR_UNLOCK_MAX_SECONDS.' seconds'), $this->at($this->opens)?->until);

        $this->parts->settings->set(AccessSettings::DOOR_UNLOCK_MAX_SECONDS, 1800);
        $this->assertEquals($this->opens->modify('+1800 seconds'), $this->at($this->opens)?->until);
        $this->assertNull($this->at($this->opens->modify('+1800 seconds')), 'Past the lowered limit it is locked.');
    }

    public function test_only_the_place_named_counts_and_nowhere_is_never_unlocked_or_asked_about(): void
    {
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 3600);
        $inside = $this->area(8, self::DOOR);
        $beside = $this->area(9, null);
        $tool = new Tool;
        $tool->id = 11;
        $tool->area_id = self::DOOR;

        $this->assertSame([null, null], $this->decision->unlockedAmong([
            UnlockQuestion::atArea($inside, new AreaChain([$inside, $this->door]), $this->opens, false),
            UnlockQuestion::atArea($beside, new AreaChain([$beside]), $this->opens, false),
        ]));
        $this->assertSame([null], $this->decision->unlockedAmong([UnlockQuestion::atPlace($tool, new AreaChain([$this->door]), $this->opens, false)]), 'A tool in an unlocked area is not unlocked.');
        $before = count($this->parts->unlocks->asked);
        $this->assertSame([null], $this->decision->unlockedAmong([UnlockQuestion::atPlace(null, new AreaChain([]), $this->opens, false)]));
        $this->assertCount($before, $this->parts->unlocks->asked, 'Nothing is read for nowhere.');
    }

    public function test_every_question_of_one_moment_is_read_at_once(): void
    {
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 3600);
        $other = $this->area(9, null);

        $answers = $this->decision->unlockedAmong([
            UnlockQuestion::atArea($this->door, new AreaChain([$this->door]), $this->opens, false),
            UnlockQuestion::atArea($other, new AreaChain([$other]), $this->opens, false),
            UnlockQuestion::atArea($this->door, new AreaChain([$this->door]), $this->opens, true),
        ]);

        $this->assertSame([40, null, null], array_map(static fn (?AccessUnlock $unlock): ?int => $unlock?->eventKey, $answers));
        $this->assertSame([[[self::DOOR, 9], $this->opens]], $this->parts->unlocks->asked);
    }

    public function test_a_tool_is_unlocked_by_its_own_spans(): void
    {
        $tool = new Tool;
        $tool->id = self::DOOR;
        $tool->area_id = null;
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 600, atTool: true);

        $this->assertNull($this->at($this->opens), 'The tool\'s span keeps no area of the same row key unlocked.');
        $this->assertEquals(new AccessUnlock($this->opens->modify('+600 seconds'), 40), $this->decision->unlocked(UnlockQuestion::atPlace($tool, new AreaChain([]), $this->opens, false)));
    }

    public function test_an_admins_unlock_is_one_more_span_of_its_piece_and_names_who(): void
    {
        $hand = new HandUnlock($this->opens, $this->opens->modify('+1800 seconds'), 5, null);
        $at = fn (\DateTimeImmutable $moment, bool $inService = true, bool $inDemonstration = false): ?AccessUnlock => $this->decision->unlocked(new UnlockQuestion($this->door, $moment, $inService, $inDemonstration, $hand));

        $this->assertEquals(new AccessUnlock($this->opens->modify('+1800 seconds'), null, $hand), $at($this->opens));
        $this->assertNull($at($this->opens->modify('+1800 seconds')), 'At its end it is locked.');
        $this->assertNull($at($this->opens, inService: false), 'A mark keeps it locked.');
        $this->assertNull($at($this->opens, inDemonstration: true), 'A demonstration keeps it locked.');
        $this->assertNull($this->at($this->opens), 'Another piece at the same door is not unlocked by it.');
    }

    public function test_an_admins_unlock_and_an_event_join_and_the_one_that_ends_last_is_named(): void
    {
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 3600);
        $hand = new HandUnlock($this->opens->modify('+3000 seconds'), $this->opens->modify('+5400 seconds'), null, 9);
        $question = fn (\DateTimeImmutable $moment): ?AccessUnlock => $this->decision->unlocked(new UnlockQuestion($this->door, $moment, true, false, $hand));

        $this->assertEquals(new AccessUnlock($this->opens->modify('+5400 seconds'), 40), $question($this->opens), 'The event holds the moment, and the joined span runs to the admin\'s end.');
        $this->assertEquals(new AccessUnlock($this->opens->modify('+5400 seconds'), null, $hand), $question($this->opens->modify('+3000 seconds')), 'Where both hold, the one that ends last is named.');
        $even = new HandUnlock($this->opens, $this->opens->modify('+3600 seconds'), 5, null);
        $this->assertSame(40, $this->decision->unlocked(new UnlockQuestion($this->door, $this->opens, true, false, $even))?->eventKey, 'An event goes before an admin\'s unlock on a tie.');
    }

    public function test_the_changes_in_a_window_are_the_ends_of_the_joined_spans_inside_it(): void
    {
        $this->parts->unlocks->give(self::DOOR, 40, $this->opens, 60);
        $this->parts->unlocks->give(self::DOOR, 41, $this->opens->modify('+60 seconds'), 60);
        $this->parts->unlocks->give(self::DOOR, 42, $this->opens->modify('+30 seconds'), 60, canceled: true);
        $this->parts->unlocks->give(3, 43, $this->opens->modify('+90 seconds'), 600, atTool: true);
        $tool = new Tool;
        $tool->id = 4;
        $hand = new HandUnlock($this->opens->modify('-600 seconds'), $this->opens->modify('+100 seconds'), 5, null);

        $changes = $this->decision->changesBetween($this->opens, $this->opens->modify('+120 seconds'), [[$tool, $hand]]);

        $this->assertEquals([
            [self::DOOR, false, $this->opens],
            [3, true, $this->opens->modify('+90 seconds')],
            [4, true, $this->opens->modify('+100 seconds')],
        ], $changes, 'Two spans that meet change nothing where they meet, a canceled event changes nothing, and an end past the window is not in it.');
    }

    /**
     * The answer at the door, in service and in no demonstration, at a moment.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function at(\DateTimeImmutable $at): ?AccessUnlock
    {
        return $this->decision->unlocked(UnlockQuestion::atArea($this->door, new AreaChain([$this->door]), $at, false));
    }

    /**
     * An area with a row key, inside another or at the top, in service.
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
}
