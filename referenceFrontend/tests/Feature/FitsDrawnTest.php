<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ViewMarkup;
use Tests\TestCase;

/**
 * A part shown or enabled only while a choice of its form fits it is drawn by the server as it stands
 * (docs/codingStandards.md, Pages): through `<x-fits>`, or a kit component that takes the rule and the
 * current value, which writes the mark public/assets/formFits.js reads with `hidden` or `disabled` decided.
 * Every view is walked, its comments removed, and one that writes a mark of public/assets/formFits.js's
 * three, or the words of a disabled part, itself fails: the first state would then be the script's.
 *
 * It keeps no list of views left out: when it passes, every view follows the rule.
 *
 * It holds a rule over the whole code, so it is in the group rules, which `mh test rules` runs before every
 * change is landed.
 */
#[Group('rules')]
final class FitsDrawnTest extends TestCase
{
    /** The views that own the marks. */
    private const array OWNERS = ['components/fits.blade.php', 'components/fits/words.blade.php'];

    /** The marks only the owners write. */
    private const string MARKS = '/data-mh-(?:shown-when(?:-filled|-not-zero)?|enabled-when|disabled-words)\b/';

    public function test_no_view_writes_a_mark_of_a_fitting_part_itself(): void
    {
        $this->assertSame([], $this->written(ViewMarkup::views(resource_path('views'))), 'Draw each of these with <x-fits>, or the kit component\'s `shownWhen` and `current`, so the server decides how it stands.');
    }

    public function test_the_check_finds_a_mark_written_by_hand_and_passes_the_component(): void
    {
        $found = $this->written([
            'byHand.blade.php' => ViewMarkup::withoutComments(<<<'BLADE'
                {{-- <div data-mh-shown-when="type:a"> is a comment --}}
                <div data-mh-shown-when="type:area">Rooms</div>
                <x-button :data-mh-shown-when="$rule">Save</x-button>
                BLADE),
            'filled.blade.php' => '<fieldset data-mh-enabled-when="donation:0"><p data-mh-disabled-words hidden>No.</p></fieldset>',
            'component.blade.php' => '<x-fits when="type:area" :current="$type">Rooms</x-fits><x-button shown-when="range:all" :current="$range">Save</x-button>',
            'components/fits.blade.php' => '<div data-mh-shown-when="x:y"></div>',
        ]);

        $this->assertSame(['byHand.blade.php: line 2', 'byHand.blade.php: line 3', 'filled.blade.php: line 1'], $found);
    }

    /**
     * Each view, by its first line, that writes a mark itself and is not an owner.
     *
     * @param  array<string, string>  $views  The views, by path, comments removed.
     * @return list<string>
     */
    private function written(array $views): array
    {
        $found = [];
        foreach ($views as $path => $blade) {
            if (in_array($path, self::OWNERS, true)) {
                continue;
            }
            foreach (explode("\n", $blade) as $number => $line) {
                if (preg_match(self::MARKS, $line) === 1) {
                    $found[] = $path.': line '.($number + 1);
                }
            }
        }

        return $found;
    }
}
