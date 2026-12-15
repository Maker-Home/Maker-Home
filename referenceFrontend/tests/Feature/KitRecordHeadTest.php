<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Enums\Tone;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\DefaultButton;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The head of a record's page in sections (resources/views/components/record-head.blade.php) where the
 * page is no form: marked for its script with no form named, its one main act in Save's place, a word
 * beside a section's link, and the mark of its status in the status's colour; a picture, facts and buttons; the card's line under its
 * title; the head's row as a tab list and the record's aside in its two groups; and the kit's sample of
 * such a page (/components/record).
 */
final class KitRecordHeadTest extends TestCase
{
    public function test_a_head_with_no_form_is_marked_for_its_script_and_draws_its_main_act_where_save_stands(): void
    {
        $html = (string) $this->blade(<<<'BLADE'
            <x-record-head title="Spring" :sections="['summary' => 'Summary', 'claims' => 'Claims']" :flags="['claims' => 'Overdue', 'summary' => '']" tone="danger">
                <x-slot:line><x-status tone="danger">Ended</x-status></x-slot:line>
                <x-slot:actions><x-dropdown.item href="/codes/new" testid="duplicate">Duplicate</x-dropdown.item></x-slot:actions>
                <x-slot:act><x-button small variant="primary" href="/invoices/spring/payments/new" modal testid="recordPayment">Record a payment</x-button></x-slot:act>
            </x-record-head>
            BLADE);

        $this->assertStringStartsWith('<div class="mh-record-head" id="recordHead" data-mh-part data-mh-record-head    data-testid="recordHead">', $html, 'The head is found by its script though it names no form.');
        $this->assertStringNotContainsString('data-mh-record-form', $html);
        $this->assertStringNotContainsString('data-testid="save"', $html, 'A page that is no form has no Save.');
        $this->assertStringNotContainsString('data-mh-record-unsaved', $html);
        $this->assertMatchesRegularExpression('#data-testid="duplicate">Duplicate</a>.*</details>\s*<a class="btn btn-primary btn-sm" href="/invoices/spring/payments/new" data-mh-modal data-testid="recordPayment">Record a payment</a>\s*</div>#s', $html, 'Its main act stands last in the row, where Save stands, after More.');
        $this->assertStringContainsString('>Claims <span class="badge bg-danger-lt ms-1" data-testid="sectionFlag">Overdue</span><span class="mh-record-head__dot"', $html, 'A section\'s word is drawn beside its link as a tab\'s is.');
        $this->assertStringContainsString('>Summary<span class="mh-record-head__dot"', $html, 'A section with no word, or an empty one, draws none.');
        $this->assertStringContainsString('class="btn btn-link mh-record-head__mark mh-record-head__mark--danger"', $html, 'The mark of the status is drawn in the status\'s tone.');
    }

    public function test_a_picture_beside_the_title_facts_under_it_and_buttons_before_more_draw_and_none_given_draws_nothing(): void
    {
        $html = (string) $this->blade(<<<'BLADE'
            <x-record-head title="Sample Person">
                <x-slot:picture><span class="mh-form-photo mh-form-photo--none" aria-hidden="true"></span></x-slot:picture>
                <x-slot:facts><span>sample@example.org</span></x-slot:facts>
                <x-slot:buttons><x-button small href="/message" testid="message">Message</x-button></x-slot:buttons>
                <x-slot:actions><x-dropdown.item href="/merge" testid="merge">Merge</x-dropdown.item></x-slot:actions>
            </x-record-head>
            BLADE);
        $plain = (string) $this->blade('<x-record-head title="Spring"><x-slot:picture> </x-slot:picture><x-slot:facts></x-slot:facts><x-slot:buttons> </x-slot:buttons></x-record-head>');

        $this->assertMatchesRegularExpression('#<div class="mh-record-head__title">\s*<div class="mh-record-head__picture" data-testid="recordPicture"><span class="mh-form-photo mh-form-photo--none" aria-hidden="true"></span></div>\s*<div class="mh-record-head__who">\s*<h1 class="page-title">Sample Person</h1>\s*<div class="mh-record-head__facts small text-secondary" data-testid="recordFacts"><span>sample@example.org</span></div>\s*</div>\s*</div>#', $html, 'The picture stands at the left of the title, the facts under the name in small secondary type.');
        $this->assertMatchesRegularExpression('#<div class="mh-record-head__buttons" data-testid="recordButtons"><a [^>]*data-testid="message">Message</a></div>\s*<details[^>]*data-testid="more"#', $html, 'The buttons stand before More.');
        foreach (['recordPicture', 'mh-record-head__who', 'recordFacts', 'recordButtons'] as $none) {
            $this->assertStringNotContainsString($none, $plain, 'An empty slot draws nothing: '.$none);
        }
        $this->assertStringContainsString(".mh-record-head__actions .mh-record-head__discard,\n    .mh-record-head__buttons {\n        display: none;", (string) file_get_contents(public_path('assets/app.css')), 'Below the small breakpoint the buttons are not drawn, their lines in More standing for them.');
    }

