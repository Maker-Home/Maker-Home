<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\PluginAction;
use App\Contracts\Capabilities\PluginActions;
use App\Contracts\Capabilities\PluginCell;
use App\Contracts\Capabilities\PluginColumn;
use App\Contracts\Capabilities\PluginField;
use App\Contracts\Capabilities\PluginForm;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginRow;
use App\Contracts\Capabilities\PluginTable;
use App\Contracts\Capabilities\PluginText;
use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Integrations\PluginCellType;
use App\Enums\Integrations\PluginSettingType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A section a plugin describes of its page keeps its limits by construction: one that breaks one is never
 * made (INT-6, INT-11).
 */
final class PluginPageLimitsTest extends TestCase
{
    /**
     * Each way a part of a page breaks a limit.
     *
     * @return array<string, array{0: \Closure(): object}>
     */
    public static function broken(): array
    {
        $column = new PluginColumn('note', 'Note', PluginCellType::Text);
        $action = new PluginAction('send', 'Send');
        $field = new PluginField('note', PluginSettingType::Text, 'Note');

        return [
            'a key that is not lowerCamelCase' => [static fn (): object => new PluginText('Not-a-key', 'Text.')],
            'a key of 41 characters' => [static fn (): object => new PluginText(str_repeat('a', 41), 'Text.')],
            'a title of 81 characters' => [static fn (): object => new PluginText('about', 'Text.', str_repeat('t', 81))],
            'a text of 5,001 characters' => [static fn (): object => new PluginText('about', str_repeat('t', 5001))],
            'an empty text' => [static fn (): object => new PluginText('about', ' ')],
            'a heading of 41 characters' => [static fn (): object => new PluginColumn('note', str_repeat('h', 41), PluginCellType::Text)],
            'a cell of 201 characters' => [static fn (): object => PluginCell::text(str_repeat('c', 201))],
            'a table of no column' => [static fn (): object => new PluginTable('rows', [], [])],
            'a table of 13 columns' => [static fn (): object => new PluginTable('rows', array_map(static fn (int $at): PluginColumn => new PluginColumn("c{$at}", 'C', PluginCellType::Text), range(1, 13)), [])],
            'a table of 2,001 rows' => [static fn (): object => new PluginTable('rows', [$column], array_fill(0, 2001, new PluginRow([])))],
            'two columns of one key' => [static fn (): object => new PluginTable('rows', [$column, $column], [])],
            'a cell of no column' => [static fn (): object => new PluginTable('rows', [$column], [new PluginRow(['other' => PluginCell::text('x')])])],
            'a cell of another type than its column' => [static fn (): object => new PluginTable('rows', [$column], [new PluginRow(['note' => PluginCell::number(1)])])],
            'an action label of 41 characters' => [static fn (): object => new PluginAction('send', str_repeat('l', 41))],
            'an action off with no reason' => [static fn (): object => new PluginAction('send', 'Send', enabled: false)],
            'an action on with a reason' => [static fn (): object => new PluginAction('send', 'Send', disabledReason: 'Why.')],
            'a reason of 201 characters' => [static fn (): object => new PluginAction('send', 'Send', enabled: false, disabledReason: str_repeat('r', 201))],
            'six actions' => [static fn (): object => new PluginActions('tools', array_map(static fn (int $at): PluginAction => new PluginAction("a{$at}", 'Act'), range(1, 6)))],
            'a form of 21 fields' => [static fn (): object => new PluginForm('invoice', array_map(static fn (int $at): PluginField => new PluginField("f{$at}", PluginSettingType::Text, 'F'), range(1, 21)), $action)],
            'two fields of one key' => [static fn (): object => new PluginForm('invoice', [$field, $field], $action)],
            'a form whose action opens a section' => [static fn (): object => new PluginForm('invoice', [$field], new PluginAction('send', 'Send', opens: 'other'))],
            'a description of 301 characters' => [static fn (): object => new PluginField('note', PluginSettingType::Text, 'Note', str_repeat('d', 301))],
            'a field of a choice map' => [static fn (): object => new PluginField('map', PluginSettingType::ChoiceMap, 'Map')],
            'a choice of no choices' => [static fn (): object => new PluginField('pick', PluginSettingType::Choice, 'Pick')],
            'choices of a field of text' => [static fn (): object => new PluginField('note', PluginSettingType::Text, 'Note', choices: [new SettingChoice('a', 'A')])],
            'a secret drawn with a value' => [static fn (): object => new PluginField('pin', PluginSettingType::Text, 'PIN', secret: true, value: '1234')],
            'a value of another type' => [static fn (): object => new PluginField('copies', PluginSettingType::Integer, 'Copies', value: 'two')],
            'a choice not among its own' => [static fn (): object => new PluginField('pick', PluginSettingType::Choice, 'Pick', choices: [new SettingChoice('a', 'A')], value: new SettingChoice('b', 'B'))],
        ];
    }

    /**
     * @param  \Closure(): object  $make  Makes the part.
     */
    #[DataProvider('broken')]
    public function test_a_part_of_a_page_that_breaks_a_limit_is_not_made(\Closure $make): void
    {
        $this->expectException(PluginNonsense::class);

        $make();
    }

    public function test_parts_at_their_limits_are_made(): void
    {
        $column = new PluginColumn('note', str_repeat('h', 40), PluginCellType::Text);
        $table = new PluginTable(str_repeat('k', 40), [$column], array_fill(0, 2000, new PluginRow(['note' => PluginCell::text(str_repeat('c', 200))])), title: str_repeat('t', 80));
        $text = new PluginText('about', str_repeat('t', 5000));
        $form = new PluginForm('invoice', array_map(static fn (int $at): PluginField => new PluginField("f{$at}", PluginSettingType::Text, 'F'), range(1, 20)), new PluginAction('send', str_repeat('l', 40)));

        $this->assertCount(2000, $table->rows);
        $this->assertSame(5000, mb_strlen($text->text));
        $this->assertCount(20, $form->fields);
    }
}
