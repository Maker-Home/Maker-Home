<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Kit\SendInPlaceSample;
use App\Http\Controllers\Kit\ShowInPlaceParts;
use App\Http\Middleware\AnswerModal;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Http\Middleware\StartBrowserSession;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\Lists\BarField;
use App\Support\Admin\Lists\ListBar;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\InPlaceSamples;
use Dom\HTMLDocument;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * A press acts in place (public/assets/parts.js): the kit's parts draw what a view declares, a part, a
 * target, a page, the place for notices and the sentences marked as notices, and draw none of it where
 * none is asked; and the kit's page of parts that act in place (/components/inPlace) answers each press
 * as a screen does. Each press is sent as the script sends it, with the header that names its parts,
 * then the page is read again, as the script reads it, and holds each named part with the new state,
 * the sentence marked as a notice, or the refusal inside its part, beside its press.
 */
final class KitInPlaceTest extends TestCase
{
    private const string ORGANIZATION = '/api/v1/organization';

    private const string PAGE = '/components/inPlace';

    private ScriptedApi $api;

    /**
     * A press as the script sends it, naming the parts its answer redraws.
     *
     * @param  string  $press  The press.
     * @param  array<string, string>  $fields  What its form sends.
     * @param  string  $target  The parts it names.
     * @return TestResponse<Response>
     */
    private function pressInPlace(string $press, array $fields, string $target): TestResponse
    {
        return $this->from(self::PAGE)->post(self::PAGE.'/'.$press, $fields, [AnswerModal::TARGET_HEADER => $target]);
    }

    /**
     * The element of a page with an id, whole.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The id.
     */
    private static function part(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->getElementById($id);
        self::assertNotNull($element, 'The page draws '.$id.'.');
        self::assertTrue($element->hasAttribute('data-mh-part'), $id.' is a part.');

        return $document->saveHtml($element);
    }

    /**
     * A bar of a sample list with a search set, as the kit's own page draws one.
     */
    private function sampleBar(): ListBar
    {
        return new ListBar('/list', new BarField('search', 'Search', 'ada', 'search'), 'Views', [], [], null, null, null, null, [], [], '/list', [], '/list?search=ada');
    }

    public function test_the_kit_parts_draw_a_part_a_target_and_a_page_where_asked_and_nothing_where_not(): void
    {
        $card = (string) $this->blade('<x-card title="Note" id="noteTitle" part="noteCard" testid="note">A note.</x-card>');
        $plainCard = (string) $this->blade('<x-card title="Note" id="noteTitle" testid="note">A note.</x-card>');
        $box = (string) $this->blade('<x-confirm-action id="end" label="End" title="End it?" confirm="End it" action="/end" target="cardFoot cardFacts">Sure?</x-confirm-action>');
        $pageBox = (string) $this->blade('<x-confirm-action id="end" label="End" title="End it?" confirm="End it" action="/end" page>Sure?</x-confirm-action>');
        $plainBox = (string) $this->blade('<x-confirm-action id="end" label="End" title="End it?" confirm="End it" action="/end">Sure?</x-confirm-action>');
        $outBox = (string) $this->blade('<x-confirm-action id="out" label="Out" title="Sign out?" confirm="Sign out" action="/out" target="cardFoot" sign-out>Sure?</x-confirm-action>');
        $pager = (string) $this->blade('<x-admin.pager first="/list" next="/list?page=3" target="listBar listResults" />');
        $plainPager = (string) $this->blade('<x-admin.pager first="/list" next="/list?page=3" />');

        $this->assertStringContainsString('<section class="card mh-card" aria-labelledby="noteTitle" id="noteCard" data-mh-part', $card);
        $this->assertStringNotContainsString('data-mh-part', $plainCard);
        $this->assertStringContainsString('<form class="mh-modal__form" method="post" action="/end" data-mh-target="cardFoot cardFacts" >', $box);
        $this->assertStringContainsString('<form class="mh-modal__form" method="post" action="/end" data-mh-page >', $pageBox);
        $this->assertStringContainsString('<form class="mh-modal__form" method="post" action="/end">', $plainBox);
        $this->assertStringContainsString('action="/out" data-mh-sign-out >', $outBox, 'A box that signs out is a page of its own and names no target.');
        $this->assertStringNotContainsString('data-mh-target', $outBox);
        $this->assertStringContainsString('<a class="page-link" href="/list" data-mh-target="listBar listResults">First page</a>', $pager);
        $this->assertStringContainsString('rel="next" data-testid="nextPage" data-mh-target="listBar listResults">Next page</a>', $pager);
        $this->assertStringNotContainsString('data-mh-target', $plainPager);
    }

