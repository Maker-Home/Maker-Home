<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Psr\Clock\ClockInterface;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The roster's parts of the kit (resources/views/components): the roster's row in each state, with
 * its two forms, the scan panel closed, open, and under an answer in each tone, and the code panel in
 * each of its four states; and their page in
 * the kit (/components/roster), with the address its sample forms send to.
 */
final class KitRosterTest extends TestCase
{
    private const string ORGANIZATION = '/api/v1/organization';

    private const string ZONE = 'America/Chicago';

    private ScriptedApi $api;

    public function test_a_row_not_checked_in_names_the_person_and_offers_check_in_and_mark_completed_as_two_forms(): void
    {
        $html = (string) $this->blade('<x-roster.row name="Sample Person" check-in="/roster/checkIn" completion="/roster/completion" key="aSampleKey" />');

        $this->assertSeeInOrderIn($html, [
            '<li class="mh-roster__row" data-testid="rosterRow">',
            '<span class="mh-roster__name" data-testid="rosterRowName">Sample Person</span>',
            '<p class="mh-roster__state" data-testid="rosterRowState">',
            '<span class="mh-roster__mark">Not checked in</span>',
            '<form method="post" action="/roster/checkIn" class="mh-roster__form" data-testid="rosterRowCheckIn">',
            'name="_token"',
            '<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="aSampleKey">',
            '<button type="submit" class="btn btn-primary w-100">Check in<span class="visually-hidden"> Sample Person</span></button>',
            '</form>',
            '<form method="post" action="/roster/completion" class="mh-roster__form" data-testid="rosterRowCompletion">',
            'name="_token"',
            '<input type="hidden" name="_method" value="PUT">',
            '<button type="submit" class="btn btn-outline-primary w-100" disabled>Mark completed<span class="visually-hidden"> for Sample Person</span></button>',
            '</form>',
            '</li>',
        ]);
        $checkIn = self::between($html, 'data-testid="rosterRowCheckIn"', '</form>');
        $this->assertStringNotContainsString('_method', $checkIn, 'Checking in is a plain POST.');
        foreach (['mh-roster__line', 'Checked in', 'Completed', 'Undo', '<time'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertSame(2, substr_count($html, '<form '));
        $this->assertSame(2, substr_count($html, '<button type="submit"'));
    }

    public function test_a_row_without_a_key_carries_none(): void
    {
        $html = (string) $this->blade('<x-roster.row name="Sample Person" check-in="/roster/checkIn" completion="/roster/completion" />');

        $this->assertStringNotContainsString(IdempotencyKeys::FIELD, $html);
    }

    public function test_the_line_under_the_name_says_the_guests_and_a_waiver_not_signed_with_its_icon(): void
    {
        $one = (string) $this->blade('<x-roster.row name="Sample Person" :guests="1" check-in="/a" completion="/b" />');
        $two = (string) $this->blade('<x-roster.row name="Sample Person" :guests="2" :waiver-signed="false" check-in="/a" completion="/b" />');
        $waiver = (string) $this->blade('<x-roster.row name="Sample Person" :waiver-signed="false" check-in="/a" completion="/b" />');

        $this->assertSeeInOrderIn($one, ['<span class="mh-roster__name" data-testid="rosterRowName">Sample Person</span>', '<span class="mh-roster__line">', '<span>1 guest</span>', '</span>', 'mh-roster__state']);
        $this->assertStringNotContainsString('Waiver not signed', $one);
        $this->assertSeeInOrderIn($two, ['<span class="mh-roster__line">', '<span>2 guests</span>', '<span class="mh-roster__waiver"><svg aria-hidden="true" focusable="false"', 'icon-tabler-alert-triangle', '</svg>', ' Waiver not signed</span>', 'mh-roster__state']);
        $this->assertStringContainsString('Waiver not signed', $waiver);
        $this->assertStringNotContainsString('guest', $waiver);
    }

    public function test_the_id_check_step_needed_says_so_in_the_waivers_colour_and_icon_and_leads_to_check_id(): void
    {
        $html = (string) $this->blade('<x-roster.row name="Sample Person" :identity-checked="false" identity-check="/roster/identityCheck" orientation-photo="/roster/photo" check-in="/a" completion="/b" />');

        $this->assertSeeInOrderIn($html, [
            '<span class="mh-roster__name" data-testid="rosterRowName">Sample Person</span>',
            '<span class="mh-roster__line">',
            '<span class="mh-roster__step mh-roster__step--needed" data-testid="rosterRowId">',
            '<span class="mh-roster__mark"><svg aria-hidden="true" focusable="false"', 'icon-tabler-alert-triangle', '</svg>', ' ID not checked</span>',
            '<a class="btn btn-sm mh-roster__small btn-outline-primary" href="/roster/identityCheck" data-mh-modal data-testid="rosterRowCheckId">Check ID<span class="visually-hidden"> for Sample Person</span></a>',
            'mh-roster__state',
        ]);
        $this->assertStringNotContainsString('/roster/photo', $html);
        $sheet = (string) file_get_contents(public_path('assets/app.css'));
        $this->assertMatchesRegularExpression('#\.mh-roster__step--needed \.mh-roster__mark \{\s*color: var\(--tblr-warning\);#', $sheet, 'In the colour of "Waiver not signed".');
        $this->assertMatchesRegularExpression('#\.mh-roster__step--done \.mh-roster__mark \{\s*color: var\(--tblr-success\);#', $sheet, 'In the colour of a thing done.');
    }

    public function test_the_id_check_step_done_says_so_and_leads_to_photo_and_a_row_that_asks_none_says_nothing(): void
    {
        $done = (string) $this->blade('<x-roster.row name="Sample Person" :identity-checked="true" identity-check="/roster/identityCheck" orientation-photo="/roster/photo" check-in="/a" completion="/b" />');
        $none = (string) $this->blade('<x-roster.row name="Sample Person" identity-check="/roster/identityCheck" orientation-photo="/roster/photo" check-in="/a" completion="/b" />');
        $locked = (string) $this->blade('<x-roster.row name="Sample Person" :identity-checked="false" :editable="false" identity-check="/roster/identityCheck" check-in="/a" completion="/b" />');

        $this->assertSeeInOrderIn($done, [
            '<span class="mh-roster__step mh-roster__step--done" data-testid="rosterRowId">',
            'icon-tabler-circle-check', ' ID checked</span>',
            '<a class="btn btn-sm mh-roster__small btn-outline-secondary" href="/roster/photo" data-mh-modal data-testid="rosterRowOrientationPhoto">Photo<span class="visually-hidden"> for Sample Person</span></a>',
        ]);
        $this->assertStringNotContainsString('/roster/identityCheck', $done);
        $this->assertStringNotContainsString('ID ', $none);
        $this->assertStringNotContainsString('mh-roster__line', $none);
        $this->assertStringContainsString('ID not checked', $locked);
        $this->assertStringNotContainsString('<a ', $locked, 'Marks that can no longer be changed lead nowhere.');
    }

    public function test_guests_not_checked_in_are_counted_and_checked_in_are_said_here_with_a_button_each_way_where_it_has_somewhere_to_go(): void
    {
        $arrived = ['arrived' => $this->app->make(ClockInterface::class)->now()];
        $before = (string) $this->blade('<x-roster.row name="Sample Person" :guests="3" :guests-present="3" guests-change="/roster/change" check-in="/a" completion="/b" />');
        $none = (string) $this->blade('<x-roster.row name="Sample Person" :guests="3" :guests-present="0" :checked-in-at="$arrived" guests-change="/roster/change" check-in="/a" completion="/b" />', $arrived);
        $some = (string) $this->blade('<x-roster.row name="Sample Person" :guests="3" :guests-present="2" :checked-in-at="$arrived" guests-change="/roster/change" check-in="/a" completion="/b" />', $arrived);
        $all = (string) $this->blade('<x-roster.row name="Sample Person" :guests="3" :guests-present="3" :checked-in-at="$arrived" guests-change="/roster/change" check-in="/a" completion="/b" />', $arrived);
        $fixed = (string) $this->blade('<x-roster.row name="Sample Person" :guests="3" :guests-present="2" :checked-in-at="$arrived" check-in="/a" completion="/b" />', $arrived);

        $this->assertStringContainsString('<span>3 guests</span>', $before);
        $this->assertStringNotContainsString('Guests here', $before);
        $this->assertStringNotContainsString('/roster/change', $before);
        $this->assertSeeInOrderIn($some, [
            '<span class="mh-roster__guests" data-testid="rosterRowGuests">', '<span>Guests here: 2 of 3</span>',
            '<form method="post" action="/roster/change" class="mh-roster__form" data-testid="rosterRowGuestsFewer">',
            '<input type="hidden" name="_method" value="PATCH">', '<input type="hidden" name="guestsPresent" value="1">',
            '<button type="submit" class="btn btn-sm btn-outline-secondary mh-roster__small"><span aria-hidden="true">−</span><span class="visually-hidden">One guest fewer for Sample Person</span></button>',
            '<form method="post" action="/roster/change" class="mh-roster__form" data-testid="rosterRowGuestsMore">',
            '<input type="hidden" name="guestsPresent" value="3">',
            '<span class="visually-hidden">One guest more for Sample Person</span>',
        ]);
        $this->assertStringContainsString('Guests here: 0 of 3', $none);
        $this->assertStringNotContainsString('One guest fewer', $none, 'None here goes no lower.');
        $this->assertStringContainsString('name="guestsPresent" value="1"', $none);
        $this->assertStringContainsString('Guests here: 3 of 3', $all);
        $this->assertStringNotContainsString('One guest more', $all, 'Every guest here goes no higher.');
        $this->assertStringContainsString('name="guestsPresent" value="2"', $all);
        $this->assertStringContainsString('Guests here: 2 of 3', $fixed);
        $this->assertStringNotContainsString('guestsPresent', $fixed, 'Where the page gives no address, no button is drawn.');
    }

    public function test_a_row_checked_in_shows_the_time_in_the_organizations_zone_and_offers_undo_as_a_delete(): void
    {
        $now = \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now())->setTimezone(new \DateTimeZone('UTC'));
        $arrived = $now->setTime(23, 42);
        $shown = $arrived->setTimezone(new \DateTimeZone(self::ZONE))->format('g:i A');
        $this->assertNotSame($arrived->format('g:i A'), $shown, 'The zone moves the time, so the test would see it ignored.');

        $html = (string) $this->blade('<x-roster.row name="Sample Person" :checked-in-at="$arrived" check-in="/roster/checkIn" completion="/roster/completion" key="aSampleKey" />', ['arrived' => $arrived]);

        $this->assertSeeInOrderIn($html, [
            '<span class="mh-roster__mark mh-roster__mark--in"><svg aria-hidden="true" focusable="false"',
            'icon-tabler-circle-check',
            '</svg>', ' Checked in <time datetime="'.$arrived->format('Y-m-d\TH:i:s\Z').'">'.$shown.'</time></span>',
            '<form method="post" action="/roster/checkIn"',
            '<input type="hidden" name="_method" value="DELETE">',
            '<button type="submit" class="btn btn-outline-secondary w-100">Undo<span class="visually-hidden"> check-in for Sample Person</span></button>',
            '<form method="post" action="/roster/completion"',
            '<input type="hidden" name="_method" value="PUT">',
            'Mark completed',
        ]);
        $this->assertStringNotContainsString('Not checked in', $html);
        $this->assertStringNotContainsString(IdempotencyKeys::FIELD, $html, 'Undoing makes no record, so it carries no key.');
    }

    public function test_a_row_completed_says_so_and_offers_undo_as_a_delete(): void
    {
        $html = (string) $this->blade('<x-roster.row name="Sample Person" :completed="true" check-in="/roster/checkIn" completion="/roster/completion" />');

        $this->assertSeeInOrderIn($html, [
            '<span class="mh-roster__mark">Not checked in</span>',
            '<span class="mh-roster__mark mh-roster__mark--done"><svg aria-hidden="true" focusable="false"',
            '</svg>', ' Completed</span>',
            'Check in<span class="visually-hidden"> Sample Person</span>',
            '<form method="post" action="/roster/completion"',
            '<input type="hidden" name="_method" value="DELETE">',
            '<button type="submit" class="btn btn-outline-secondary w-100">Undo<span class="visually-hidden"> completed for Sample Person</span></button>',
        ]);
        $this->assertStringNotContainsString('Mark completed', $html);
    }

    public function test_mark_completed_is_disabled_until_the_person_is_checked_in(): void
    {
        $waiting = (string) $this->blade('<x-roster.row name="Sample Person" check-in="/a" completion="/b" />');
        $arrived = (string) $this->blade('<x-roster.row name="Sample Person" :checked-in-at="$arrived" check-in="/a" completion="/b" />', ['arrived' => $this->app->make(ClockInterface::class)->now()]);

        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary w-100" disabled>Mark completed', $waiting);
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary w-100" >Mark completed', $arrived);
        $this->assertStringNotContainsString('disabled', $arrived);
    }

    public function test_a_photo_stands_before_the_name_with_its_size_and_nothing_stands_in_its_place_without_one(): void
    {
        $with = (string) $this->blade('<x-roster.row name="Sample Person" photo="/photo/one" :photo-width="96" :photo-height="96" check-in="/a" completion="/b" />');
        $without = (string) $this->blade('<x-roster.row name="Sample Person" check-in="/a" completion="/b" />');

        $this->assertMatchesRegularExpression('#^<li class="mh-roster__row mh-roster__row--photo" data-testid="rosterRow">\s*<img class="mh-roster__photo" src="/photo/one"\s+width="96"\s+height="96"\s+alt="" loading="lazy" data-testid="rosterRowPhoto">\s*<div class="mh-roster__who">#', trim($with));
        $this->assertMatchesRegularExpression('#^<li class="mh-roster__row" data-testid="rosterRow">\s*<div class="mh-roster__who">#', trim($without));
    }

    public function test_marks_that_can_no_longer_be_changed_are_words_with_no_buttons_and_no_forms(): void
    {
        $done = (string) $this->blade('<x-roster.row name="Sample Person" :checked-in-at="$arrived" :completed="true" :editable="false" check-in="/a" completion="/b" />', ['arrived' => $this->app->make(ClockInterface::class)->now()]);
        $absent = (string) $this->blade('<x-roster.row name="Sample Person" :editable="false" check-in="/a" completion="/b" />');

        $this->assertSeeInOrderIn($done, ['Checked in <time', ' Completed</span>']);
        $this->assertStringContainsString('<span class="mh-roster__mark">Not checked in</span>', $absent);
        foreach ([$done, $absent] as $html) {
            $this->assertStringNotContainsString('<button', $html);
            $this->assertStringNotContainsString('<form', $html);
            $this->assertStringNotContainsString('mh-roster__actions', $html);
        }
    }

    public function test_without_the_new_marks_the_row_is_unchanged(): void
    {
        $waiting = (string) $this->blade('<x-roster.row name="Sample Person" check-in="/a" completion="/b" />');
        $arrived = (string) $this->blade('<x-roster.row name="Sample Person" :checked-in-at="$arrived" :late="true" check-in="/a" completion="/b" />', ['arrived' => $this->app->make(ClockInterface::class)->now()]);

        foreach ([$waiting, $arrived] as $html) {
            $this->assertSame(2, substr_count($html, '<form '));
            foreach (['No-show', 'PATCH', 'aria-pressed', 'mh-roster__toggles', 'mh-roster__row--wide'] as $absent) {
                $this->assertStringNotContainsString($absent, $html);
            }
        }
        $this->assertStringContainsString('<span class="mh-roster__mark">Late</span>', $arrived, 'With no toggle drawn, a set mark is said in words.');
    }

    public function test_a_person_not_checked_in_can_be_marked_a_no_show_beside_check_in(): void
    {
        $html = (string) $this->blade('<x-roster.row name="Sample Person" check-in="/a" completion="/b" no-show-action="/roster/noShow" check-in-change="/roster/change" />');

        $this->assertSeeInOrderIn($html, [
            '<li class="mh-roster__row mh-roster__row--wide" data-testid="rosterRow">',
            '<span class="mh-roster__mark">Not checked in</span>',
            'Check in<span class="visually-hidden"> Sample Person</span>',
            '<form method="post" action="/roster/noShow" class="mh-roster__form" data-testid="rosterRowNoShow">',
            '<input type="hidden" name="_method" value="PUT">',
            '<button type="submit" class="btn btn-ghost-secondary w-100"><span class="visually-hidden">Mark Sample Person a </span>No-show</button>',
            'disabled>Mark completed',
        ]);
        $this->assertStringNotContainsString('/roster/change', $html, 'The toggles wait for a check-in.');
    }

    public function test_a_no_show_says_so_with_the_warnings_icon_and_offers_undo_with_check_in_still_beside_it(): void
    {
        $html = (string) $this->blade('<x-roster.row name="Sample Person" :no-show="true" check-in="/a" completion="/b" no-show-action="/roster/noShow" />');

        $this->assertSeeInOrderIn($html, [
            '<span class="mh-roster__mark mh-roster__mark--absent"><svg aria-hidden="true" focusable="false"',
            'icon-tabler-alert-triangle',
            '</svg>', ' No-show</span>',
            'Check in<span class="visually-hidden"> Sample Person</span>',
            '<form method="post" action="/roster/noShow"',
            '<input type="hidden" name="_method" value="DELETE">',
            '<button type="submit" class="btn btn-ghost-secondary w-100">Undo<span class="visually-hidden"> no-show for Sample Person</span></button>',
            'disabled>Mark completed',
        ]);
        $this->assertStringNotContainsString('Not checked in', $html);
    }

    public function test_once_checked_in_late_and_left_early_are_toggles_that_send_the_value_they_would_change_to(): void
    {
        $html = (string) $this->blade('<x-roster.row name="Sample Person" :checked-in-at="$arrived" :late="true" check-in="/a" completion="/b" no-show-action="/roster/noShow" check-in-change="/roster/change" />', ['arrived' => $this->app->make(ClockInterface::class)->now()]);

        $this->assertSeeInOrderIn($html, [
            '<li class="mh-roster__row" data-testid="rosterRow">',
            'Undo<span class="visually-hidden"> check-in for Sample Person</span>',
            'Mark completed',
            '<div class="mh-roster__toggles" data-testid="rosterRowToggles">',
            '<form method="post" action="/roster/change" class="mh-roster__form" data-testid="rosterRowLate">',
            '<input type="hidden" name="_method" value="PATCH">',
            '<input type="hidden" name="late" value="0">',
            '<button type="submit" class="btn btn-outline-secondary w-100 mh-roster__toggle active" aria-pressed="true"><svg aria-hidden="true" focusable="false"',
            'icon-tabler-circle-check',
            '<span class="visually-hidden">Mark Sample Person </span>Late</button>',
            '<form method="post" action="/roster/change" class="mh-roster__form" data-testid="rosterRowLeftEarly">',
            '<input type="hidden" name="_method" value="PATCH">',
            '<input type="hidden" name="leftEarly" value="1">',
            '<button type="submit" class="btn btn-outline-secondary w-100 mh-roster__toggle" aria-pressed="false"><span class="visually-hidden">Mark Sample Person as </span>Left early</button>',
        ]);
        $this->assertStringNotContainsString('/roster/noShow', $html, 'A person checked in is no no-show.');
        $this->assertStringNotContainsString('<span class="mh-roster__mark">Late</span>', $html, 'The pressed toggle says it.');
    }

    public function test_a_person_who_arrived_and_waits_on_the_waiver_says_so_in_amber_and_offers_undo_alone(): void
    {
        $html = (string) $this->blade('<x-roster.row name="Sample Person" :waiver-signed="false" :arrived="true" check-in="/roster/checkIn" completion="/b" no-show-action="/roster/noShow" check-in-change="/roster/change" />');

        $this->assertSeeInOrderIn($html, [
            ' Waiver not signed</span>',
            '<span class="mh-roster__mark mh-roster__mark--arrived"><svg aria-hidden="true" focusable="false"',
            'icon-tabler-alert-triangle',
            '</svg>', ' Arrived, waiver not signed</span>',
            '<form method="post" action="/roster/checkIn" class="mh-roster__form" data-testid="rosterRowCheckIn">',
            '<input type="hidden" name="_method" value="DELETE">',
            'Undo<span class="visually-hidden"> check-in for Sample Person</span>',
            'disabled>Mark completed',
        ]);
        foreach (['Not checked in', 'Check in<', '/roster/noShow', '/roster/change', 'Late', 'Left early'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
    }

    public function test_marks_that_can_no_longer_be_changed_say_no_show_late_and_left_early_in_words(): void
    {
        $marks = (string) $this->blade('<x-roster.row name="Sample Person" :checked-in-at="$arrived" :late="true" :left-early="true" :editable="false" check-in="/a" completion="/b" check-in-change="/c" />', ['arrived' => $this->app->make(ClockInterface::class)->now()]);
        $absent = (string) $this->blade('<x-roster.row name="Sample Person" :no-show="true" :editable="false" check-in="/a" completion="/b" no-show-action="/c" />');

        $this->assertSeeInOrderIn($marks, ['Checked in <time', '<span class="mh-roster__mark">Late</span>', '<span class="mh-roster__mark">Left early</span>']);
        $this->assertStringContainsString(' No-show</span>', $absent);
        foreach ([$marks, $absent] as $html) {
            $this->assertStringNotContainsString('<button', $html);
            $this->assertStringNotContainsString('<form', $html);
        }
    }

    public function test_a_name_is_escaped_wherever_the_row_writes_it(): void
    {
        $html = (string) $this->blade('<x-roster.row name="<b>Sample</b>" check-in="/a" completion="/b" />');

        $this->assertStringNotContainsString('<b>', $html);
        $this->assertSame(3, substr_count($html, '&lt;b&gt;Sample&lt;/b&gt;'));
    }

    public function test_the_roster_is_a_list_named_for_a_screen_reader(): void
    {
        $html = (string) $this->blade('<x-roster label="Registered for a sample class"><x-roster.row name="Sample Person" check-in="/a" completion="/b" /></x-roster>');

        $this->assertMatchesRegularExpression('#^<ul class="mh-roster" aria-label="Registered for a sample class" data-testid="roster">\s*<li class="mh-roster__row"#', trim($html));
    }

    public function test_the_rows_buttons_are_a_thumbs_height_in_every_area_and_stand_beside_each_other_on_a_phone(): void
    {
        $sheet = (string) file_get_contents(public_path('assets/app.css'));

        $this->assertMatchesRegularExpression('#:root \{[^}]*--mh-control: 2\.75rem;#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-roster__form \.btn \{\s*min-height: var\(--mh-control\);\s*\}#', $sheet);
        $this->assertMatchesRegularExpression('#\.mh-roster__actions \{\s*display: grid;\s*grid-column: 1 / -1;\s*grid-template-columns: 1fr 1fr;#', $sheet);
        $this->assertMatchesRegularExpression('#\.btn\.mh-scan__button \{[^}]*min-height: 3\.25rem;#', $sheet);
    }

    public function test_the_scan_panel_closed_is_its_wide_button_its_hidden_view_and_an_empty_live_line(): void
    {
        $html = (string) $this->blade('<x-scan-panel id="scan"><span>The view</span></x-scan-panel>');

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
        $html = (string) $this->blade('<x-scan-panel id="scan" :open="true"><span>The view</span></x-scan-panel>');

        $this->assertStringContainsString('aria-expanded="true"', $html);
        $this->assertMatchesRegularExpression('#<div class="mh-scan__view" id="scanView" data-testid="scanPanelView"\s*><span>The view</span></div>#', $html);
        $this->assertStringContainsString('<p class="mh-scan__answer" role="status" data-testid="scanPanelAnswer"></p>', $html);
    }

    public function test_the_scan_panel_naming_a_form_has_a_button_that_submits_it_and_no_view(): void
    {
        $html = (string) $this->blade('<x-scan-panel id="scan" form="pageScan"><span>The view</span></x-scan-panel>');

        $this->assertStringContainsString('<button type="submit" form="pageScan" class="btn btn-primary w-100 mh-scan__button" data-testid="scanPanelButton">', $html);
        $this->assertStringNotContainsString('aria-expanded', $html);
        $this->assertStringNotContainsString('mh-scan__view', $html);
        $this->assertStringContainsString('<p class="mh-scan__answer" role="status" data-testid="scanPanelAnswer"></p>', $html);
    }

    public function test_each_answer_is_drawn_in_its_tone_with_its_icon_and_its_word_before_the_servers_sentence(): void
    {
        foreach (['Accepted' => ['accepted', 'circle-check', 'Accepted'], 'Warning' => ['warning', 'alert-triangle', 'Warning'], 'Refused' => ['refused', 'circle-x', 'Not accepted']] as $case => [$class, $icon, $word]) {
            $html = (string) $this->blade('<x-scan-panel :open="true" answer="A sentence of the server\'s." :tone="\App\Enums\ScanTone::'.$case.'" />');

            $this->assertSeeInOrderIn($html, [
                '<p class="mh-scan__answer mh-scan__answer--'.$class.'" role="status" data-testid="scanPanelAnswer"><svg aria-hidden="true" focusable="false"',
                'icon-tabler-'.$icon,
                '</svg>', ' <span class="mh-scan__word visually-hidden">'.$word.':</span> A sentence of the server&#039;s.</p>',
            ]);
        }
    }

    public function test_an_answer_with_no_tone_or_a_tone_with_no_answer_is_not_drawn(): void
    {
        $noTone = (string) $this->blade('<x-scan-panel answer="A sentence." />');
        $noAnswer = (string) $this->blade('<x-scan-panel :tone="\App\Enums\ScanTone::Refused" />');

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
            '<li>One seat. The code lasts 10 minutes.</li>',
            '</ol>',
            '<div class="mh-code__actions">',
            '<button type="submit" form="pageNewCode" class="btn btn-outline-primary" data-testid="codePanelNewCode">New code</button>',
            '<button type="submit" form="pageClose" class="btn btn-outline-secondary" data-testid="codePanelClose">Close</button>',
        ]);
        $this->assertSame(4, substr_count($html, '<li>'));
        $this->assertSame(2, substr_count($html, '<button '));
        foreach (['<script', '<form', '<svg', '<canvas', '<img'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, 'The panel sends nothing and draws no code.');
        }
    }

    public function test_the_code_panel_says_the_minutes_the_page_gives_and_draws_plain_buttons_where_no_form_is_named(): void
    {
        $html = (string) $this->blade('<x-code-panel :minutes="15"><span>The drawing</span></x-code-panel>');

        $this->assertStringContainsString('<li>One seat. The code lasts 15 minutes.</li>', $html);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-primary" data-testid="codePanelNewCode">New code</button>', $html);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" data-testid="codePanelClose">Close</button>', $html);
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

    public function test_only_a_person_paying_offers_to_let_someone_else_in_and_a_used_or_ended_code_offers_nothing(): void
    {
        $paying = (string) $this->blade('<x-code-panel :state="\App\Enums\CodePanelState::Paying" new-code-form="a" close-form="b" let-in-form="pageLetIn" />');

        $this->assertStringContainsString('<div class="mh-code__actions">', $paying);
        $this->assertStringContainsString('<button type="submit" form="pageLetIn" class="btn btn-outline-primary" data-testid="codePanelLetIn">Add another walk-in</button>', $paying);
        $this->assertSame(1, substr_count($paying, '<button '));
        foreach (['Used', 'Ended'] as $case) {
            $html = (string) $this->blade('<x-code-panel :state="\App\Enums\CodePanelState::'.$case.'" new-code-form="a" close-form="b" let-in-form="c" />');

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
        $this->assertStringContainsString('<body class="mh-portal mh-area-member">', $html);
        $this->assertStringContainsString('href="https://source.mh.test/makerhome"', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSeeInOrderIn($html, [
            'data-testid="scanParts"',
            'data-testid="sampleScanClosed"', 'aria-expanded="false"',
            'data-testid="sampleScanOpen"', 'The camera\'s view',
            'data-testid="sampleScanAccepted"', 'mh-scan__answer--accepted', 'Sample Person is checked in.',
            'data-testid="sampleScanWarning"', 'mh-scan__answer--warning', 'already checked in',
            'data-testid="sampleScanRefused"', 'mh-scan__answer--refused', 'This code is too old.',
            '<form id="sampleScanSend" method="post" action="'.$send.'">', 'data-testid="sampleScanForm"', 'form="sampleScanSend"',
            'data-testid="codeParts"',
            '<form id="sampleCodeNewCode" method="post" action="'.$send.'">', '<form id="sampleCodeClose" method="post" action="'.$send.'">', 'value="DELETE"', '<form id="sampleCodeLetIn" method="post" action="'.$send.'">',
            'data-testid="sampleCodeOpen"', 'data-testid="sampleCodeOpenPlace"', 'The code</span>', 'The code lasts 10 minutes.', 'form="sampleCodeNewCode"', 'form="sampleCodeClose"',
            'data-testid="sampleCodePaying"', 'A person is paying.', 'form="sampleCodeLetIn"',
            'data-testid="sampleCodeUsed"', 'Sample Person is on the roster. Check them in.',
            'data-testid="sampleCodeEnded"', 'The code ran out. Nobody used it.',
            'data-testid="liveScan"',
            'data-testid="rosterParts"', 'data-testid="sampleRoster"',
            'data-testid="sampleRowWaiting"', 'Not checked in',
            'data-testid="sampleRowGuests"', '2 guests',
            'data-testid="sampleRowWaiver"', 'Waiver not signed',
            'data-testid="sampleRowCheckedIn"', '1 guest', 'Checked in <time',
            'data-testid="sampleRowCompleted"', 'Checked in <time', 'Completed',
            'data-testid="sampleRowPhoto"', 'mh-roster__photo',
            'data-testid="sampleRowLockedDone"', 'mh-roster__photo', 'Checked in <time', 'Completed',
            'data-testid="sampleRowLockedAbsent"', 'Not checked in',
            'data-testid="sampleRowOffersNoShow"', 'No-show</button>',
            'data-testid="sampleRowNoShow"', ' No-show</span>', 'Undo<span class="visually-hidden"> no-show for A Tenth Person',
            'data-testid="sampleRowLate"', 'aria-pressed="true"', 'Late</button>', 'aria-pressed="false"', 'Left early</button>',
            'data-testid="sampleRowLateLeftEarly"', 'aria-pressed="true"', 'Late</button>', 'aria-pressed="true"', 'Left early</button>',
            'data-testid="sampleRowLockedMarks"', '<span class="mh-roster__mark">Late</span>', '<span class="mh-roster__mark">Left early</span>',
            'data-testid="sampleRowLockedNoShow"', ' No-show</span>',
            'data-testid="sampleRowArrived"', 'Waiver not signed', 'mh-roster__mark--arrived', 'Arrived, waiver not signed', 'Undo<span class="visually-hidden"> check-in for A Fifteenth Person',
        ]);
        $this->assertSeeInOrderIn($html, [
            'data-testid="sampleRowIdNotChecked"', 'ID not checked', '>Check ID<',
            'data-testid="sampleRowIdChecked"', 'ID checked', '>Photo<',
            'data-testid="sampleRowGuestsNone"', 'Guests here: 0 of 2', 'One guest more',
            'data-testid="sampleRowGuestsSome"', 'Guests here: 1 of 2', 'One guest fewer', 'One guest more',
            'data-testid="sampleRowGuestsAll"', 'Guests here: 2 of 2', 'One guest fewer',
        ]);
        $this->assertSame(52, substr_count($html, 'action="'.$send.'"'), 'Every form of the rows that can be changed, the code panel\'s three and the scan panel\'s one, sends to the kit\'s own address.');
    }

    public function test_a_sample_rows_form_keeps_nothing_and_comes_back_to_the_page(): void
    {
        foreach (['get', 'post', 'put', 'patch', 'delete'] as $verb) {
            $this->{$verb}('/components/roster/sample')->assertStatus(303)->assertRedirect(route('kit.roster'));
        }
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'A sample row\'s form calls nothing.');
    }

    public function test_the_component_page_leads_to_the_roster_parts(): void
    {
        foreach (['/components', '/components/portal', '/components/admin'] as $path) {
            $html = (string) $this->get($path)->assertOk()->getContent();

            $this->assertStringContainsString('data-testid="rosterPartsLink"', $html, $path);
            $this->assertStringContainsString('href="'.route('kit.roster').'"', $html, $path);
        }
    }

    public function test_the_roster_parts_do_not_exist_in_production(): void
    {
        $previous = (string) getenv('MH_ENVIRONMENT');
        putenv('MH_ENVIRONMENT=production');
        $_SERVER['MH_ENVIRONMENT'] = $_ENV['MH_ENVIRONMENT'] = 'production';
        try {
            $app = $this->createApplication();
            $page = $app->make(Kernel::class)->handle(Request::create('/components/roster'));
            $send = $app->make(Kernel::class)->handle(Request::create('/components/roster/sample', 'POST'));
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
        $this->api->always('GET', self::ORGANIZATION, 200, ['name' => 'Sample organization', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone']);
        $this->app->instance(ApiTransport::class, $this->api);
        Http::preventStrayRequests();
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

    /**
     * The markup from the first `from` to the first `to` after it.
     *
     * @param  string  $html  The markup.
     * @param  string  $from  Where the part starts.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start);
        $end = strpos($html, $to, $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }
}
