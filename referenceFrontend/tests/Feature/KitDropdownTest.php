<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The kit's dropdown button (resources/views/components/dropdown.blade.php and its parts item, divider and
 * header): a <details> element whose summary is the kit's button and whose list is the kit's
 * dropdown-menu, so it opens with script off; its lines a link, a button that sends its form, a line the
 * person may not use with the kit's sentence under its words, a line that asks first, a rule and a heading.
 */
final class KitDropdownTest extends TestCase
{
    public function test_a_closed_dropdown_is_a_details_element_whose_button_is_the_kits_and_whose_list_holds_each_type_of_line(): void
    {
        $html = (string) $this->blade(<<<'BLADE'
            <x-dropdown label="More" small align="end" testid="more">
                <x-dropdown.header>This record</x-dropdown.header>
                <x-dropdown.item href="/sessions/new" modal target="eventsList" data-mh-page testid="duplicate">Duplicate</x-dropdown.item>
                <form method="post" action="/sessions/send"><x-dropdown.item name="again" value="1" testid="send">Send again</x-dropdown.item></form>
                <x-dropdown.item :when="false" testid="merge">Merge</x-dropdown.item>
                <x-dropdown.item href="/sessions" disabled hidden testid="discardItem">Discard changes</x-dropdown.item>
                <x-dropdown.divider />
                <x-confirm-action item id="deleteEvent" testid="deleteEvent" label="Delete" title="Delete this session?" confirm="Delete" action="/sessions/delete" page />
            </x-dropdown>
            BLADE);

        $this->assertStringStartsWith('<details class="dropdown mh-dropdown mh-dropdown--end" data-testid="more">', $html, 'Closed, it lines its list up with its right edge.');
        $this->assertMatchesRegularExpression('#<summary class="btn btn-outline-primary btn-sm">More<svg[^>]*icon-tabler-chevron-down[^>]*>.*?</svg>\s*</summary>\s*<div class="dropdown-menu" data-mh-sheet-title="More">#s', $html, 'Its button is the kit\'s, the words then the chevron, and its list carries the words as its title on a phone.');
        $this->assertStringContainsString('<div class="dropdown-header">This record</div>', $html);
        $this->assertStringContainsString('<a class="dropdown-item" href="/sessions/new" data-mh-modal data-mh-target="eventsList" data-mh-page data-testid="duplicate">Duplicate</a>', $html);
        $this->assertStringContainsString('<form method="post" action="/sessions/send"><button type="submit" class="dropdown-item" data-testid="send" name="again" value="1">Send again</button>', $html, 'A line without an address sends the form it stands in.');
        $this->assertStringContainsString('<button type="button" class="dropdown-item mh-dropdown__off" disabled title="'.NoPermission::WORDS.'" data-testid="merge">Merge<span class="visually-hidden">,</span> <span class="mh-dropdown__words">'.NoPermission::WORDS.'</span></button>', $html, 'A line the person may not use is drawn disabled with the kit\'s sentence under its words, never left out.');
        $this->assertStringContainsString('<a class="dropdown-item" href="/sessions" hidden data-testid="discardItem" aria-disabled="true" tabindex="-1">Discard changes</a>', $html, 'A line that applies only later is drawn disabled until a script makes it usable.');
        $this->assertStringContainsString('<hr class="dropdown-divider">', $html);
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="deleteEvent" data-mh-confirm-action\s+data-testid="deleteEvent"\s*>\s*<summary class="dropdown-item text-danger">Delete</summary>#', $html, 'A line that asks first opens its box, its words in the danger colour.');
        $this->assertDoesNotMatchRegularExpression('#<details class="dropdown[^>]*\sopen#', $html);
    }

    public function test_a_dropdown_is_drawn_open_when_asked_or_when_it_holds_a_box_drawn_open(): void
    {
        $asked = (string) $this->blade('<x-dropdown label="Views" variant="soft" testid="views" open><x-dropdown.item href="/people" current>Lapsed</x-dropdown.item></x-dropdown>');
        $refused = (string) $this->blade('<x-dropdown label="More" align="end"><x-confirm-action item id="cancelSession" label="Cancel the session" title="Cancel this session?" confirm="Cancel the session" action="/sessions/cancel" page opens /></x-dropdown>');
        $closedBox = (string) $this->blade('<x-dropdown label="More"><x-confirm-action item id="cancelSession" label="Cancel the session" title="Cancel this session?" confirm="Cancel the session" action="/sessions/cancel" page /></x-dropdown>');

        $this->assertStringStartsWith('<details class="dropdown mh-dropdown" open data-testid="views">', $asked);
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $asked);
        $this->assertStringContainsString('<div class="dropdown-menu" data-mh-sheet-title="Views">', $asked, 'The list is titled with the button\'s words.');
        $this->assertStringContainsString('<a class="dropdown-item active" href="/people" aria-current="true">Lapsed</a>', $asked, 'The line chosen is marked.');
        $this->assertStringStartsWith('<details class="dropdown mh-dropdown mh-dropdown--end" open>', $refused, 'A refusal that comes back with its box open is seen with script off.');
        $this->assertStringStartsWith('<details class="dropdown mh-dropdown">', $closedBox);
    }

    public function test_a_toggle_stands_in_the_button_in_place_of_the_words_which_a_screen_reader_still_hears(): void
    {
        $html = (string) $this->blade('<x-dropdown label="More" class="mh-onboarding__more-toggle"><x-slot:toggle><span aria-hidden="true">&hellip;</span></x-slot:toggle><x-dropdown.item href="/email">Email the link</x-dropdown.item></x-dropdown>');
        $hidden = (string) $this->blade('<x-dropdown label="Filters" hide-label icon="filter"><x-dropdown.item href="/a">A</x-dropdown.item></x-dropdown>');

        $this->assertStringContainsString('<summary class="btn btn-outline-primary mh-onboarding__more-toggle"><span aria-hidden="true">&hellip;</span><span class="visually-hidden">More</span></summary>', $html);
        $this->assertMatchesRegularExpression('#<summary class="btn btn-outline-primary"><svg[^>]*icon-tabler-filter[^>]*>.*?</svg>\s*<span class="visually-hidden">Filters</span></summary>#s', $hidden);
        $this->assertStringNotContainsString('chevron-down', $hidden);
    }

    public function test_the_component_page_shows_the_dropdown_open_and_closed(): void
    {
        $this->app->instance(ApiTransport::class, (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization()));

        $html = (string) $this->get('/components/navigation')->assertOk()->getContent();

        $this->assertStringContainsString('<details class="dropdown mh-dropdown" open data-testid="sampleDropdown">', $html);
        $this->assertStringContainsString('<details class="dropdown mh-dropdown mh-dropdown--end" data-testid="sampleDropdownClosed">', $html);
        $this->assertStringContainsString('data-testid="sampleDropdownDisabled">Merge<span class="visually-hidden">,</span> <span class="mh-dropdown__words">'.NoPermission::WORDS.'</span>', $html);
    }
}