    public function test_the_done_line_and_the_pages_refusal_are_marked_as_notices_once_and_a_refusal_beside_a_form_is_not(): void
    {
        $request = Request::create('/');
        $session = $this->app->make('session')->driver();
        $session->put(AdminFeedback::DONE, 'Saved.');
        $session->put(AdminFeedback::REFUSAL, ['code' => 'notFound', 'message' => 'That is gone.', 'fields' => []]);
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        $done = (string) $this->blade('<x-notices />');
        $again = (string) $this->blade('<x-notices />');
        $beside = (string) $this->blade('<x-refusal :refusal="$refusal" />', ['refusal' => new ShownRefusal('notFound', 'That is gone.')]);

        $this->assertStringContainsString('<div class="alert alert-success" role="status" data-mh-notice data-testid="done">Saved.</div>', $done);
        $this->assertStringContainsString('role="alert" data-testid="refusal" data-code="notFound" data-mh-notice >', $done);
        $this->assertSame('', trim($again), 'The notice is drawn once a request.');
        $this->assertStringNotContainsString('data-mh-notice', $beside);
    }

    public function test_every_page_loads_the_parts_script_and_draws_the_one_place_for_notices(): void
    {
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<script src="/assets/modal\.js\?v=\d+" defer></script>\s*<script src="/assets/parts\.js\?v=\d+" defer></script>#', $html, 'The parts\' script loads after the modal\'s, so it hears the modal\'s events.');
        $this->assertSame(1, substr_count($html, 'data-mh-notices'));
        $this->assertStringContainsString('<div class="mh-notices" data-mh-notices role="status" aria-live="polite" data-testid="notices"></div>', $html);
    }

    public function test_the_page_draws_each_pattern_with_its_parts_and_targets_under_the_policy_with_nothing_inline(): void
    {
        $response = $this->get(self::PAGE)->assertOk();
        $html = (string) $response->getContent();

        $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        foreach (['inPlaceCount', 'inPlaceRoster', 'inPlaceNote', 'inPlaceGuests', 'inPlaceFiles', 'listBar', 'listResults', 'inPlaceClock', 'inPlaceClockEcho', 'inPlaceFocus', 'inPlaceRefusal', 'inPlaceLost'] as $id) {
            self::part($html, $id);
        }
        $this->assertSame(InPlaceSamples::PEOPLE, substr_count($html, 'data-mh-target="'.ShowInPlaceParts::ROSTER.'"'), 'Each check-in names the list and its count.');
        $this->assertSame(InPlaceSamples::PEOPLE, preg_match_all('/name="idempotencyKey" value="[0-9a-f]{32}"/', $html), 'Each check-in carries a key of its own.');
        $this->assertStringContainsString('data-mh-modal data-mh-target="inPlaceNote"', $html);
        $this->assertStringContainsString('data-mh-modal data-mh-target="inPlaceGuests"', $html);
        $this->assertSame(3, substr_count($html, 'data-mh-target="inPlaceFiles" >'), 'Each file\'s confirm box names the list.');
        $this->assertStringContainsString('data-testid="listForm" data-mh-target="'.ShowInPlaceParts::LIST.'" data-mh-address="'.self::PAGE.'">', $html);
        $this->assertStringContainsString('data-mh-target="'.ShowInPlaceParts::LIST.'">Next page</a>', $html);
        $this->assertStringContainsString('id="inPlaceClock" data-mh-part data-mh-read-again="'.ShowInPlaceParts::READ_AGAIN_SECONDS.'" data-mh-target="inPlaceClockEcho"', $html, 'The first part that reads itself again names a third.');
        $this->assertStringContainsString('id="inPlaceFocus" data-mh-part data-mh-read-again="'.ShowInPlaceParts::READ_AGAIN_SECONDS.'"', $html, 'A second reads beside it.');
        $this->assertStringContainsString('id="inPlaceFocusButton"', self::part($html, 'inPlaceFocus'));
        $this->assertStringContainsString('id="inPlaceFocusField"', self::part($html, 'inPlaceFocus'));
    }

