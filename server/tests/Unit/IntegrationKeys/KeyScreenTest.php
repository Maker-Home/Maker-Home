<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Support\IntegrationKeys\KeyScreen;
use PHPUnit\Framework\TestCase;

/**
 * What a key is told to show while it waits (docs/design.md API-22, INT-14): the one check of its shape,
 * each fault by the field it is about, and a screen that cannot be made in another shape.
 */
final class KeyScreenTest extends TestCase
{
    public function test_nothing_set_and_a_layout_with_its_lines_have_no_fault(): void
    {
        $this->assertSame([], KeyScreen::faults('', []));
        $this->assertSame([], KeyScreen::faults('welcome', []));
        $this->assertSame([], KeyScreen::faults('welcome2', ['heading' => 'Welcome', 'link' => 'https://example.org/a?b=c', 'note' => 'Scan your code here: mhk_ is fine past the start']));
        $this->assertTrue(KeyScreen::none()->isNone());
        $this->assertFalse((new KeyScreen('plain', []))->isNone());
    }

    public function test_each_fault_is_given_by_the_field_it_is_about(): void
    {
        $faults = KeyScreen::faults('9lives', ['good' => 'Fine', 'bad' => 'a <b>', 'x-y' => 'Fine']);

        $this->assertSame(['layout', 'values.bad', 'values.x-y'], array_keys($faults));
        $this->assertSame(['values'], array_keys(KeyScreen::faults('', ['heading' => 'Welcome'])));
        $this->assertSame(['values'], array_keys(KeyScreen::faults('welcome', array_combine(array_map(static fn (int $n): string => 'line'.$n, range(1, 9)), array_fill(0, 9, 'Line')))));
    }

    public function test_a_line_is_refused_for_its_length_a_control_character_a_mark_and_the_start_of_a_secret(): void
    {
        foreach ([
            'empty' => '',
            'too long' => str_repeat('a', KeyScreen::VALUE_LENGTH + 1),
            'a line feed' => "a\nb",
            'a carriage return' => "a\rb",
            'a delete' => "a\x7Fb",
            'a control character of the second block' => "a\u{009B}b",
            'not text' => 7,
            'a list' => ['a'],
            'not valid text' => "a\xC3",
            'less than' => 'a < b',
            'greater than' => 'a > b',
            'a key' => 'mhk_Ab3dEf6hIj9K_rest',
            'a printed code in capitals' => 'MHC_rest',
            'a code after spaces' => '  mhc_rest',
        ] as $case => $value) {
            $this->assertSame(['values.heading'], array_keys(KeyScreen::faults('welcome', ['heading' => $value])), $case);
        }
        $this->assertSame([], KeyScreen::faults('welcome', ['heading' => str_repeat('é', KeyScreen::VALUE_LENGTH)]), 'Characters are counted, not bytes.');
    }

    public function test_a_screen_of_another_shape_cannot_be_made(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new KeyScreen('', ['heading' => 'Welcome']);
    }
}
