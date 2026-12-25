<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\Combobox;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The kit's combobox (resources/views/components/combobox.blade.php, its rows and its row): a plain search form that
 * public/assets/combobox.js makes a combobox of the WAI-ARIA pattern, a value of a form where it is given one, the rows
 * its source draws, and the box drawn disabled with the kit's sentence (`docs/reference/frontend.md`, Fields).
 */
final class KitComboboxTest extends TestCase
{
    public function test_it_is_a_search_form_whose_field_is_a_combobox_with_search_the_status_and_the_list_closed(): void
    {
        $html = (string) $this->blade('<x-combobox source="http://localhost/admin/people/find" label="Name or email" hint="Type 2 or more letters." words="sam" id="find" testid="findPerson" data-mh-target="findResults"><input type="hidden" name="from" value="/admin/people"></x-combobox>');

        $this->assertMatchesRegularExpression('#<div class="mh-combobox" id="find" data-mh-combobox data-mh-combobox-source="http://localhost/admin/people/find" data-mh-combobox-fewest="2" data-mh-combobox-before="none" data-mh-combobox-picks="one"\s*>#', $html);
        $this->assertMatchesRegularExpression('#<form method="get" action="http://localhost/admin/people/find" role="search" aria-label="Name or email"\s+data-mh-target="findResults">\s*<input type="hidden" name="from" value="/admin/people">#', $html, 'The page\'s kept fields stand inside the plain form.');
        $this->assertMatchesRegularExpression('#<input type="search" class="form-control" id="find-field" name="search" value="sam"\s+role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="find-list"\s+autocomplete="off" maxlength="100"\s+aria-describedby="find-hint"\s+data-mh-combobox-field\s+data-testid="findPerson"\s*>#', $html);
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary mh-combobox__send"\s*data-mh-combobox-send data-testid="findPersonSend"\s*>Search</button>#', $html, 'With script off Search sends the form.');
        $this->assertStringContainsString('<div class="visually-hidden" role="status" id="find-status" data-mh-combobox-status></div>', $html);
        $this->assertMatchesRegularExpression('#<div class="mh-combobox__popup" data-mh-combobox-popup hidden>.*<div class="mh-combobox__list" id="find-list" role="listbox" aria-label="Name or email" data-mh-combobox-list></div>#s', $html, 'The list is drawn closed.');
        $this->assertStringContainsString('↑ ↓ to move · Enter to pick · Esc to close', $html);
        $this->assertLessThan(strpos($html, 'data-mh-combobox-popup'), strpos($html, '</form>'), 'The list stands outside the form, so a row may hold a form of its own.');
        $this->assertStringNotContainsString('data-mh-combobox-value', $html);
    }