    public function test_the_mark_of_the_status_follows_each_tone_and_is_neutral_where_none_is_given(): void
    {
        foreach (Tone::cases() as $tone) {
            $html = (string) $this->blade('<x-record-head title="Spring" :tone="$tone"><x-slot:line>Status</x-slot:line></x-record-head>', ['tone' => $tone]);
            $this->assertStringContainsString('mh-record-head__mark mh-record-head__mark--'.$tone->value.'"', $html, $tone->value);
        }
        $this->assertStringContainsString('mh-record-head__mark--neutral"', (string) $this->blade('<x-record-head title="Spring"><x-slot:line>Status</x-slot:line></x-record-head>'));
        $css = (string) file_get_contents(public_path('assets/app.css'));
        foreach (['success', 'warning', 'danger', 'info'] as $tone) {
            $this->assertStringContainsString(".btn.mh-record-head__mark--{$tone} {\n    --mh-record-mark: var(--tblr-{$tone});", $css, "The {$tone} mark has its colour.");
        }
    }

    public function test_a_head_over_a_form_names_its_form_beside_its_mark(): void
    {
        $html = (string) $this->blade('<x-record-head title="Spring" form="codeForm" discard="/codes/spring" />');

        $this->assertMatchesRegularExpression('#data-mh-part data-mh-record-head\s+data-mh-record-form="codeForm"#', $html);
        $this->assertStringContainsString('data-testid="save">Save</button>', $html);
    }

    public function test_save_has_a_twin_for_the_keyboard_before_more_that_sends_the_form_as_save_does_and_is_switched_with_it(): void
    {
        $head = '<x-record-head title="Spring" form="codeForm" discard="/codes/spring" :save-why-off="$off"><x-slot:actions><x-button :form="$form" formaction="/codes/spring/previews" name="preview" value="1" shows-only testid="preview">Preview</x-button></x-slot:actions></x-record-head>';
        $open = (string) $this->blade($head, ['off' => null, 'form' => 'codeForm']);
        $off = (string) $this->blade($head, ['off' => NoPermission::WORDS, 'form' => 'codeForm']);
        $twin = '<button type="submit" class="btn btn-outline-primary visually-hidden" form="codeForm" tabindex="-1" aria-hidden="true" data-mh-record-save data-mh-record-enter data-testid="saveOnEnter">Save</button>';

        $this->assertStringContainsString($twin, $open, 'The twin sends the form as Save does, its own pair and address none, not seen, out of the tab order and hidden from a screen reader.');
        $this->assertLessThan(strpos($open, 'data-testid="more"'), strpos($open, $twin), 'It stands before More.');
        $this->assertSame('saveOnEnter', DefaultButton::of($open, 'codeForm')?->getAttribute('data-testid'), 'Enter presses the twin and not a button of More that sends the form.');
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary visually-hidden" form="codeForm" tabindex="-1" aria-hidden="true" disabled data-mh-record-enter data-testid="saveOnEnter">Save</button>', $off, 'Where Save is drawn disabled, so is the twin, unmarked for the script as Save is.');
        $this->assertSame('saveOnEnter', DefaultButton::of($off, 'codeForm')?->getAttribute('data-testid'), 'A disabled default button: Enter sends nothing.');
        $this->assertStringContainsString('data-testid="saveOnEnter">Create</button>', (string) $this->blade('<x-record-head title="New code" form="codeForm" save="Create" />'), 'It carries Save\'s word.');
        $this->assertStringNotContainsString('saveOnEnter', (string) $this->blade('<x-record-head title="Spring"><x-slot:act><x-button small variant="primary" href="/pay" testid="pay">Pay</x-button></x-slot:act></x-record-head>'), 'A head with no Save draws no twin.');
        $script = (string) file_get_contents(public_path('assets/recordHead.js'));
        $this->assertStringContainsString("for (const save of head.querySelectorAll('[data-mh-record-save]')) {", $script, 'The one line that switches Save switches its twin.');
        $this->assertStringContainsString('form.requestSubmit(save);', $script, 'Its press is handed to Save itself.');
    }

