<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Kit\NoPermission;
use App\Support\Kit\Pills;
use Tests\TestCase;

/**
 * The kit's line of pills (resources/views/components/pills-field.blade.php): a set chosen from many, each chosen thing
 * a pill that sends it, None while empty, a remove mark and an add control that are buttons of the form with script
 * off, a template of a pill for the script, and the panel its combobox opens in (`docs/reference/frontend.md`, Fields).
 */
final class KitPillsFieldTest extends TestCase
{
    public function test_each_chosen_thing_is_a_pill_that_sends_it_with_its_remove_mark_and_the_add_control_under_them(): void
    {
        $html = (string) $this->blade('<x-pills-field form="sample" field="categoryIds" name="categoryIds" label="Categories" hint="Up to eight." :chosen="$chosen" search="http://localhost/admin/picks/categories" add-label="+ Add a category" testid="samplePills" />', [
            'chosen' => [['id' => 'sewing', 'etag' => '"rd9da564a87cee493bd4eec1bf6dd04c8"', 'name' => 'Sewing'], ['id' => 'wood', 'etag' => '"ra9dd1ea9f004b51cfec60441f32674ae"', 'name' => 'Woodworking']],
        ]);

        $this->assertStringContainsString('<legend class="form-label">Categories</legend>', $html);
        $this->assertMatchesRegularExpression('#data-mh-pills="categoryIds"\s+aria-describedby="sample-categoryIds-hint"\s+data-testid="samplePills"#', $html);
        $this->assertMatchesRegularExpression('#data-mh-pills-none\s+hidden\s*>None</p>#', $html, 'None is hidden while there is a pill.');
        $list = substr($html, (int) strpos($html, 'data-mh-pills-list'), (int) strpos($html, '<template') - (int) strpos($html, 'data-mh-pills-list'));
        $this->assertSame(2, substr_count($list, 'data-testid="pill"'));
        $this->assertMatchesRegularExpression('#<li class="mh-chosen__pill" data-mh-pill="sewing" data-testid="pill">\s*<input type="hidden" name="categoryIds\[\]" value="sewing"\s*>\s*<input type="hidden" name="mhPillNames\[categoryIds\]\[sewing\]" value="Sewing" data-mh-pill-words\s*>\s*<span class="mh-chosen__name" data-mh-pill-name>Sewing</span>#', $list);
        $this->assertStringContainsString('name="mhPills" value="remove categoryIds sewing" formnovalidate data-mh-pill-remove aria-label="Remove Sewing">&times;</button>', $list);
        $this->assertStringContainsString('<template data-mh-pill-template="">', $html, 'The script copies a pill from the template.');
        $this->assertStringContainsString('name="categoryIds[]" value="'.Pills::ID.'"', $html);
        $this->assertStringContainsString('name="mhPills" value="add categoryIds categories" formnovalidate data-mh-pills-add aria-expanded="false" aria-controls="sample-categoryIds-panel" data-testid="samplePillsAdd">+ Add a category</button>', $html, 'With script off the add control opens the search page.');
        $this->assertMatchesRegularExpression('#<div class="mh-chosen__panel" id="sample-categoryIds-panel" data-mh-pills-panel hidden>\s*<div class="mh-combobox mh-combobox--many" id="sample-categoryIds-find" data-mh-combobox data-mh-combobox-source="http://localhost/admin/picks/categories" data-mh-combobox-fewest="1" data-mh-combobox-before="rows" data-mh-combobox-picks="many"\s*>.*role="combobox".*role="listbox"#s', $html, 'The panel is drawn hidden, the kit\'s combobox over the set\'s search, which shows the first things as it takes the focus.');
        $this->assertStringNotContainsString('<form method="get"', $html, 'The combobox holds no form, standing in the record\'s.');
        $this->assertMatchesRegularExpression('#<input type="search"[^>]* name=""#', $html, 'The box has no name, so it sends nothing.');
        $this->assertStringContainsString('name="'.Pills::SHAPES.'[categoryIds]"', $html);
        $this->assertMatchesRegularExpression('#<legend class="form-label">Categories</legend>\s*<div class="form-hint mb-2" id="sample-categoryIds-hint">Up to eight.</div>#', $html, 'The hint stands under the heading.');
    }

    public function test_the_lines_hint_stands_before_its_pills_and_its_add_control(): void
    {
        $html = (string) $this->blade('<x-pills-field form="sample" field="categoryIds" name="categoryIds" label="Categories" hint="Up to eight." :chosen="$chosen" search="http://localhost/admin/picks/categories" add-label="+ Add a category" />', [
            'chosen' => [['id' => 'sewing', 'etag' => '"rd9da564a87cee493bd4eec1bf6dd04c8"', 'name' => 'Sewing']],
        ]);

        $hint = strpos($html, 'id="sample-categoryIds-hint"');
        $this->assertIsInt($hint);
        $this->assertLessThan(strpos($html, 'data-mh-pills-list'), $hint, 'The hint precedes the pills.');
        $this->assertLessThan(strpos($html, 'data-mh-pills-add'), $hint, 'The hint precedes the add control.');
    }