    public function test_a_value_picker_shows_the_name_chosen_holds_its_id_and_draws_clear_and_after_a_refusal_shows_what_was_sent(): void
    {
        $chosen = ['id' => 'personSam', 'etag' => '"r41a5117b6db277dd9ce843b22447a9ca"', 'name' => 'Sample Membership'];
        $html = (string) $this->blade('<x-combobox source="/admin/picks/people" value="payerPersonId" :chosen="$chosen" label="Payer" form="invoice" field="payerPersonId" :faults="$faults" testid="payer" />', ['chosen' => $chosen, 'faults' => new FormFaults]);

        $this->assertStringNotContainsString('<form', $html, 'A value is a field of its form, holding no form of its own.');
        $this->assertMatchesRegularExpression('#id="invoice-payerPersonIdCombobox-field" name="search" value="Sample Membership"#', $html);
        $this->assertStringContainsString('<input type="hidden" name="payerPersonId" value="personSam" data-mh-combobox-value', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-link mh-combobox__clear"\s*aria-label="Clear" data-mh-combobox-clear data-testid="payerClear"\s*>#', $html, 'Clear is shown while a value is held.');
        $this->assertMatchesRegularExpression('#formaction="/admin/picks/people" formmethod="get" formnovalidate data-mh-combobox-send#', $html, 'With script off Search opens the source with the form.');

        $this->session(['_old_input' => ['payerPersonId' => 'personOther', 'search' => 'Sample Other']]);
        $this->app['request']->setLaravelSession($this->app['session.store']);
        $faults = new FormFaults('invoice', new ShownRefusal('invalidArgument', 'Check the form.', ['payerPersonId' => 'This person cannot be billed.']));
        $redrawn = (string) $this->blade('<x-combobox source="/admin/picks/people" value="payerPersonId" :chosen="$chosen" label="Payer" form="invoice" field="payerPersonId" :faults="$faults" />', ['chosen' => $chosen, 'faults' => $faults]);
        $this->assertStringContainsString('value="Sample Other"', $redrawn);
        $this->assertStringContainsString('<input type="hidden" name="payerPersonId" value="personOther" data-mh-combobox-value', $redrawn);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid"[^>]* aria-describedby="invoice-payerPersonIdCombobox-error"\s+aria-invalid="true"#', $redrawn);
        $this->assertStringContainsString('<div class="invalid-feedback d-block" id="invoice-payerPersonIdCombobox-error">This person cannot be billed.</div>', $redrawn);
    }

    public function test_the_rows_are_each_a_row_with_its_id_name_and_detail_the_match_marked_and_its_own_control_and_say_no_results_a_refusal_and_to_type_more(): void
    {
        $rows = (string) $this->blade('<x-combobox.rows words="sam" more><x-combobox.row id="personSam" name="Sample Person" detail="sam@example.org" person href="/admin/people/personSam"><a href="/add">Add</a></x-combobox.row><x-combobox.row id="cat" name="Samba" type="Category" /></x-combobox.rows>');

        $this->assertStringContainsString('<div class="mh-combobox__rows" data-mh-combobox-rows="" data-testid="comboboxRows">', $rows);
        $this->assertMatchesRegularExpression('#<div class="mh-combobox__row mh-combobox__row--person" data-mh-combobox-option data-id="personSam" data-name="Sample Person"\s+data-detail="sam@example.org"\s+data-testid="comboboxRow">#', $rows);
        $this->assertStringContainsString('<a href="/admin/people/personSam"><mark>Sam</mark>ple Person</a>', $rows, 'The typed letters are marked in the name.');
        $this->assertStringContainsString('<span class="mh-combobox__detail"><mark>sam</mark>@example.org</span>', $rows);
        $this->assertStringContainsString('<span class="mh-combobox__act"><a href="/add">Add</a></span>', $rows, 'The row keeps its own control.');
        $this->assertMatchesRegularExpression('#data-id="cat" data-name="Samba"\s+data-type="Category"#', $rows);
        $this->assertStringContainsString('<span class="mh-combobox__name"><mark>Sam</mark>ba</span>', $rows);
        $this->assertStringContainsString('data-mh-combobox-line data-testid="comboboxMore">'.Combobox::more(10).'</div>', $rows);
        $this->assertSame('More than 10. Type more of the name.', Combobox::more(10));

        $none = (string) $this->blade('<x-combobox.rows words="zqx" />');
        $this->assertStringContainsString('data-mh-combobox-line data-testid="comboboxNone">No results.</div>', $none);

        $refused = (string) $this->blade('<x-combobox.rows words="sam" :refusal="$refusal"><x-combobox.row id="a" name="Sample" /></x-combobox.rows>', ['refusal' => new ShownRefusal('unavailable', 'The member system did not answer.')]);
        $this->assertStringContainsString('role="alert"', $refused);
        $this->assertStringContainsString('The member system did not answer.', $refused);
        $this->assertStringNotContainsString('data-mh-combobox-option', $refused, 'A refusal stands in place of the rows.');
    }

    public function test_a_box_the_person_may_not_search_with_is_drawn_disabled_with_the_kits_sentence_and_search_disabled(): void
    {
        $html = (string) $this->blade('<x-combobox source="/admin/people/find" label="Name or email" operation="listPeople" id="find" testid="findPerson" />');

        $this->assertMatchesRegularExpression('#data-mh-combobox-picks="one"\s+data-mh-combobox-off\s*>#', $html);
        $this->assertMatchesRegularExpression('#<input type="search"[^>]* aria-describedby="find-hint"\s+disabled\s+data-mh-combobox-field#', $html);
        $this->assertStringContainsString('<div class="form-hint" id="find-hint">'.NoPermission::WORDS.'</div>', $html);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" disabled title="'.NoPermission::WORDS.'" data-testid="findPersonSend">Search<span class="visually-hidden">, '.NoPermission::WORDS.'</span></button>', $html, 'Search is drawn disabled by <x-permitted-action>, never left out.');

        $why = (string) $this->blade('<x-combobox source="/admin/people/find" label="Name or email" why-off="Grant it from the person\'s page." id="grant" />');
        $this->assertStringContainsString('<div class="form-hint" id="grant-hint">Grant it from the person&#039;s page.</div>', $why);
        $this->assertMatchesRegularExpression('#<input type="search"[^>]* disabled#', $why);
    }

    public function test_the_sample_page_shows_a_line_of_pills_that_picks_several_and_a_search_that_draws_its_results_in_place(): void
    {
        // The page's shell reads the organization for its name, and the samples for their currency.
        $this->app->instance(ApiTransport::class, (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization()));
        $page = (string) $this->get('/components/combobox')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="kitCategories-find" data-mh-combobox [^>]*data-mh-combobox-before="rows" data-mh-combobox-picks="many"#', $page);
        $this->assertMatchesRegularExpression('#id="kitLive" data-mh-combobox [^>]*data-mh-combobox-live="kitLiveResults"#', $page);
        $this->assertStringContainsString('Type two letters or more to see the sample people.', $page);
        $this->assertStringNotContainsString('data-testid="kitManyRows"', $page, 'The set\'s rows are drawn for the script alone.');

        $asked = (string) $this->post('/components/combobox', ['search' => 'ing'])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-mh-combobox-rows="kitCategories-find" data-testid="kitManyRows">.*data-name="Woodworking".*data-name="Laser cutting".*data-name="3D printing"#s', $asked);
        $this->assertStringNotContainsString('data-name="Ceramics"', $asked);
        $this->assertMatchesRegularExpression('#data-testid="kitLiveResults">\s*<table.*data-testid="kitLiveRow">[^\n]*Sample Admin.*</table>\s*</div>#s', (string) $this->post('/components/combobox', ['search' => 'sample ad'])->getContent(), 'The live sample draws the roll\'s people for the words in its part.');
    }

    public function test_large_and_the_fewest_letters_are_written_on_the_markup(): void
    {
        $html = (string) $this->blade('<x-combobox source="/hardware/tablet/class/e1" label="Your name" hide-label :fewest="3" before="rows" large id="tablet" />');

        $this->assertMatchesRegularExpression('#<div class="mh-combobox mh-combobox--large" id="tablet" data-mh-combobox data-mh-combobox-source="/hardware/tablet/class/e1" data-mh-combobox-fewest="3" data-mh-combobox-before="rows"#', $html);
        $this->assertStringContainsString('class="form-control form-control-lg"', $html);
        $this->assertStringContainsString('<label class="form-label visually-hidden" for="tablet-field">Your name</label>', $html);
    }
}
