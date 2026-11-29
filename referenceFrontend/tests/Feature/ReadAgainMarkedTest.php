<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * A page for a person does not redraw itself while it stands open (docs/codingStandards.md, Pages): a
 * part reads itself again (data-mh-read-again, public/assets/parts.js) only where it waits for one thing
 * to settle, and so names that thing in data-mh-read-again-for beside it, or where it is a screen of a
 * check-in tablet, a device left on, whose views are the folder hardware/tablet.
 *
 * Every other view is walked, comments removed, and the two marks may stand in it only as one pair, the
 * read-again mark followed at once by the wait's, in one of two forms, so that no condition, variable or
 * directive can draw the one without the other:
 *
 * - Written: `data-mh-read-again="…" data-mh-read-again-for="…"`, nothing but space between them, the
 *   two inside one `@if` where the wait is conditional.
 * - Bound on a component: `:data-mh-read-again="C ? … : null" :data-mh-read-again-for="C ? … : null"`,
 *   the same condition C in both, and no null in either value it draws.
 *
 * Any other appearance of "read-again" fails: one mark alone, one under a condition the other is not
 * under, the two under different conditions, or a mark held in a variable and echoed into a tag.
 */
#[Group('rules')]
final class ReadAgainMarkedTest extends TestCase
{
    /** The folder of the views that are a check-in tablet's screens, under the views' folder. */
    private const string TABLET_SCREENS = 'hardware/tablet/';

    /** The written pair: each value a quoted text, nothing but space between the two. */
    private const string WRITTEN = '/(?<![\w:-])data-mh-read-again="[^"]*"\s+data-mh-read-again-for="[^"]*"/';

    /** The bound pair: the same condition in both, and no null in either value drawn. */
    private const string BOUND = '/(?<![\w-]):data-mh-read-again="([^"?]+?) \? (?:(?!null)[^"])+? : null"\s+:data-mh-read-again-for="\1 \? (?:(?!null)[^"])+? : null"/';

    public function test_a_part_reads_itself_again_only_as_a_wait_for_one_thing_or_on_a_tablets_screen(): void
    {
        $found = [];
        $pairs = 0;
        foreach (ViewMarkup::views(resource_path('views')) as $view => $blade) {
            foreach (self::standing($view, $blade) as $line) {
                $found[] = "{$view}:{$line}";
            }
            $pairs += preg_match_all(self::WRITTEN, $blade) + preg_match_all(self::BOUND, $blade);
        }

        $this->assertGreaterThan(0, $pairs, 'The walk finds the waits.');
        $this->assertSame([], $found, 'A part that reads itself again names the one thing it waits for in data-mh-read-again-for beside it, in one of the two forms, or stands on a tablet\'s screen.');
    }

    public function test_the_check_finds_a_standing_read_and_passes_a_wait_and_a_tablets_screen(): void
    {
        $this->assertSame([], self::standing('portal/sample.blade.php', '<x-card part="charge" :data-mh-read-again="$waiting ? (string) $seconds : null" :data-mh-read-again-for="$waiting ? ($id ?? \'\') : null">'));
        $this->assertSame([], self::standing('admin/sample.blade.php', "<section id=\"result\" data-mh-part @if (\$waiting) data-mh-read-again=\"{{ \$seconds }}\"\n data-mh-read-again-for=\"{{ \$id }}\" @endif>"));
        $this->assertSame([], self::standing(self::TABLET_SCREENS.'sample.blade.php', '<div id="status" data-mh-part data-mh-read-again="30">'));
        $this->assertSame([], self::standing('admin/sample.blade.php', '<div id="list" data-mh-part>'));

        $this->assertSame([1], self::standing('admin/sample.blade.php', '<div id="list" data-mh-part data-mh-read-again="5">'));
        $this->assertSame([2], self::standing('admin/sample.blade.php', "<p>\n<x-card part=\"one\" :data-mh-read-again=\"\$on ? '5' : null\">"));
        $this->assertSame([1, 1], self::standing('admin/sample.blade.php', '<div data-mh-part data-mh-read-again="5" @if ($waiting) data-mh-read-again-for="{{ $id }}" @endif>'));
        $this->assertSame([1, 1], self::standing('admin/sample.blade.php', '<div data-mh-part @if ($waiting) data-mh-read-again="5" @endif data-mh-read-again-for="{{ $id }}">'));
        $this->assertSame([1, 1], self::standing('admin/sample.blade.php', '<x-card :data-mh-read-again="\'5\'" :data-mh-read-again-for="$waiting ? $id : null">'));
        $this->assertSame([1, 1], self::standing('admin/sample.blade.php', '<x-card :data-mh-read-again="$on ? \'5\' : null" :data-mh-read-again-for="$waiting ? $id : null">'));
        $this->assertSame([1, 1], self::standing('admin/sample.blade.php', '<x-card :data-mh-read-again="$on ? \'5\' : null" :data-mh-read-again-for="$on ? ($waiting ? $id : null) : null">'));
        $this->assertSame([1], self::standing('admin/sample.blade.php', "@php(\$marks = 'data-mh-read-again=\"5\"')\n<div {!! \$marks !!}>"));
        $this->assertSame([1], self::standing('admin/sample.blade.php', '<x-card :read-again="5">'));
    }

    /**
     * The lines of a view where "read-again" appears other than as one pair of the two forms; one line for
     * each appearance, and none for a tablet's screen.
     *
     * @param  string  $view  The view's path under the views' folder.
     * @param  string  $blade  The view's source, its comments removed.
     * @return list<int>
     */
    private static function standing(string $view, string $blade): array
    {
        if (str_starts_with($view, self::TABLET_SCREENS)) {
            return [];
        }
        $blank = static fn (array $pair): string => (string) preg_replace('/[^\n]/', ' ', $pair[0]);
        $rest = (string) preg_replace_callback(self::BOUND, $blank, (string) preg_replace_callback(self::WRITTEN, $blank, $blade));
        preg_match_all('/read-again/', $rest, $left, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $hit): int => substr_count(substr($rest, 0, $hit[1]), "\n") + 1, $left[0]);
    }
}
