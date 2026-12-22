<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Support\Facades\Http;
use Psr\Clock\ClockInterface;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The roster's parts of the kit (resources/views/components): the roster's row in each state, with its
 * one button and More, a group under its heading, a person's sheet, the scan panel closed, open, and
 * under an answer in each tone, and the code panel in each of its four states; and their page in
 * the kit (/components/roster), with the address its sample forms send to.
 */
final class KitRosterTest extends TestCase
{
    private const string ORGANIZATION = '/api/v1/organization';

    private const string ZONE = 'America/Chicago';

    private ScriptedApi $api;

    public function test_a_row_not_here_yet_names_the_person_with_one_button_check_in_and_more(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" check-in="/roster/check-in" more="/roster/person" key="aSampleKey" />');

        $this->assertSeeInOrderIn($html, [
            '<li class="mh-roster__row" data-testid="rosterRow">',
            '<span class="mh-roster__name" data-testid="rosterRowName">Sample Person</span>',
            '<div class="mh-roster__aside">',
            '<form method="post" action="/roster/check-in" class="mh-roster__form" data-testid="rosterRowCheckIn" data-mh-target="'.ShowTeachingCard::ROSTER.'">',
            'name="_token"',
            '<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="aSampleKey">',
            '<button type="submit" class="btn btn-primary" data-mh-tour-target="checkIn">Check in<span class="visually-hidden"> Sample Person</span></button>',
            '</form>',
            '<a class="btn btn-outline-primary mh-roster__more" href="/roster/person" data-mh-modal data-mh-tour-target="rowMore" data-mh-target="'.ShowTeachingCard::ROSTER.'" data-testid="rosterRowMore"><span aria-hidden="true">&hellip;</span><span class="visually-hidden"> More for Sample Person</span></a>',
            '</li>',
        ]);
        $this->assertStringNotContainsString('_method', $html, 'Checking in is a plain POST.');
        foreach (['mh-roster__line', 'Not checked in', 'Mark completed', 'No-show', 'Undo', '<time', 'ID'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertSame(1, substr_count($html, '<button type="submit"'), 'One button on the row.');
    }

    public function test_a_row_without_a_key_carries_none(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" check-in="/roster/check-in" />');

        $this->assertStringNotContainsString(IdempotencyKeys::FIELD, $html);
    }

    public function test_the_line_of_a_person_not_here_says_their_guests_not_signed_yet_and_a_no_show_and_check_in_stays(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :guests="3" :signed="false" :no-show="true" check-in="/a" more="/m" />');

        $this->assertSeeInOrderIn($html, [
            '<span class="mh-roster__line" data-testid="rosterRowState">', '<span>with 3 guests</span>',
            '<span class="mh-roster__unsigned"><svg', 'Not signed yet</span>',
            '<span class="mh-roster__mark mh-roster__mark--absent"><svg', 'No-show</span>',
            'data-testid="rosterRowCheckIn"', 'Check in',
        ]);
        $this->assertStringContainsString('with 1 guest</span>', (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :guests="1" check-in="/a" />'));
    }

    public function test_a_person_waiting_to_sign_says_so_and_what_to_tell_them_with_nothing_to_press_but_more(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :signed="false" :arrived="true" check-in="/a" completion="/c" more="/m" />');

        $this->assertSeeInOrderIn($html, [
            '<li class="mh-roster__row mh-roster__row--waiting" data-testid="rosterRow">',
            '<span class="mh-roster__mark mh-roster__mark--waiting"><svg', 'Waiting for a signature</span>',
            '<span class="mh-roster__hint" data-testid="rosterRowHint">Ask them to sign it on their phone.</span>',
            'data-testid="rosterRowMore"',
        ]);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('Not signed yet', $html);
    }

    public function test_a_person_who_arrived_with_nothing_left_to_sign_is_offered_check_in_and_no_signing(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :arrived="true" check-in="/a" key="k" :signing="[\'action\' => \'/s\', \'key\' => \'\', \'permitted\' => true]" more="/m" />');

        $this->assertSeeInOrderIn($html, ['<li class="mh-roster__row" data-testid="rosterRow">', 'action="/a"', 'data-testid="rosterRowCheckIn"', 'Check in']);
        $this->assertStringNotContainsString('Show code to sign', $html);
        $this->assertStringNotContainsString('mh-roster__row--waiting', $html);
    }

    public function test_a_person_here_shows_the_time_in_green_on_the_right_and_their_guests_and_marks_in_the_line(): void
    {
        $at = $this->arrived();
        $shown = $at->setTimezone(new \DateTimeZone(self::ZONE))->format('g:i');
        $html = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :guests="3" :guests-present="2" :checked-in-at="$at" :late="true" :left-early="true" check-in="/a" more="/m" />', ['at' => $at]);

        $this->assertSeeInOrderIn($html, [
            '<span class="mh-roster__line" data-testid="rosterRowState">',
            '<span data-testid="rosterRowGuests">2 of 3 guests here</span>',
            '<span class="mh-roster__mark">Late</span>', '<span class="mh-roster__mark">Left early</span>',
            '<div class="mh-roster__aside">',
            '<span class="mh-roster__mark mh-roster__mark--in" data-testid="rosterRowTime"><svg', '<span class="visually-hidden">Checked in </span><time datetime="'.$at->format('Y-m-d\TH:i:s\Z').'">'.$shown.'</time></span>',
            'data-testid="rosterRowMore"',
        ]);
        $this->assertStringNotContainsString('<form', $html, 'A person here has no button but More.');
        $this->assertStringContainsString('3 guests here', (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :guests="3" :guests-present="3" :checked-in-at="$at" />', ['at' => $this->arrived()]));
    }

    public function test_where_the_page_offers_it_mark_completed_is_the_button_of_a_person_here_and_completed_is_pressed_and_undoes(): void
    {
        $at = ['at' => $this->arrived()];
        $mark = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :checked-in-at="$at" completion="/c" more="/m" />', $at);
        $done = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :checked-in-at="$at" :completed="true" completion="/c" more="/m" />', $at);
        $form = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :checked-in-at="$at" completion="/c" completion-form="/c/form" more="/m" />', $at);
        $notHere = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" check-in="/a" completion="/c" />');

        $this->assertSeeInOrderIn($mark, ['<span class="mh-roster__line" data-testid="rosterRowState">', '<time', '<form method="post" action="/c" class="mh-roster__form" data-testid="rosterRowCompletion" data-mh-target="'.ShowTeachingCard::ROSTER.'">', 'value="PUT"', '<button type="submit" class="btn btn-outline-primary" data-mh-tour-target="markCompleted">Mark completed<span class="visually-hidden"> for Sample Person</span></button>']);
        $this->assertStringNotContainsString('data-testid="rosterRowTime"', $mark, 'With a button on the right, the time is in the line.');
        $this->assertSeeInOrderIn($done, ['data-testid="rosterRowCompletion"', 'value="DELETE"', '<button type="submit" class="btn mh-btn--soft mh-roster__done" aria-pressed="true"><svg', 'Completed<span class="visually-hidden"> for Sample Person. Press to undo</span></button>']);
        $this->assertStringContainsString('<a class="btn btn-outline-primary" href="/c/form" data-mh-modal data-mh-target="'.ShowTeachingCard::ROSTER.'">Mark completed', $form);
        $this->assertStringNotContainsString('Mark completed', $notHere, 'A person not here is never marked completed.');
    }

    public function test_marks_that_can_no_longer_be_changed_are_words_with_completed_on_the_right_and_no_button_and_no_more(): void
    {
        $at = ['at' => $this->arrived()];
        $done = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :checked-in-at="$at" :completed="true" :late="true" :editable="false" check-in="/a" completion="/c" more="/m" />', $at);
        $absent = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" :no-show="true" :editable="false" check-in="/a" completion="/c" more="/m" />');

        $this->assertSeeInOrderIn($done, ['<time', '<span class="mh-roster__mark">Late</span>', '<span class="mh-roster__mark mh-roster__mark--done" data-testid="rosterRowCompleted"><svg', 'Completed</span>']);
        $this->assertStringContainsString('No-show</span>', $absent);
        foreach ([$done, $absent] as $html) {
            $this->assertStringNotContainsString('<form', $html);
            $this->assertStringNotContainsString('<button', $html);
            $this->assertStringNotContainsString('rosterRowMore', $html);
        }
    }

    public function test_a_photo_stands_before_the_name_with_its_size_and_nothing_stands_in_its_place_without_one(): void
    {
        $with = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" photo="/photo" :photo-width="96" :photo-height="96" check-in="/a" />');
        $without = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" check-in="/a" />');

        $this->assertSeeInOrderIn($with, ['<li class="mh-roster__row mh-roster__row--photo"', '<img class="mh-roster__photo" src="/photo"', 'width="96"', 'height="96"', 'alt="" loading="lazy" data-testid="rosterRowPhoto">', 'Sample Person']);
        $this->assertStringNotContainsString('<img', $without);
    }

    public function test_the_photo_is_a_link_the_modal_opens_only_where_the_page_gives_the_address_of_the_photo_drawn_large(): void
    {
        $linked = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" photo="/photo" photo-href="/large" check-in="/a" />');
        $plain = (string) $this->blade('<x-feature::sessions.roster.row name="Sample Person" photo="/photo" check-in="/a" />');

        $this->assertSeeInOrderIn($linked, ['<a class="mh-roster__photo-link" href="/large" data-mh-modal data-mh-page aria-label="Photo of Sample Person" data-testid="rosterRowPhotoLink">', '<img class="mh-roster__photo" src="/photo"', '</a>', 'Sample Person']);
        $this->assertStringContainsString('<img class="mh-roster__photo" src="/photo"', $plain);
        $this->assertStringNotContainsString('mh-roster__photo-link', $plain);
    }

    public function test_a_name_is_escaped_wherever_the_row_writes_it(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.roster.row name="<b>Sample</b>" check-in="/a" more="/m" />');

        $this->assertStringNotContainsString('<b>', $html);
        $this->assertSame(3, substr_count($html, '&lt;b&gt;Sample&lt;/b&gt;'));
    }

    public function test_the_roster_is_a_list_named_for_a_screen_reader_and_a_group_stands_under_its_heading_with_its_count(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.roster label="Registered for a sample class"><x-feature::sessions.roster.row name="Sample Person" check-in="/a" /></x-feature::sessions.roster>');
        $group = (string) $this->blade('<x-feature::sessions.roster heading="Not here yet" :count="2" testid="notHereYet"><x-feature::sessions.roster.row name="Sample Person" check-in="/a" /></x-feature::sessions.roster>');

        $this->assertMatchesRegularExpression('#^<ul class="mh-roster" aria-label="Registered for a sample class" data-testid="roster">\s*<li class="mh-roster__row"#', trim($html));
        $this->assertSeeInOrderIn($group, ['<section class="mh-roster-group" aria-labelledby="notHereYetHeading" data-testid="notHereYetGroup" data-mh-tour-target="notHereYetGroup">', '<h2 class="mh-roster-group__heading" id="notHereYetHeading">Not here yet (2)</h2>', '<ul class="mh-roster" aria-labelledby="notHereYetHeading" data-testid="notHereYet">', 'Sample Person']);
    }

    public function test_the_sheet_draws_its_marks_the_guests_with_fewer_and_more_and_each_act_as_a_full_width_form_carrying_where_it_came_from(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.roster.sheet name="Sample Person" line="Checked in 9:52." back="/roster" :guests="$guests" :acts="$acts" />', [
            'guests' => ['present' => 3, 'of' => 3, 'action' => '/check-in'],
            'acts' => [
                ['words' => 'Late', 'action' => '/check-in', 'method' => 'PATCH', 'fields' => ['late' => '0'], 'testid' => 'Late', 'pressed' => true],
                ['words' => 'Undo check-in', 'action' => '/check-in', 'method' => 'DELETE', 'fields' => [], 'testid' => 'UndoCheckIn'],
            ],
        ]);

        $this->assertSeeInOrderIn($html, [
            '<section class="mh-modal-page mh-roster-sheet" data-mh-modal-body data-mh-modal-title="Sample Person"', 'data-mh-modal-stays>',
            '<h1 class="mh-modal__title" id="rosterSheetTitle">Sample Person</h1>', 'Checked in 9:52.',
            'data-testid="rosterSheetGuests"', 'Guests here: 3 of 3',
            'data-testid="rosterSheetGuestsFewer"', 'value="PATCH"', 'name="guestsPresent" value="2"', 'name="fromSheet" value="1"', 'Fewer',
            'data-testid="rosterSheetLate"', 'value="PATCH"', 'name="late" value="0"', 'name="fromSheet" value="1"', 'aria-pressed="true"', 'Late</button>',
            'data-testid="rosterSheetUndoCheckIn"', 'value="DELETE"', 'name="fromSheet" value="1"', '<button type="submit" class="btn btn-outline-primary w-100">Undo check-in</button>',
            '<a class="btn btn-link" href="/roster" data-mh-modal-close data-testid="rosterSheetClose">Close</a>',
        ]);
        $this->assertStringNotContainsString('rosterSheetGuestsMore', $html, 'No More where every guest is here.');
    }

    public function test_the_rows_buttons_are_a_thumbs_height_their_words_never_wrap_and_the_card_stands_in_two_columns_from_62rem(): void
    {
        $sheet = (string) file_get_contents(public_path('assets/app.css'));

        $this->assertMatchesRegularExpression('#:root \{[^}]*--mh-control: 2\.75rem;#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-roster__aside \.btn \{\s*min-height: var\(--mh-control\);\s*white-space: nowrap;\s*\}#', $sheet, 'No words run out of a button.');
        $this->assertMatchesRegularExpression('#\.btn\.mh-roster__more \{\s*min-width: var\(--mh-control\);#', $sheet);
        $this->assertMatchesRegularExpression('#@media \(min-width: 62rem\) \{\s*\.mh-teach \{\s*grid-template-columns: 22rem minmax\(0, 1fr\);#', $sheet);
        $this->assertMatchesRegularExpression('#\.btn\.mh-scan__button \{[^}]*min-height: 3\.25rem;#', $sheet);
    }

    public function test_the_scan_panel_closed_is_its_wide_button_its_hidden_view_and_an_empty_live_line(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.scan-panel id="scan"><span>The view</span></x-feature::sessions.scan-panel>');

        $this->assertSeeInOrderIn($html, [
            '<div class="mh-scan" data-testid="scanPanel">',
            '<button type="button" class="btn btn-primary w-100 mh-scan__button" aria-controls="scanView" aria-expanded="false" data-testid="scanPanelButton"><svg aria-hidden="true" focusable="false"',
            'icon-tabler-qrcode',
            '</svg>', ' Scan a code</button>',
            '<div class="mh-scan__view" id="scanView" data-testid="scanPanelView"  hidden ><span>The view</span></div>',
            '<p class="mh-scan__answer" role="status" data-testid="scanPanelAnswer"></p>',
        ]);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<form', $html, 'The panel sends nothing.');
    }

    public function test_the_scan_panel_open_shows_its_view_and_says_so(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.scan-panel id="scan" :open="true"><span>The view</span></x-feature::sessions.scan-panel>');

        $this->assertStringContainsString('aria-expanded="true"', $html);
        $this->assertMatchesRegularExpression('#<div class="mh-scan__view" id="scanView" data-testid="scanPanelView"\s*><span>The view</span></div>#', $html);
        $this->assertStringContainsString('<p class="mh-scan__answer" role="status" data-testid="scanPanelAnswer"></p>', $html);
    }

    public function test_the_scan_panel_naming_a_form_has_a_button_that_submits_it_and_no_view(): void
    {
        $html = (string) $this->blade('<x-feature::sessions.scan-panel id="scan" form="pageScan"><span>The view</span></x-feature::sessions.scan-panel>');

        $this->assertStringContainsString('<button type="submit" class="btn btn-primary w-100 mh-scan__button" form="pageScan" data-testid="scanPanelButton">', $html);
        $this->assertStringNotContainsString('aria-expanded', $html);
        $this->assertStringNotContainsString('mh-scan__view', $html);
        $this->assertStringContainsString('<p class="mh-scan__answer" role="status" data-testid="scanPanelAnswer"></p>', $html);
    }

    public function test_each_answer_is_drawn_in_its_tone_with_its_icon_and_its_word_before_the_servers_sentence(): void
    {
        foreach (['Accepted' => ['accepted', 'circle-check', 'Accepted'], 'Warning' => ['warning', 'alert-triangle', 'Warning'], 'Refused' => ['refused', 'circle-x', 'Not accepted']] as $case => [$class, $icon, $word]) {
            $html = (string) $this->blade('<x-feature::sessions.scan-panel :open="true" answer="A sentence of the server\'s." :tone="\App\Enums\ScanTone::'.$case.'" />');

            $this->assertSeeInOrderIn($html, [
                '<p class="mh-scan__answer mh-scan__answer--'.$class.'" role="status" data-testid="scanPanelAnswer"><svg aria-hidden="true" focusable="false"',
                'icon-tabler-'.$icon,
                '</svg>', ' <span class="mh-scan__word visually-hidden">'.$word.':</span> A sentence of the server&#039;s.</p>',
            ]);
        }
    }

    public function test_an_answer_with_no_tone_or_a_tone_with_no_answer_is_not_drawn(): void
    {
        $noTone = (string) $this->blade('<x-feature::sessions.scan-panel answer="A sentence." />');
        $noAnswer = (string) $this->blade('<x-feature::sessions.scan-panel :tone="\App\Enums\ScanTone::Refused" />');

        $this->assertStringNotContainsString('A sentence.', $noTone);
        foreach ([$noTone, $noAnswer] as $html) {
            $this->assertStringContainsString('<p class="mh-scan__answer" role="status" data-testid="scanPanelAnswer"></p>', $html);
        }
    }

    public function test_the_code_panel_open_is_its_square_place_its_list_of_four_and_its_two_buttons_naming_the_pages_forms(): void
    {
        $html = (string) $this->blade('<x-code-panel :state="\App\Enums\CodePanelState::Open" new-code-form="pageNewCode" close-form="pageClose"><span>The drawing</span></x-code-panel>');

        $this->assertSeeInOrderIn($html, [
            '<div class="mh-code mh-code--open" data-testid="codePanel">',
            '<p class="mh-code__status visually-hidden" role="status" data-testid="codePanelStatus"><span class="mh-code__word">Open</span></p>',
            '<div class="mh-code__body">',
            '<div class="mh-code__place" data-testid="codePanelPlace"><span>The drawing</span></div>',
            '<ol class="mh-code__steps" data-testid="codePanelSteps">',
            '<li>They scan this code with their phone.</li>',
            '<li>They register and pay there.</li>',
            '<li>Once paid, their name is on the roster. Check them in.</li>',
            '<li>One person, and the people they register with them. The code lasts 10 minutes.</li>',
            '</ol>',
            '<div class="mh-code__actions">',
            '<button type="submit" class="btn btn-outline-primary" form="pageNewCode" data-testid="codePanelNewCode">New code</button>',
            '<button type="submit" class="btn btn-outline-primary" form="pageClose" data-testid="codePanelClose">Close</button>',
        ]);
        $this->assertSame(4, substr_count($html, '<li>'));
        $this->assertSame(2, substr_count($html, '<button '));
        foreach (['<script', '<form', '<svg', '<canvas', '<img'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, 'The panel sends nothing and draws no code.');
        }
    }

    public function test_the_code_panel_says_the_minutes_the_page_gives_draws_new_code_plain_and_no_close_where_no_form_is_named(): void
    {
        $html = (string) $this->blade('<x-code-panel :minutes="15"><span>The drawing</span></x-code-panel>');

        $this->assertStringContainsString('<li>One person, and the people they register with them. The code lasts 15 minutes.</li>', $html);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-primary" data-testid="codePanelNewCode">New code</button>', $html);
        $this->assertStringNotContainsString('data-testid="codePanelClose"', $html, 'Close is drawn only where the page names the form it sends.');
        $this->assertStringNotContainsString(' form="', $html);
    }

    public function test_each_later_state_of_the_code_panel_is_one_live_line_with_its_icon_and_its_word_and_no_code(): void
    {
        $states = [
            'Paying' => ['paying', 'hourglass', 'Paying', 'A person is paying.'],
            'Used' => ['used', 'circle-check', 'Used', '&lt;b&gt;Sample&lt;/b&gt; Person is on the roster. Check them in.'],
            'Ended' => ['ended', 'hourglass-off', 'Ended', 'The code ran out. Nobody used it.'],
        ];
        foreach ($states as $case => [$class, $icon, $word, $line]) {
            $html = (string) $this->blade('<x-code-panel testid="panel" :state="\App\Enums\CodePanelState::'.$case.'" name="<b>Sample</b> Person" let-in-form="pageLetIn"><span>The drawing</span></x-code-panel>');

            $this->assertSeeInOrderIn($html, [
                '<div class="mh-code mh-code--'.$class.'" data-testid="panel">',
                '<p class="mh-code__status" role="status" data-testid="panelStatus"><svg aria-hidden="true" focusable="false"',
                'icon-tabler-'.$icon,
                '</svg>', ' <span class="mh-code__word visually-hidden">'.$word.':</span> '.$line.'</p>',
            ], $case);
            foreach (['The drawing', 'mh-code__place', 'mh-code__steps', '<b>'] as $absent) {
                $this->assertStringNotContainsString($absent, $html, $case);
            }
        }
    }

    public function test_a_person_paying_and_a_code_used_offer_to_let_someone_else_in_a_code_ended_a_new_code_and_with_no_form_named_neither_offers_anything(): void
    {
        $paying = (string) $this->blade('<x-code-panel :state="\App\Enums\CodePanelState::Paying" new-code-form="a" close-form="b" let-in-form="pageLetIn" />');

        $this->assertStringContainsString('<div class="mh-code__actions">', $paying);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="pageLetIn" data-testid="codePanelLetIn">Add another walk-in</button>', $paying);
        $this->assertSame(1, substr_count($paying, '<button '));
        $used = (string) $this->blade('<x-code-panel :state="\App\Enums\CodePanelState::Used" new-code-form="a" close-form="b" let-in-form="c" />');
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="c" data-testid="codePanelLetIn">Add another walk-in</button>', $used);
        $this->assertSame(1, substr_count($used, '<button '));
        $signed = (string) $this->blade('<x-code-panel :state="\App\Enums\CodePanelState::Used" new-code-form="a" close-form="b" />');
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="a" data-testid="codePanelNewCode">New code</button>', $signed, 'With no form to let someone in, a code signed offers a new one.');
        $ended = (string) $this->blade('<x-code-panel :state="\App\Enums\CodePanelState::Ended" new-code-form="a" close-form="b" let-in-form="c" />');
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary" form="a" data-testid="codePanelNewCode">New code</button>', $ended);
        $this->assertSame(1, substr_count($ended, '<button '));
        foreach (['Used', 'Ended'] as $case) {
            $html = (string) $this->blade('<x-code-panel :state="\App\Enums\CodePanelState::'.$case.'" close-form="b" />');

            $this->assertStringNotContainsString('<button', $html, $case);
            $this->assertStringNotContainsString('mh-code__actions', $html, $case);
        }
    }

    public function test_the_code_is_on_white_with_a_quiet_zone_beside_its_list_in_a_wide_panel_with_a_thumbs_height_of_button(): void
    {
        $sheet = (string) file_get_contents(public_path('assets/app.css'));

        $this->assertMatchesRegularExpression('#\.mh-code \{[^}]*container-type: inline-size;#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-code__place \{[^}]*width: 100%;[^}]*max-width: 16rem;[^}]*aspect-ratio: 1;[^}]*padding: 1rem;[^}]*background: \#fff;#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-code__body \{\s*display: grid;\s*gap: 1rem;\s*\}#', $sheet, 'Narrow, the list stands under the code.');
        $this->assertMatchesRegularExpression('#@container \(min-width: 30rem\) \{\s*\.mh-code__body \{\s*grid-template-columns: 14rem minmax\(0, 1fr\);#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-code__actions \.btn \{\s*min-height: var\(--mh-control\);\s*\}#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-code__actions \{[^}]*grid-auto-columns: minmax\(0, 1fr\);#', $sheet, 'The buttons share the row at 360 pixels and never push it wider.');
    }

    public function test_the_kit_page_draws_each_state_of_each_part_under_the_policy_with_nothing_inline(): void
    {
        $response = $this->get('/components/roster')->assertOk();
        $html = (string) $response->getContent();
        $send = route('kit.roster.send', [], false);

        $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        $this->assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        $this->assertStringContainsString('<body class="mh-portal mh-area-member" data-mh-layout="', $html);
        $this->assertStringContainsString('href="https://source.mh.test/makerhome"', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSeeInOrderIn($html, [
            'data-testid="scanParts"',
            'data-testid="sampleScanClosed"', 'aria-expanded="false"',
            'data-testid="sampleScanOpen"', 'The camera\'s view',
            'data-testid="sampleScanAccepted"', 'mh-scan__answer--accepted', 'Sample Person is checked in.',
            'data-testid="sampleScanWarning"', 'mh-scan__answer--warning', 'already checked in',
            'data-testid="sampleScanRefused"', 'mh-scan__answer--refused', 'This code is too old.',
            '<form id="sampleScanSend" method="post" action="'.$send.'" data-mh-target="scanParts">', 'data-testid="sampleScanForm"', 'form="sampleScanSend"',
            'data-testid="codeParts"',
            '<form id="sampleCodeNewCode" method="post" action="'.$send.'" data-mh-target="codeParts">', '<form id="sampleCodeClose" method="post" action="'.$send.'" data-mh-target="codeParts">', 'value="DELETE"', '<form id="sampleCodeLetIn" method="post" action="'.$send.'" data-mh-target="codeParts">',
            'data-testid="sampleCodeOpen"', 'data-testid="sampleCodeOpenPlace"', 'The code</span>', 'The code lasts 10 minutes.', 'form="sampleCodeNewCode"', 'form="sampleCodeClose"',
            'data-testid="sampleCodePaying"', 'A person is paying.', 'form="sampleCodeLetIn"',
            'data-testid="sampleCodeUsed"', 'Sample Person is on the roster. Check them in.',
            'data-testid="sampleCodeEnded"', 'The code ran out. Nobody used it.',
            'data-testid="sampleSigningOpen"', '<li>They scan this code with their phone.</li>', '<li>They read Shop safety agreement and sign it there.</li>',
            '<li>Once signed, they&#039;re checked in.</li>', '<li>For A Third Person only. The code lasts 10 minutes.</li>', 'form="sampleCodeNewCode"', 'form="sampleCodeClose"',
            'data-testid="sampleSigningUsed"', 'A Third Person signed and is checked in.',
            'data-testid="sampleSigningEnded"', 'The code ran out. A Third Person hasn&#039;t signed.',
            'data-testid="liveScan"',
            'data-testid="rosterParts"',
            'data-testid="sampleWaitingGroupGroup"', 'Waiting for a signature (3)', 'data-testid="sampleRowArrived"', 'Waiting for a signature</span>', 'Ask them to sign it on their phone.', 'Show code',
            'data-testid="sampleRowLinkSent"', 'Link sent to s•••@e•••.com at 9:58', 'Show code',
            'data-testid="sampleRowSigningNoPermission"', 'disabled title="You do not have permission for this."', 'Show code<span class="visually-hidden">, You do not have permission for this.</span>',
            'data-testid="sampleRosterGroup"', 'Not here yet (5)',
            'data-testid="sampleRowWaiting"', 'Check in',
            'data-testid="sampleRowGuests"', 'with 2 guests', 'aria-label="2 messages with Another Person" data-mh-unread="true"',
            'data-testid="sampleRowUnsigned"', 'Not signed yet',
            'data-testid="sampleRowPhoto"', 'mh-roster__photo',
            'data-testid="sampleRowNoShow"', 'No-show</span>', 'Check in',
            'data-testid="sampleHereGroupGroup"', 'Here (5)',
            'data-testid="sampleRowCheckedIn"', '3 guests here', '<time',
            'data-testid="sampleRowGuestsSome"', '1 of 2 guests here', 'Late',
            'data-testid="sampleRowMarkCompleted"', 'Mark completed',
            'data-testid="sampleRowCompleted"', 'Left early', 'aria-pressed="true"', 'Completed',
            'data-testid="sampleRowLockedDone"', 'mh-roster__photo', '<time', 'Completed</span>',
            'data-testid="sampleLockedGroupGroup"', 'Did not come (1)', 'data-testid="sampleRowLockedNoShow"', 'No-show</span>',
            'id="sampleSheet"', 'data-testid="sampleSheet"', 'Guests here: 1 of 2', 'Fewer', 'More', 'Late</button>', 'Left early</button>', 'Undo check-in</button>',
            'id="sampleWaitingSheet"', 'data-testid="sampleWaitingSheetEmailLink"', 'Email the link', 'Send to s•••@e•••.com', 'Their parent or guardian on record gets it too.',
            'Or another email address', 'Send</button>', 'Undo arrival</button>',
        ]);
        $this->assertSame(11, substr_count($html, 'href="'.route('kit.roster', [], false).'#sampleSheet" data-mh-modal'), 'Each row that can be changed opens the sample sheet.');
        $this->assertSame(18, substr_count($html, 'action="'.$send.'"'), 'Every form of the rows that can be changed, of the two sheets, the code panel\'s three and the scan panel\'s one, sends to the kit\'s own address.');
        $this->assertSame(2, substr_count($html, 'href="'.route('kit.roster', [], false).'#codeParts" data-mh-modal'), 'Show code on the two rows that may press it is a link, to the code panels\' samples.');
    }

    public function test_a_sample_rows_form_keeps_nothing_and_comes_back_to_the_page(): void
    {
        foreach (['post', 'put', 'patch', 'delete'] as $verb) {
            $this->{$verb}('/components/roster/sample')->assertStatus(303)->assertRedirect(route('kit.roster'));
        }
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'A sample row\'s form calls nothing.');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApi;
        $this->api->always('GET', self::ORGANIZATION, 200, ['etag' => '"rccde0d9434f0c18fa57bf35351458028"', 'name' => 'Sample organization', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
    }

    /**
     * A moment of a check-in: today on the clock the test is given, at an hour the organization's time
     * zone moves.
     */
    private function arrived(): \DateTimeImmutable
    {
        $now = \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now())->setTimezone(new \DateTimeZone('UTC'));
        $arrived = $now->setTime(23, 42);
        $this->assertNotSame($arrived->format('g:i'), $arrived->setTimezone(new \DateTimeZone(self::ZONE))->format('g:i'), 'The zone moves the time, so the test would see it ignored.');

        return $arrived;
    }

    /**
     * Assert that the markup holds each text, in order, as it is written.
     *
     * @param  string  $html  The page or part.
     * @param  list<string>  $texts  The texts, in the order they must stand.
     * @param  string  $where  What is being looked at, for the message.
     */
    private function assertSeeInOrderIn(string $html, array $texts, string $where = ''): void
    {
        $from = 0;
        foreach ($texts as $text) {
            $at = strpos($html, $text, $from);
            $this->assertNotFalse($at, trim($where.' The markup holds "'.$text.'" after what came before it.'));
            $from = $at + strlen($text);
        }
    }
}