    public function test_a_new_records_head_says_its_own_word_has_no_more_and_no_discard_and_its_button_can_be_pressed_from_the_start(): void
    {
        $html = (string) $this->blade('<x-record-head title="New program" form="programForm" save="Create" :steps="$steps" />', ['steps' => Steps::backAlone('/admin/programs', 'Programs')]);

        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary btn-sm" form="programForm" id="recordHeadSave" data-mh-record-save(="")? data-testid="save">Create</button>#', $html, 'Its word stands where Save stands, drawn to press.');
        $this->assertStringNotContainsString('data-testid="more"', $html);
        $this->assertStringNotContainsString('data-mh-record-discard', $html, 'Back is its way out.');
        $this->assertStringContainsString('disabled title="'.NoPermission::WORDS.'" data-testid="save">Create<', (string) $this->blade('<x-record-head title="New program" form="programForm" save="Create" :save-why-off="$off" />', ['off' => NoPermission::WORDS]), 'Without the permission its word is drawn disabled.');
        $script = (string) file_get_contents(public_path('assets/recordHead.js'));
        $this->assertStringContainsString("save.disabled = !any && head.querySelector('[data-mh-record-discard]') !== null;", $script, 'The script holds Save back until a field changes only where the head draws Discard.');
    }

    public function test_back_alone_says_where_it_leads_to_a_screen_reader_and_as_its_hover_text_and_draws_the_word_back(): void
    {
        $html = (string) $this->blade('<x-stepping :steps="$steps" />', ['steps' => Steps::backAlone('/admin/reportSchedules', 'Report schedules')]);

        $this->assertStringContainsString('<nav class="mh-steps" aria-label="Back to Report schedules" data-testid="stepping">', $html);
        $this->assertStringContainsString('<a class="btn btn-outline-primary" href="/admin/reportSchedules" title="Back to Report schedules" data-testid="back">', $html);
        $this->assertStringContainsString('<span class="mh-steps__word">Back</span></a>', $html);
        $this->assertStringNotContainsString('data-testid="previous"', $html);
    }

    public function test_a_card_draws_a_line_under_its_title_only_where_one_is_given(): void
    {
        $html = (string) $this->blade('<x-card title="Synced channel" id="syncs" subtitle="Two channels" flush>Body</x-card>');
        $plain = (string) $this->blade('<x-card title="Synced channel" id="syncs" plain subtitle="Two channels">Body</x-card>');
        $without = (string) $this->blade('<x-card title="Synced channel" id="syncs">Body</x-card>');

        $this->assertMatchesRegularExpression('#<div class="card-header">\s*<div>\s*<h2 class="card-title" id="syncs">Synced channel</h2>\s*<p class="card-subtitle mb-0">Two channels</p>\s*</div>#', $html);
        $this->assertMatchesRegularExpression('#<h2 class="mh-card__title" id="syncs">Synced channel</h2>\s*</div>\s*<p class="card-subtitle">Two channels</p>#', $plain);
        $this->assertStringNotContainsString('card-subtitle', $without);
    }

    public function test_a_section_whose_card_has_its_title_leaves_its_name_and_its_heading_to_the_card(): void
    {
        $one = (string) $this->blade(<<<'BLADE'
            <x-record-head title="Door reader" />
            <x-record-section id="details" title="Details"><x-card title="Details" id="fieldsTitle" :level="3">Body</x-card></x-record-section>
            BLADE);
        $other = (string) $this->blade(<<<'BLADE'
            <x-record-head title="Door reader" />
            <x-record-section id="details" title="Details"><x-card title="Summary" id="fieldsTitle" :level="3">Body</x-card></x-record-section>
            BLADE);
        $several = (string) $this->blade(<<<'BLADE'
            <x-record-head title="Door reader" :sections="['details' => 'Details', 'claims' => 'Claims']" />
            <x-record-section id="details" title="Details"><x-card title="Details" id="fieldsTitle" :level="3">Body</x-card></x-record-section>
            <x-record-section id="claims" title="Claims"><x-card title="Claims" id="claimsTitle" :level="3">Body</x-card></x-record-section>
            BLADE);

        $this->assertStringContainsString('<section class="card mh-card" aria-labelledby="fieldsTitle"', $one, 'The card is the landmark of that name.');
        $this->assertSame(1, substr_count($one, 'aria-labelledby="fieldsTitle"'), 'The section takes no name of its own, so no two landmarks are named alike.');
        $this->assertStringNotContainsString('mh-record-section__title', $one, 'One heading, the card\'s, not two.');
        $this->assertStringContainsString('<h2 class="mh-record-section__title" id="detailsTitle">Details</h2>', $other, 'A card of another title keeps the section\'s heading.');
        $this->assertStringContainsString('aria-labelledby="detailsTitle"', $other, 'And the section is named by it.');
        $this->assertStringNotContainsString('mh-record-section__title', $several, 'A page of several sections draws each tab\'s words once, as its card\'s title.');
        $this->assertStringContainsString('<section class="mh-record-section" id="details" data-mh-record-section', $several, 'Each section whose card has its title leaves the name to the card.');
        $this->assertStringContainsString('<section class="mh-record-section" id="claims" data-mh-record-section', $several);
    }

