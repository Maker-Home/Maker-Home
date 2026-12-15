<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The kit's part that stands only while a choice of its form fits it (`<x-fits>`, App\Support\Kit\Fits):
 * the server writes its first state from the choice's current value, by the rule public/assets/formFits.js
 * keeps after, with the mark the script reads.
 */
final class KitFitsTest extends TestCase
{
    public function test_a_part_is_shown_while_none_is_chosen_or_the_one_chosen_is_listed_and_hidden_otherwise(): void
    {
        $none = trim((string) $this->blade('<x-fits when="place[type]:area online" :current="null">Rooms</x-fits>'));
        $listed = trim((string) $this->blade('<x-fits when="place[type]:area online" current="online">Rooms</x-fits>'));
        $unlisted = trim((string) $this->blade('<x-fits when="place[type]:area online" current="elsewhere">Rooms</x-fits>'));

        $this->assertSame('<div data-mh-shown-when="place[type]:area online">Rooms</div>', $none);
        $this->assertSame('<div data-mh-shown-when="place[type]:area online">Rooms</div>', $listed);
        $this->assertSame('<div data-mh-shown-when="place[type]:area online" hidden>Rooms</div>', $unlisted);
    }

    public function test_a_check_box_unticked_is_chosen_with_no_value(): void
    {
        $unticked = trim((string) $this->blade('<x-fits when="signAgain:1" current="">Days</x-fits>'));
        $ticked = trim((string) $this->blade('<x-fits when="signAgain:1" :current="true">Days</x-fits>'));
        $emptyListed = trim((string) $this->blade('<x-fits when="appliesByItself:" :current="false">Uses</x-fits>'));

        $this->assertStringContainsString(' hidden>', $unticked);
        $this->assertStringNotContainsString('hidden', $ticked);
        $this->assertStringNotContainsString('hidden', $emptyListed);
    }

    public function test_several_check_boxes_fit_while_any_listed_value_is_ticked(): void
    {
        $one = trim((string) $this->blade('<x-fits when="renewalMethods[]:program refresherProgram" :current="[\'retest\', \'program\']">Days</x-fits>'));
        $other = trim((string) $this->blade('<x-fits when="renewalMethods[]:program refresherProgram" :current="[\'retest\']">Days</x-fits>'));
        $empty = trim((string) $this->blade('<x-fits when="renewalMethods[]:program refresherProgram" :current="[]">Days</x-fits>'));

        $this->assertStringNotContainsString('hidden', $one);
        $this->assertStringContainsString(' hidden>', $other);
        $this->assertStringContainsString(' hidden>', $empty);
    }

    public function test_a_part_shown_while_filled_is_hidden_while_the_field_is_empty_spaces_aside(): void
    {
        $empty = trim((string) $this->blade('<x-fits filled="validityDays" current="  ">Renewal</x-fits>'));
        $none = trim((string) $this->blade('<x-fits filled="validityDays" :current="null">Renewal</x-fits>'));
        $held = trim((string) $this->blade('<x-fits filled="validityDays" current="365">Renewal</x-fits>'));

        $this->assertSame('<div data-mh-shown-when-filled="validityDays" hidden>Renewal</div>', $empty);
        $this->assertSame('<div data-mh-shown-when-filled="validityDays" hidden>Renewal</div>', $none);
        $this->assertSame('<div data-mh-shown-when-filled="validityDays">Renewal</div>', $held);
    }

    public function test_a_part_enabled_when_is_disabled_with_its_words_shown_while_the_choice_does_not_fit(): void
    {
        $view = '<x-fits as="fieldset" enabled-when="donation:0" :current="$current"><x-fits.words class="form-hint">Not for a donation.</x-fits.words></x-fits>';
        $off = trim((string) $this->blade($view, ['current' => '1']));
        $on = trim((string) $this->blade($view, ['current' => '0']));
        $fixed = trim((string) $this->blade('<x-fits as="option" value="once" :disabled="true">Once</x-fits>'));

        $this->assertSame('<fieldset data-mh-enabled-when="donation:0" disabled><div class="form-hint" data-mh-disabled-words>Not for a donation.</div></fieldset>', $off);
        $this->assertSame('<fieldset data-mh-enabled-when="donation:0"><div class="form-hint" data-mh-disabled-words hidden>Not for a donation.</div></fieldset>', $on);
        $this->assertSame('<option value="once" disabled>Once</option>', $fixed);
    }

    public function test_the_attributes_given_are_written_on_the_element_named(): void
    {
        $html = trim((string) $this->blade('<x-fits as="section" class="mb-3" data-testid="repeatOn" aria-labelledby="on" when="frequency:weekly" current="monthly">On</x-fits>'));
        $bare = trim((string) $this->blade('<x-fits class="mb-3">Always</x-fits>'));

        $this->assertSame('<section class="mb-3" data-testid="repeatOn" aria-labelledby="on" data-mh-shown-when="frequency:weekly" hidden>On</section>', $html);
        $this->assertSame('<div class="mb-3">Always</div>', $bare);
    }

    public function test_a_button_takes_the_rule_and_writes_its_state_in_both_of_its_states(): void
    {
        $shown = (string) $this->blade('<x-button shown-when="range:all" current="all">Save</x-button>');
        $hidden = (string) $this->blade('<x-button shown-when="range:all" current="thisSession">Save</x-button>');
        $refused = (string) $this->blade('<x-button shown-when="range:all" current="thisSession" :when="false" testid="save">Save</x-button>');

        $this->assertStringContainsString('data-mh-shown-when="range:all">Save</button>', $shown);
        $this->assertStringContainsString('data-mh-shown-when="range:all" hidden>Save</button>', $hidden);
        $this->assertMatchesRegularExpression('/<button type="button"[^>]* disabled [^>]*data-mh-shown-when="range:all" hidden>/', $refused);
    }
}
