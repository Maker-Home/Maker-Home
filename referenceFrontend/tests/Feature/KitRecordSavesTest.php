<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A record's page whose form is saved in several ways (resources/views/components/record-head.blade.php,
 * `saves`): each Save of the head marked as Save is and sending the form by its form attribute with its
 * pair, shown for its choice, held back and let go together by the head's script, each drawn disabled with
 * the head's words where the person may change nothing; formFits.js reading a button's form by its form
 * attribute; the narrow screen's row of their own; and the kit's sample (/components/record/saves).
 */
final class KitRecordSavesTest extends TestCase
{
    /** The head of a form saved in three ways, as a page draws it. */
    private const string HEAD = <<<'BLADE'
        <x-record-head title="Spring" form="runForm" discard="/runs/spring" save-shown-when="range:thisOne" save-current="thisOne"
                       :saves="[['name' => 'range', 'value' => 'following', 'words' => 'Save 3 classes', 'shownWhen' => 'range:following', 'testid' => 'saveFollowing'], ['name' => 'range', 'value' => 'all', 'words' => 'Save 8 classes', 'shownWhen' => 'range:all', 'testid' => 'saveAll']]" :save-why-off="$off" />
        BLADE;

    public function test_each_save_is_marked_as_save_is_sends_the_form_with_its_pair_and_is_shown_for_its_choice(): void
    {
        $html = (string) $this->blade(self::HEAD, ['off' => null]);

        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary btn-sm" form="runForm" id="recordHeadSave" data-mh-record-save(="")? data-testid="save" data-mh-shown-when="range:thisOne">Save</button>#', $html, 'The head\'s own Save is shown for its choice, the one drawn.');
        $this->assertMatchesRegularExpression('#<div class="mh-record-head__saves" data-testid="recordSaves">\s*<button type="submit" class="btn btn-primary btn-sm" name="range" value="following" form="runForm" data-mh-record-save(="")? data-testid="saveFollowing" data-mh-shown-when="range:following" hidden>Save 3 classes</button>\s*<button type="submit" class="btn btn-primary btn-sm" name="range" value="all" form="runForm" data-mh-record-save(="")? data-testid="saveAll" data-mh-shown-when="range:all" hidden>Save 8 classes</button>\s*</div>#', $html);
        $this->assertSame(4, substr_count($html, 'data-mh-record-save'), 'Every Save is marked for the head\'s script, the twin for the keyboard among them.');
    }

    public function test_where_the_person_may_change_nothing_every_save_is_drawn_disabled_with_the_heads_words(): void
    {
        $html = (string) $this->blade(self::HEAD, ['off' => NoPermission::WORDS]);

        $this->assertStringNotContainsString('data-mh-record-save', $html);
        $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="saveFollowing">Save 3 classes<', $html);
        $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="saveAll">Save 8 classes<', $html);
    }

    public function test_a_head_saved_one_way_draws_no_row_of_saves_and_its_save_as_before(): void
    {
        $html = (string) $this->blade('<x-record-head title="Spring" form="codeForm" discard="/codes/spring" />');

        $this->assertStringNotContainsString('mh-record-head__saves', $html);
        $this->assertStringNotContainsString('data-mh-shown-when', $html);
    }

    public function test_the_scripts_switch_every_save_and_read_a_buttons_form_by_its_form_attribute(): void
    {
        $head = (string) file_get_contents(public_path('assets/recordHead.js'));
        $fits = (string) file_get_contents(public_path('assets/formFits.js'));
        $css = (string) file_get_contents(public_path('assets/app.css'));

        $this->assertStringContainsString("for (const save of head.querySelectorAll('[data-mh-record-save]')) {", $head, 'Every Save is held back and let go together.');
        $this->assertStringNotContainsString("head.querySelector('[data-mh-record-save]')", $head);
        $this->assertStringContainsString("const named = document.getElementById(element.getAttribute('form') || '');", $fits, 'An element in no form is read in the form it names.');
        $this->assertSame(4, substr_count($fits, 'const form = formOf(element);'), 'A choice, a field filled, a number not zero and a change are each read in that form.');
        $this->assertStringNotContainsString("element.closest('form');\n        const split", $fits);
        $this->assertStringContainsString('grid-template-areas: "steps actions" "saves saves" "title title";', $css, 'Below the small breakpoint the Saves stand in a row of their own.');
    }

    public function test_the_kits_sample_draws_a_save_for_each_choice_and_says_what_the_press_sent(): void
    {
        $this->app->instance(ApiTransport::class, (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization()));

        $html = (string) $this->get('/components/record/saves')->assertOk()->getContent();
        $sent = (string) $this->get('/components/record/saves?range=all&note=x')->assertOk()->getContent();

        $this->assertStringContainsString('<script src="/assets/formFits.js?v=', $html);
        $this->assertStringContainsString('<script src="/assets/recordHead.js?v=', $html);
        $this->assertStringContainsString('data-mh-record-form="sampleSeriesForm"', $html);
        $this->assertStringContainsString('data-testid="sampleSaveFollowing" data-mh-shown-when="range:following" hidden>Save 3 classes</button>', $html);
        $this->assertStringContainsString('data-testid="sampleSaveAll" data-mh-shown-when="range:all" hidden>Save 8 classes</button>', $html);
        $this->assertStringNotContainsString('data-testid="sampleSeriesSent"', $html);
        $this->assertStringContainsString('The last Save sent: All classes.', $sent);
        $this->assertStringContainsString('href="/components/record/saves"', (string) $this->get('/components/record')->assertOk()->getContent(), 'The record parts lead to it.');
    }
}