    public function test_a_check_in_in_place_moves_the_row_to_here_and_the_count_and_sentence_follow(): void
    {
        $this->pressInPlace('checkIn', [SendInPlaceSample::WHICH => '7'], ShowInPlaceParts::ROSTER)
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE)->assertHeaderMissing('Location');
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('3 of 30 here', self::part($html, 'inPlaceCount'));
        $roster = self::part($html, 'inPlaceRoster');
        $this->assertMatchesRegularExpression('#Here \(3\).*id="inPlaceRow-7".*?>Undo<#s', $roster, 'The row stands under Here, with its id, and says Undo.');
        $this->assertStringContainsString('role="status" data-mh-notice data-testid="done">Checked in Sample Person 7</div>', $html);
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'The kit calls nothing.');

        $this->pressInPlace('checkIn', [SendInPlaceSample::WHICH => '7'], ShowInPlaceParts::ROSTER)->assertNoContent();
        $this->assertStringContainsString('2 of 30 here', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlaceCount'));
    }

    public function test_the_note_saved_from_its_modal_redraws_its_card_and_an_empty_one_is_refused_in_the_modal(): void
    {
        $this->from(self::PAGE.'/note')->post(self::PAGE.'/note', [SendInPlaceSample::NOTE => ' '], [AnswerModal::HEADER => '1'])
            ->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE.'/note');
        $this->get(self::PAGE.'/note', [AnswerModal::HEADER => '1'])->assertOk()->assertSee('data-mh-modal-refusal', false)->assertSee('Write the note.');

        $this->post(self::PAGE.'/note', [SendInPlaceSample::NOTE => 'Wear closed shoes.'], [AnswerModal::HEADER => '1'])
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE)->getContent();

        $this->assertStringContainsString('Wear closed shoes.', self::part($html, 'inPlaceNote'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The note was saved.</div>', $html);
    }

    public function test_the_guests_steps_come_back_to_their_sheet_and_a_step_past_the_edge_is_refused_there(): void
    {
        $sheet = 'http://localhost'.self::PAGE.'/guests';
        $sheetHtml = (string) $this->get(self::PAGE.'/guests', [AnswerModal::HEADER => '1'])->assertOk()->getContent();
        $this->assertSame(2, substr_count($sheetHtml, ' data-mh-step>'), 'Fewer and More are steps.');

        $this->post(self::PAGE.'/more', [], [AnswerModal::HEADER => '1'])->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $sheet);
        $this->post(self::PAGE.'/more', [], [AnswerModal::HEADER => '1'])->assertNoContent();
        $this->post(self::PAGE.'/more', [], [AnswerModal::HEADER => '1'])->assertStatus(303)->assertRedirect($sheet);
        $this->get(self::PAGE.'/guests')->assertSee('5 guests')->assertSee('You can&#039;t bring more than 5 guests.', false);

        $this->assertStringContainsString('5 guests are coming.', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlaceGuests'));
    }

    public function test_a_file_deleted_from_its_confirm_box_leaves_the_list_and_put_them_back_lists_it_again(): void
    {
        $this->pressInPlace('delete', [SendInPlaceSample::WHICH => '1'], 'inPlaceFiles')->assertNoContent();
        $html = (string) $this->get(self::PAGE)->getContent();
        $files = self::part($html, 'inPlaceFiles');

        $this->assertStringNotContainsString('The price list', $files);
        $this->assertStringContainsString('data-testid="inPlacePutBack"', $files);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The price list was deleted.</div>', $html);

        $this->pressInPlace('putBack', [], 'inPlaceFiles')->assertNoContent();
        $this->assertStringContainsString('The price list', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlaceFiles'));
    }

    public function test_start_takes_its_own_button_away_with_an_empty_part_first_in_its_set_and_undo_brings_it_back(): void
    {
        $html = (string) $this->get(self::PAGE)->getContent();
        $this->assertStringContainsString('<div id="inPlaceStartEarly" data-mh-part data-testid="inPlaceStartEarly"></div>', $html, 'The first part of the set draws nothing.');
        $this->assertStringContainsString('data-mh-target="'.ShowInPlaceParts::START.'"', self::part($html, 'inPlaceStart'));

        $this->pressInPlace('start', [], ShowInPlaceParts::START)->assertNoContent();
        $html = (string) $this->get(self::PAGE)->getContent();
        $start = self::part($html, 'inPlaceStart');
        $this->assertStringNotContainsString('data-testid="inPlaceStartButton"', $start, 'The pressed button is gone.');
        $this->assertStringContainsString('<h3 class="h4">Started</h3>', $start, 'The part that held it has a heading to take the focus.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Started.</div>', $html);

        $this->pressInPlace('start', [], ShowInPlaceParts::START)->assertNoContent();
        $this->assertStringContainsString('data-testid="inPlaceStartButton"', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlaceStart'));
    }

    public function test_show_the_code_draws_a_panel_marked_to_be_revealed_and_close_takes_it_away(): void
    {
        $this->assertStringNotContainsString('data-mh-reveal', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlaceCode'));

        $this->pressInPlace('code', [], 'inPlaceCode')->assertNoContent();
        $html = (string) $this->get(self::PAGE)->getContent();
        $this->assertStringContainsString('<div class="card" id="inPlaceCodePanel" data-mh-reveal="" data-testid="inPlaceCodePanel">', self::part($html, 'inPlaceCode'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The code is shown.</div>', $html);

        $this->pressInPlace('code', [], 'inPlaceCode')->assertNoContent();
        $this->assertStringNotContainsString('inPlaceCodePanel', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlaceCode'));
    }

    public function test_a_refusal_in_place_keeps_its_redirect_and_is_drawn_inside_its_part_beside_its_press(): void
    {
        $this->pressInPlace('refuse', [], 'inPlaceRefusal')->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE)->getContent();
        $part = self::part($html, 'inPlaceRefusal');

        $this->assertMatchesRegularExpression('#data-testid="refusal" data-code="notRegistered">.*You can\'t check in Sample Person 31.*data-testid="inPlaceRefuse"#s', $part, 'The refusal stands beside its press, inside the part, and is no notice.');
        $this->assertSame(1, substr_count($html, 'data-testid="refusal"'), 'It is drawn nowhere else.');
    }

    public function test_the_press_whose_answer_can_be_lost_counts_each_sending(): void
    {
        $this->pressInPlace('lost', [], 'inPlaceLost')->assertNoContent();
        $this->pressInPlace('lost', [], 'inPlaceLost')->assertNoContent();

        $this->assertStringContainsString('Sent 2 times.', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlaceLost'));
    }

    public function test_count_beside_the_part_that_reads_every_second_says_its_notice_after_a_quiet_read(): void
    {
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString('id="inPlaceTicker" data-mh-part data-mh-read-again="'.ShowInPlaceParts::QUICK_READ_SECONDS.'"', $html);

        $this->pressInPlace('count', [], 'inPlaceCounted')->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $this->get(self::PAGE, [StartBrowserSession::QUIET_READ_HEADER => 'inPlaceTicker'])->assertOk();
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('Counted once.', self::part($html, 'inPlaceCounted'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Counted 1.</div>', $html, 'The press\'s own read says its notice after the part\'s read.');
    }

    public function test_the_list_is_searched_filtered_ordered_and_paged_by_its_address_and_its_bar_and_pages_name_both_parts(): void
    {
        $first = (string) $this->get(self::PAGE)->getContent();
        $this->assertSame(ShowInPlaceParts::PAGE_SIZE, substr_count(self::part($first, 'listResults'), 'data-testid="inPlaceListRow"'));
        $this->assertStringContainsString('href="'.self::PAGE.'?page=2" rel="next" data-testid="nextPage" data-mh-target="'.ShowInPlaceParts::LIST.'"', $first);

        $here = (string) $this->get(self::PAGE.'?status=here&order=nameDesc')->getContent();
        $results = self::part($here, 'listResults');
        $this->assertSame(2, substr_count($results, 'data-testid="inPlaceListRow"'));
        $this->assertLessThan(strpos($results, 'Sample Person 2<'), strpos($results, 'Sample Person 5<'), 'Last to first.');
        $this->assertStringContainsString('Status: Here', self::part($here, 'listBar'));
        $this->assertStringContainsString('href="'.self::PAGE.'?order=nameDesc" data-mh-tour-target="barClearAll" data-mh-target="'.ShowInPlaceParts::LIST.'" data-testid="clearAll">Clear all</a>', $here);

        $this->assertStringContainsString('Sample Person 26<', self::part((string) $this->get(self::PAGE.'?search=2&page=2')->getContent(), 'listResults'));

        $applied = (string) $this->get(self::PAGE.'?search=2&status=&order=')->getContent();
        $this->assertStringContainsString('data-mh-address="'.self::PAGE.'?search=2"', self::part($applied, 'listBar'), 'The bar says the address with only what is set, which the script adds to the history.');
        $this->assertStringContainsString('href="'.self::PAGE.'?search=2&amp;page=2" rel="next"', $applied, 'The list\'s own links write the same fields in the same order.');
        $this->assertStringContainsString('data-mh-address="'.self::PAGE.'?search=2&amp;order=nameDesc"', self::part((string) $this->get(self::PAGE.'?order=nameDesc&status=&search=2')->getContent(), 'listBar'), 'In the order the list writes them.');
    }

    public function test_the_lists_bar_shows_a_built_in_view_with_its_gear_sort_after_apply_and_the_tours_question_mark(): void
    {
        $plain = self::part((string) $this->get(self::PAGE)->getContent(), 'listBar');
        $here = self::part((string) $this->get(self::PAGE.'?status=here')->getContent(), 'listBar');

        $this->assertStringContainsString('<a class="mh-bar__choice" href="'.self::PAGE.'?status=here" data-mh-target="'.ShowInPlaceParts::LIST.'" aria-describedby="listBarBuiltIn">Here<span class="mh-bar__builtIn" title="Built-in view. It comes with the system and can\'t be changed or deleted. To make your own, open it and save it as a new view." data-testid="builtInView"><svg', $plain);
        $this->assertStringContainsString('icon-tabler-settings', (string) strstr((string) strstr($plain, '>Here<span'), '</a>', true), 'The gear.');
        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">Views<', $plain);
        $this->assertStringContainsString('<summary class="btn btn-outline-secondary">View: Here<', $here, 'The view is open while the address is exactly its own.');
        $this->assertMatchesRegularExpression('#data-mh-tour-target="barApply" data-testid="apply">Apply</button>\s*<details class="mh-bar__menu" data-testid="sort" data-mh-tour-target="barSort" data-mh-pill="" data-field="order" data-label="Sort">\s*<summary class="btn btn-secondary">Sort<.*?</details>\s*</form>#s', $plain, 'Sort stands after Apply, inside the form, in the secondary color.');
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-icon mh-btn--soft mh-tour-help" data-mh-tour-start="" hidden="" aria-label="Take the tour" title="Take the tour" data-testid="tourStart">\?</button>\s*</div>#', $plain, 'The tour\'s "?" button is last in the row.');
    }

    public function test_the_lists_bar_and_results_are_parts_and_the_bars_own_presses_redraw_it_or_stay_pages(): void
    {
        $bar = (string) $this->blade('<x-list-bar :bar="$bar" label="Sample people" />', ['bar' => $this->sampleBar()]);
        $results = (string) $this->blade('<x-list-bar.results><p>None.</p></x-list-bar.results>');

        $this->assertStringContainsString('data-testid="listBar" id="'.ListBar::PART.'" data-mh-part ', $bar);
        $this->assertStringContainsString('data-mh-target="'.ListBar::TARGET.'" data-mh-address="/list?search=ada">', $bar);
        $this->assertStringContainsString('<div id="'.ListBar::RESULTS.'" data-mh-part data-testid="listResults">', $results);
    }

    public function test_the_press_answered_with_a_fault_counts_each_time_its_route_is_reached(): void
    {
        $this->pressInPlace('fail', [], 'inPlaceFail')->assertStatus(500)->assertSee('Something went wrong');

        $this->assertStringContainsString('Its route was reached once.', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlaceFail'));
    }

    public function test_the_part_with_what_would_run_a_script_is_drawn_for_the_page_after_its_press_alone(): void
    {
        $plain = (string) $this->get(self::PAGE)->getContent();
        $this->assertStringNotContainsString('http-equiv', $plain);
        $this->assertStringContainsString('Nothing in the part ran.', $plain);

        $this->pressInPlace('hostile', [], 'inPlaceHostile')->assertNoContent();
        $part = self::part((string) $this->get(self::PAGE, [AnswerModal::TARGET_HEADER => 'inPlaceHostile'])->getContent(), 'inPlaceHostile');

        $this->assertStringContainsString('<script src="'.route('kit.inPlace.mark', [], false).'"></script>', $part);
        $this->assertStringContainsString('<meta http-equiv="refresh" content="0;url='.route('kit.inPlace', ['refreshed' => '1'], false).'">', $part);
        $this->assertStringContainsString('onclick=', $part);
        $this->assertStringContainsString("script:document.title='ran'", $part);
        $this->assertStringNotContainsString('http-equiv', (string) $this->get(self::PAGE)->getContent(), 'It is drawn once.');
        $this->assertStringContainsString('The refresh in the part ran.', (string) $this->get(self::PAGE.'?refreshed=1')->getContent());
        $this->get(route('kit.inPlace.mark', [], false))->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8')->assertSee('A script in the part ran.');
    }

    public function test_the_forms_the_script_leaves_alone_and_the_button_with_a_route_of_its_own_each_reach_their_route(): void
    {
        $html = (string) $this->get(self::PAGE)->getContent();
        $pages = self::part($html, 'inPlacePages');
        $this->assertStringContainsString('type="password"', $pages);
        $this->assertStringContainsString('data-mh-passkey="get"', $pages);
        $this->assertStringContainsString('formaction="'.self::PAGE.'/second"', $pages);

        $this->post(self::PAGE.'/plain', ['samplePassword' => 'not kept'])->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE);
        $this->assertStringContainsString('data-testid="done">Sent as a page of its own.</div>', (string) $this->get(self::PAGE)->getContent());
        $this->pressInPlace('second', [], 'inPlacePages')->assertNoContent();
        $this->assertStringContainsString('Sent last to the second route.', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlacePages'));
        $this->pressInPlace('first', [], 'inPlacePages')->assertNoContent();
        $this->assertStringContainsString('Sent last to the first route.', self::part((string) $this->get(self::PAGE)->getContent(), 'inPlacePages'));
    }

    public function test_the_component_page_leads_to_the_parts_that_act_in_place(): void
    {
        foreach (['/components', '/components/portal', '/components/admin'] as $path) {
            $html = (string) $this->get($path)->assertOk()->getContent();

            $this->assertStringContainsString('data-testid="inPlacePartsLink"', $html, $path);
            $this->assertStringContainsString('href="'.route('kit.inPlace').'"', $html, $path);
        }
    }

    public function test_the_parts_that_act_in_place_do_not_exist_in_production(): void
    {
        $previous = (string) getenv('MH_ENVIRONMENT');
        putenv('MH_ENVIRONMENT=production');
        $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = 'production';
        try {
            $app = $this->createApplication();
            $page = $app->make(Kernel::class)->handle(Request::create(self::PAGE));
            $send = $app->make(Kernel::class)->handle(Request::create(self::PAGE.'/checkIn', 'POST'));
        } finally {
            putenv('MH_ENVIRONMENT='.$previous);
            $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = $previous;
        }

        $this->assertSame(404, $page->getStatusCode());
        $this->assertNotSame(303, $send->getStatusCode());
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApi;
        $this->api->always('GET', self::ORGANIZATION, 200, ['etag' => '"re589248b5b43988a6ea409136ff37ecc"', 'name' => 'Sample organization', 'timeZone' => 'America/Chicago', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true]);
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
    }
}