    public function test_the_kits_sample_is_a_records_page_in_sections_with_no_form_and_the_component_page_leads_to_it(): void
    {
        $this->app->instance(ApiTransport::class, (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization()));

        $html = (string) $this->get('/components/record')->assertOk()->getContent();

        $this->assertStringContainsString('<script src="/assets/recordHead.js?v=', $html);
        $this->assertStringContainsString('data-mh-record-head    data-testid="recordHead"', $html);
        $this->assertStringContainsString('data-testid="back"', $html, 'Its way back is the stepping\'s Back.');
        $this->assertStringContainsString('href="/components/modal" data-mh-modal data-mh-page data-testid="sampleRecordAct">Record a payment</a>', $html);
        $this->assertStringContainsString('data-testid="sampleRecordMerge">Merge', $html);
        $this->assertStringContainsString('<span class="badge bg-danger-lt ms-1" data-testid="sectionFlag">Overdue</span>', $html);
        $this->assertStringContainsString('mh-record-head__mark--success"', $html);
        $this->assertSame(2, substr_count($html, 'data-mh-record-section'));
        $this->assertMatchesRegularExpression('#data-testid="recordAside">\s*<div class="mh-record-aside__lead" data-testid="recordAsideLead">.*data-testid="sampleRecordLead".*<div class="mh-record-aside__rest" data-testid="recordAsideRest">.*data-testid="sampleRecordCustomer"#s', $html, 'The sample has an aside with a lead card.');
        $this->assertStringContainsString('<p class="card-subtitle mb-0">Members and nonmembers</p>', $html);
        $this->assertStringContainsString('href="http://localhost/components/record"', (string) $this->get('/components/pages')->assertOk()->getContent());
    }

    public function test_the_heads_row_is_a_tab_list_of_links_to_the_sections_the_first_selected(): void
    {
        $html = (string) $this->blade('<x-record-head title="Spring" :sections="[\'summary\' => \'Summary\', \'claims\' => \'Claims\']" />');

        $this->assertStringContainsString('<ul role="tablist">', $html);
        $this->assertStringContainsString('<li role="presentation"><a href="#summary" id="summaryTab" role="tab" aria-controls="summary" aria-selected="true" data-mh-record-link="summary">Summary', $html, 'Each tab is a link that jumps to its section with script off, the first selected.');
        $this->assertStringContainsString('<a href="#claims" id="claimsTab" role="tab" aria-controls="claims" aria-selected="false" data-mh-record-link="claims">Claims', $html);
        $script = (string) file_get_contents(public_path('assets/recordHead.js'));
        foreach (["panel.setAttribute('role', 'tabpanel');", "panel.setAttribute('aria-labelledby', tab.id);", 'window.history.replaceState(', 'ArrowRight:', 'Home: 0,', "document.addEventListener('invalid',"] as $line) {
            $this->assertStringContainsString($line, $script, 'The script shows one panel at a time, keeps the tab in the address, moves by the keys and opens the tab of a field at fault.');
        }
    }

    public function test_the_aside_writes_its_lead_cards_and_the_rest_in_two_groups(): void
    {
        $html = (string) $this->blade('<x-record-aside><x-slot:lead><p>Status</p></x-slot:lead><p>Customer</p></x-record-aside>');
        $alone = (string) $this->blade('<x-record-aside><p>Customer</p></x-record-aside>');

        $this->assertMatchesRegularExpression('#^<aside class="mh-record-aside" aria-label="At a glance" data-testid="recordAside">\s*<div class="mh-record-aside__lead" data-testid="recordAsideLead"><p>Status</p></div>\s*<div class="mh-record-aside__rest" data-testid="recordAsideRest"><p>Customer</p></div>\s*</aside>#', $html);
        $this->assertStringNotContainsString('recordAsideLead', $alone, 'No lead group is written without lead cards.');
    }
}