    public function test_an_empty_line_reads_none_and_a_line_the_person_may_not_change_draws_its_pills_with_no_remove_mark_and_sends_nothing(): void
    {
        $empty = (string) $this->blade('<x-pills-field field="places" name="places" label="Places" search="http://localhost/admin/picks/places" add-label="+ Add" add-why-off="'.NoPermission::WORDS.'" />');
        $this->assertMatchesRegularExpression('#data-mh-pills-none\s*>None</p>#', $empty);
        $this->assertMatchesRegularExpression('#data-mh-pills-add aria-expanded="false" aria-controls="places-panel" disabled aria-describedby="places-addWhyOff"#', $empty, 'An add the person may not search is drawn disabled.');

        $locked = (string) $this->blade('<x-pills-field field="grants" name="grants" label="Grants" :chosen="[[\'id\' => \'laser\', \'name\' => \'Laser engraver\']]" search="http://localhost/admin/picks/certifications" add-label="+ Add a certification" no-permission />');
        $this->assertStringContainsString('<input type="hidden" name="grants[]" value="laser" disabled>', $locked);
        $this->assertStringNotContainsString('data-mh-pill-remove', $locked);
        $this->assertStringNotContainsString('<template', $locked);
        $this->assertStringContainsString(NoPermission::WORDS, $locked);
        $this->assertMatchesRegularExpression('#data-mh-pills-add[^>]* disabled#', $locked, 'The add control is drawn disabled, never left out.');
    }

    public function test_a_fixed_pill_is_sent_with_no_remove_mark_and_a_line_may_name_its_empty_words(): void
    {
        $html = (string) $this->blade('<x-pills-field field="lists" name="lists" label="Lists" :chosen="$chosen" search="http://localhost/admin/picks/mailing-lists" add-label="+ Add a mailing list" />', [
            'chosen' => [['id' => 'kept', 'etag' => '"r67383716a0781448b9a7cf280e46559d"', 'name' => 'Imported', 'fixed' => true], ['id' => 'own', 'etag' => '"r60f4bdeeb38df688960f3910f4934cb3"', 'name' => 'Makers']],
        ]);
        $this->assertMatchesRegularExpression('#data-mh-pill="kept" data-testid="pill">\s*<input type="hidden" name="lists\[\]" value="kept"\s*>#', $html, 'A fixed pill is sent.');
        $this->assertStringNotContainsString('aria-label="Remove Imported"', $html, 'A fixed pill has no remove mark.');
        $this->assertStringContainsString('aria-label="Remove Makers"', $html);

        $empty = (string) $this->blade('<x-pills-field field="areaIds" name="areaIds" label="Areas" none="Every area" search="http://localhost/admin/picks/areas" add-label="+ Add an area" />');
        $this->assertMatchesRegularExpression('#data-mh-pills-none\s*>Every area</p>#', $empty);
    }

    public function test_a_line_of_several_types_says_each_pills_type_and_sends_it_by_the_shape_of_its_type(): void
    {
        $html = (string) $this->blade('<x-pills-field field="access.places" name="accessPlaces" label="Places" :chosen="$chosen" :shapes="$shapes" search="http://localhost/admin/picks/places" add-label="+ Add" />', [
            'chosen' => [['id' => 'shop', 'etag' => '"r5edd81a0c7f736ce32ac8b621c097653"', 'name' => 'Wood shop', 'type' => 'Area'], ['id' => 'laser', 'etag' => '"rabf00de3b57ac85b640108880916b48c"', 'name' => 'Laser engraver', 'type' => 'Tool']],
            'shapes' => ['Area' => [['access[areaIds][]', Pills::ID]], 'Tool' => [['access[tools]['.Pills::ID.'][on]', '1']]],
        ]);

        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[areaIds\]\[\]" value="shop"\s*>.*<span class="mh-chosen__type">Area</span>#s', $html);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="access\[tools\]\[laser\]\[on\]" value="1"\s*>.*<span class="mh-chosen__type">Tool</span>#s', $html);
        $this->assertStringContainsString('<template data-mh-pill-template="Area">', $html);
        $this->assertStringContainsString('<template data-mh-pill-template="Tool">', $html);
    }

    public function test_a_press_with_script_off_removes_a_pill_or_adds_one_by_its_shape(): void
    {
        $shapes = json_encode(['Area' => [['access[areaIds][]', Pills::ID]], 'Tool' => [['access[tools]['.Pills::ID.'][on]', '1']]]);
        $typed = ['name' => 'Kept', 'access' => ['areaIds' => ['shop'], 'tools' => ['laser' => ['on' => '1']]], Pills::SHAPES => ['accessPlaces' => $shapes],
            Pills::NAMES => ['accessPlaces' => ['shop' => 'Wood shop', 'laser' => 'Laser engraver']], Pills::TYPES => ['accessPlaces' => ['shop' => 'Area', 'laser' => 'Tool']]];

        $this->assertSame(['act' => 'remove', 'line' => 'accessPlaces', 'of' => 'laser', 'within' => null], Pills::pressed('remove accessPlaces laser'));
        $this->assertSame(['act' => 'add', 'line' => 'accessPlaces', 'of' => 'places', 'within' => null], Pills::pressed('add accessPlaces places'));
        $this->assertSame(['act' => 'add', 'line' => 'instructorIds', 'of' => 'instructors', 'within' => 'program1'], Pills::pressed('add instructorIds instructors program1'), 'A search within one record names it.');
        $this->assertNull(Pills::pressed('add accessPlaces elsewhere'), 'Only a search the kit knows is opened.');
        $removed = Pills::removed($typed, 'accessPlaces', 'laser');
        $this->assertArrayNotHasKey('laser', $removed['access']['tools']);
        $this->assertSame(['shop' => 'Wood shop'], $removed[Pills::NAMES]['accessPlaces']);
        $added = Pills::added($typed, 'accessPlaces', 'door', 'Front door', 'Area');
        $this->assertSame(['shop', 'door'], $added['access']['areaIds']);
        $this->assertSame('Front door', $added[Pills::NAMES]['accessPlaces']['door']);
        $this->assertSame('Kept', $added['name'], 'What was typed is kept.');
    }
}
