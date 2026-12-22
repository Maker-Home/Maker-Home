<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\SessionSettings\ShowSessionSettings;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\Sessions\SessionSettingCards;
use App\Support\Kit\NoPermission;
use App\Support\Kit\TimeBefore;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\SessionTermsAnswers;
use Tests\Support\Admin\ViolationAnswers;
use Tests\Support\InPlace;

/**
 * The Session settings page (docs/design.md ADM-21, EVT-7, EVT-44, EVT-47), with the client faked: two tabs,
 * Defaults and Every program and session, each a page of its own address whose cards stand under the tab's
 * line in the order declared, with no subject headings, last in the menu's sessions group; each tab one form with one Save at its foot, which
 * sends every setting typed otherwise than drawn, by setSetting with that setting's tag, in place, after a
 * reauthentication where the server asks one, and lands back on its tab; the card Registration and
 * cancellation drawn with the four settings, Switch pricing level empty where none is allowed and saved so
 * where it is emptied; the card Reviews drawn with its switch; every other card each setting by its declared
 * type, a setting kept in seconds as a whole number of minutes, hours or days, sent as seconds; a field left empty refused with nothing sent; a refusal of a value drawn beside its field and a stale
 * tag above the cards; and every control drawn disabled without the permission to change settings.
 */
final class SessionSettingsPageTest extends AdminScreenTestCase
{
    /** An admin who may change settings. */
    private const array MANAGER = ['system.setting.view', 'system.setting.edit'];

    /** The tab Defaults. */
    private const string PAGE = 'http://localhost/admin/session-settings';

    /** The tab Every program and session. */
    private const string EVERY_SESSION = 'http://localhost/admin/session-settings/every-session';

    /** The parts a tab's Save redraws. */
    private const string PANEL = 'tabPanel';

    /** The settings of the cards drawn from a list that are not whole numbers, with their values. */
    private const array NOT_NUMBERS = ['sessionWaitlistMode' => 'everyone', 'sessionEarlyCheckInRefused' => false, 'sessionSignRemindersEnabled' => true];

    /** @var array<string, int> The settings kept in seconds, with the seconds each read answers. */
    private const array SECONDS = [
        'sessionSeatHoldSeconds' => 600, 'walkInCodeSeconds' => 90, 'sessionSignReminderSeconds' => 86_400,
        'sessionWaitlistOfferSeconds' => 172_800, 'sessionWaitlistReminderSeconds' => 7_200, 'sessionWaitlistTogetherSeconds' => 86_400,
    ];

    /** The settings of the terms as the card reads them. */
    private const array VALUES = ['sessionRegistrationClosesHoursBefore' => 2, 'sessionPricingLevelChangeHoursBefore' => -1, 'sessionCancelHoursBefore' => 48, 'sessionCancellationFeePercent' => 75];

    public function test_the_card_is_drawn_with_each_setting_and_its_tag(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptSettings();

        $page = $this->get('/admin/session-settings');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Session settings', 'Programs');
        $page->assertSeeInOrder(['Registration and cancellation', 'Before the session starts', 'Until', 'Registration closes', 'Switch pricing level', 'Not allowed', 'Cancel for a full refund', 'Cancellation fee after deadline']);
        $document = HTMLDocument::createFromString('<!doctype html><body>'.self::card((string) $page->getContent(), 'eventSettingTerms'), LIBXML_NOERROR);
        $value = static fn (string $name): string => (string) $document->querySelector('[name="'.$name.'"]')?->getAttribute('value');
        $panel = HTMLDocument::createFromString('<!doctype html><body>'.InPlace::part((string) $page->getContent(), self::PANEL), LIBXML_NOERROR);
        $this->assertSame(['2', '', '2', '75'], [$value('registrationClosesHoursBefore[amount]'), $value('pricingLevelChangeHoursBefore[amount]'), $value('cancelHoursBefore[amount]'), $value('cancellationFeePercent')]);
        $this->assertSame('days', $document->querySelector('[name="cancelHoursBefore[unit]"] option[selected]')?->getAttribute('value'), 'Two days are drawn in days.');
        foreach (array_keys(self::VALUES) as $key) {
            $this->assertSame(self::etag($key), $panel->querySelector('[name="etag['.$key.']"]')?->getAttribute('value'), 'Each setting carries its own tag in the tab\'s form.');
        }
        $this->assertSame(['2', '-1', '48', '75'], [$value('drawn[registrationClosesHoursBefore]'), $value('drawn[pricingLevelChangeHoursBefore]'), $value('drawn[cancelHoursBefore]'), $value('drawn[cancellationFeePercent]')]);
    }

    public function test_the_tick_refund_materials_fee_is_drawn_on_its_row_as_the_setting_says_and_saved_with_its_tag(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/'.SessionTermsAnswers::KEEPS_FEE, 200, SessionTermsAnswers::keepsFee(true));
        $this->scriptSettings();
        $drawn = self::defaults();

        $page = (string) $this->get('/admin/session-settings')->getContent();
        $this->call('POST', '/admin/session-settings', $drawn, [], [], InPlace::pressed(self::PANEL, self::PAGE))->assertNoContent();
        $this->call('POST', '/admin/session-settings', [...$drawn, 'keepsMaterialsFee' => '1'], [], [], InPlace::pressed(self::PANEL, self::PAGE))->assertNoContent();

        $document = HTMLDocument::createFromString('<!doctype html><body>'.self::card($page, 'eventSettingTerms'), LIBXML_NOERROR);
        $tick = $document->querySelector('[data-testid="eventTermsCancelRow"] input[type="checkbox"][name="keepsMaterialsFee"]');
        $this->assertNotNull($tick, 'The tick stands in the row Cancel for a full refund.');
        $this->assertSame(['Refund materials fee', '0', true], [trim((string) $tick->parentElement?->textContent), $tick->getAttribute('value'), $tick->hasAttribute('checked')], 'Ticked, since the setting gives the fee back.');
        $this->assertSame('0', $document->querySelector('[name="drawn[keepsMaterialsFee]"]')?->getAttribute('value'));
        $sent = $this->api->callsTo('PUT', '/api/v1/settings/'.SessionTermsAnswers::KEEPS_FEE);
        $this->assertSame([['value' => true]], self::sent($sent), 'Left as drawn it is not sent; unticked, the fee is kept.');
        $this->assertSame(self::etag(SessionTermsAnswers::KEEPS_FEE), $sent[0]['headers']['If-Match']);
    }

    public function test_switch_pricing_level_saves_its_hours_and_emptied_saves_no_switching(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/sessionPricingLevelChangeHoursBefore', 200, ViolationAnswers::setting('sessionPricingLevelChangeHoursBefore', -1));
        $this->scriptSettings(['sessionPricingLevelChangeHoursBefore' => 24]);
        $drawn = self::defaults();

        $this->call('POST', '/admin/session-settings', [...$drawn, 'drawn' => [...$drawn['drawn'], 'pricingLevelChangeHoursBefore' => '24']], [], [], InPlace::pressed(self::PANEL, self::PAGE))
            ->assertNoContent();
        $this->call('POST', '/admin/session-settings', [...$drawn, 'pricingLevelChangeHoursBefore' => ['amount' => '2', 'unit' => 'days']], [], [], InPlace::pressed(self::PANEL, self::PAGE))
            ->assertNoContent();

        $this->assertSame([['value' => -1], ['value' => 48]], self::sent($this->api->callsTo('PUT', '/api/v1/settings/sessionPricingLevelChangeHoursBefore')), 'Emptied, it allows no switching; typed, it is its hours.');
    }

    public function test_save_sends_each_setting_changed_with_its_tag_and_redraws_the_tab_in_place(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/sessionCancelHoursBefore', 200, ViolationAnswers::setting('sessionCancelHoursBefore', 72));
        $this->api->respond('PUT', '/api/v1/settings/sessionCancellationFeePercent', 200, ViolationAnswers::setting('sessionCancellationFeePercent', 50));
        $this->api->respond('PUT', '/api/v1/settings/sessionWaitlistMode', 200, self::answer('sessionWaitlistMode', 'text', 'inTurn'));
        $this->scriptSettings();

        $this->call('POST', '/admin/session-settings', [...self::defaults(), 'cancelHoursBefore' => ['amount' => '3', 'unit' => 'days'], 'cancellationFeePercent' => '50', 'sessionWaitlistMode' => 'inTurn'], [], [], InPlace::pressed(self::PANEL, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(self::PANEL))->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/sessionRegistrationClosesHoursBefore'), 'A setting typed as drawn is not sent.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/reviewsAsked'));
        $cancel = $this->api->callsTo('PUT', '/api/v1/settings/sessionCancelHoursBefore');
        $fee = $this->api->callsTo('PUT', '/api/v1/settings/sessionCancellationFeePercent');
        $mode = $this->api->callsTo('PUT', '/api/v1/settings/sessionWaitlistMode');
        $this->assertSame([['value' => 72]], self::sent($cancel));
        $this->assertSame([['value' => 50]], self::sent($fee));
        $this->assertSame([['value' => 'inTurn']], self::sent($mode), 'The cards of a tab are saved by its one Save.');
        $this->assertSame(self::etag('sessionCancelHoursBefore'), $cancel[0]['headers']['If-Match']);
        $this->assertSame(self::etag('sessionCancellationFeePercent'), $fee[0]['headers']['If-Match']);
        $this->assertSame(self::etag('sessionWaitlistMode'), $mode[0]['headers']['If-Match']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Session settings saved</div>', $html);
    }

    public function test_a_field_left_empty_is_refused_beside_it_and_nothing_is_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptSettings();

        $this->from(self::PAGE)->post('/admin/session-settings', [...self::defaults(), 'cancelHoursBefore' => ['amount' => '', 'unit' => 'hours'], 'cancellationFeePercent' => '50'])->assertRedirect(self::PAGE);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/sessionCancellationFeePercent'));
        $this->get(self::PAGE)->assertSee('Enter a number.');
    }

    public function test_a_refused_value_is_drawn_beside_its_field_and_a_stale_tag_above_the_cards(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/sessionCancellationFeePercent', 400, A::refusal('invalidArgument', 'The value is not allowed.', ['value' => 'Enter a percent from 0 to 50.']));
        $this->api->respond('PUT', '/api/v1/settings/sessionCancellationFeePercent', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->scriptSettings(['sessionCancellationFeePercent' => 60]);

        $this->call('POST', '/admin/session-settings', [...self::defaults(), 'cancellationFeePercent' => '50'], [], [], InPlace::pressed(self::PANEL, self::PAGE))
            ->assertRedirect(self::PAGE);
        $card = self::card((string) $this->get(self::PAGE, InPlace::read(self::PANEL))->assertOk()->getContent(), 'eventSettingTerms');

        $this->assertStringContainsString('Enter a percent from 0 to 50.', $card, 'The refusal of a value stands beside its field, in its card.');
        $this->assertMatchesRegularExpression('#name="cancellationFeePercent"\s+value="50"#', $card, 'What was typed is kept, as every form keeps it after a refusal.');

        $this->call('POST', '/admin/session-settings', [...self::defaults(), 'cancellationFeePercent' => '50'], [], [], InPlace::pressed(self::PANEL, self::PAGE))
            ->assertRedirect(self::PAGE);
        $panel = InPlace::part((string) $this->get(self::PAGE, InPlace::read(self::PANEL))->assertOk()->getContent(), self::PANEL);

        $this->assertMatchesRegularExpression('#data-code="changedSinceRead".*Someone changed this since you opened it\..*data-testid="eventSettingTerms"#s', $panel, 'A stale tag stands above the cards.');
    }

    public function test_a_save_the_server_asks_a_reauthentication_of_is_sent_again_after_it(): void
    {
        $this->signInHolding(self::MANAGER);

        $again = $this->sendThroughReauthentication('PUT', '/api/v1/settings/sessionRegistrationClosesHoursBefore', 200, ViolationAnswers::setting('sessionRegistrationClosesHoursBefore', 5), '/admin/session-settings', 'POST', '/admin/session-settings',
            // The tick's one-figure value is left out, since the helper looks for each value typed in the dialog's words.
            [...array_diff_key(self::defaults(), ['keepsMaterialsFee' => true]), 'registrationClosesHoursBefore' => ['amount' => '5', 'unit' => 'hours']], 'setSetting', ['settingKey' => 'sessionRegistrationClosesHoursBefore']);

        $again->assertRedirect(self::PAGE);
        $this->assertSame('Session settings saved', session('admin.done'));
    }

    public function test_the_reviews_card_is_drawn_with_its_setting_and_the_tabs_save_sends_it_with_its_tag(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/reviewsAsked', 200, SessionTermsAnswers::reviews(false));
        $this->scriptSettings();

        $card = self::card((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventSettingReviews');
        $document = HTMLDocument::createFromString('<!doctype html><body>'.$card, LIBXML_NOERROR);
        $this->assertStringContainsString('Ask attendees for a review', $card);
        $this->assertTrue($document->querySelector('#eventSettingReviews-reviewsAsked')?->hasAttribute('checked'), 'The switch is drawn as the setting holds it.');
        $this->assertSame('1', $document->querySelector('[name="drawn[reviewsAsked]"]')?->getAttribute('value'));

        $this->call('POST', '/admin/session-settings', [...self::defaults(), 'reviewsAsked' => '0'], [], [], InPlace::pressed(self::PANEL, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);

        $sent = $this->api->callsTo('PUT', '/api/v1/settings/reviewsAsked');
        $this->assertSame([['value' => false]], self::sent($sent));
        $this->assertSame(SessionTermsAnswers::reviews(true)['etag'], $sent[0]['headers']['If-Match']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/sessionCancelHoursBefore'), 'Only what was changed is sent.');
    }

    public function test_each_tab_draws_its_subjects_and_cards_in_order_with_each_setting_by_its_type(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptSettings();

        $defaults = $this->get(self::PAGE)->assertOk();
        $defaults->assertSeeInOrder(['Session settings', 'Defaults', 'Every program and session', 'What every program and session follows unless its own page sets otherwise.',
            'Registration and cancellation', 'When a seat frees', 'Reviews', 'Save']);
        $defaults->assertDontSee('None changes them on its own page.');
        $defaults->assertDontSee('data-testid="sessionSettingsSubject"', false);
        $this->assertSame(['eventSettingTerms', 'eventSettingWaitlistDefault', 'eventSettingReviews'], self::cardsOf((string) $defaults->getContent()));
        $this->assertStringContainsString('name="sessionWaitlistMode" value="everyone" checked', self::card((string) $defaults->getContent(), 'eventSettingWaitlistDefault'), 'The waiting list default is its choices.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/sessionEarlyCheckInMinutes'), 'A tab reads its own settings alone.');

        $page = $this->get('/admin/session-settings/every-session')->assertOk();
        $html = (string) $page->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $page->assertSeeInOrder(['These apply to every program and session. None changes them on its own page.', 'Registering', 'Timings', 'Check-in',
            'Attendance and messages', 'Review windows', 'Repeats', 'Save']);
        $page->assertDontSee('Registration and cancellation');
        $page->assertDontSee('data-testid="sessionSettingsSubject"', false);
        $this->assertSame('page', $document->querySelector('#tab-admin-sessionSettings-everySession')?->getAttribute('aria-current'), 'The second tab\'s address draws the second tab.');
        $this->assertNotSame('', InPlace::part($html, self::PANEL), 'The tab is the panel its Save redraws.');
        $this->assertSame(['eventSettingRegistering', 'eventSettingWaitlist', 'eventSettingCheckIn', 'eventSettingAfterClass', 'eventSettingReviewWindows', 'eventSettingRepeats'], self::cardsOf($html));
        foreach (SessionSettingCards::keys(SessionSettingCards::EVERY_SESSION) as $key) {
            $this->assertSame(self::etag($key), $document->querySelector('#tabPanel form [name="etag['.$key.']"]')?->getAttribute('value'), 'Each setting carries its own tag in the tab\'s form.');
        }
        $this->assertSame('12', $document->querySelector('#eventSettingCheckIn-sessionEarlyCheckInMinutes')?->getAttribute('value'), 'A whole number is drawn as it is held.');
        $this->assertStringContainsString('<span class="input-group-text">minutes</span>', self::card($html, 'eventSettingCheckIn'), 'With its unit in words.');
        $refused = $document->querySelector('#eventSettingCheckIn-sessionEarlyCheckInRefused');
        $this->assertNotNull($refused);
        $this->assertSame('checkbox', $refused->getAttribute('type'), 'A yes-or-no is a switch.');
        $this->assertFalse($refused->hasAttribute('checked'));
        $this->assertTrue($document->querySelector('#eventSettingRegistering-sessionSignRemindersEnabled')?->hasAttribute('checked'));
        $this->assertSame('/admin/settings/reviewQuestions', parse_url((string) $document->querySelector('[data-testid="eventSettingReviewWindows-more"]')?->getAttribute('href'), PHP_URL_PATH), 'The questions link to their own page.');
        $this->assertCount(1, $document->querySelectorAll('[data-testid="saveSessionSettings"]'), 'A tab has one Save.');
    }

    public function test_the_second_tabs_save_sends_a_number_and_a_switch_by_their_types_and_lands_back_on_its_tab(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/sessionEarlyCheckInMinutes', 200, ViolationAnswers::setting('sessionEarlyCheckInMinutes', 30));
        $this->api->respond('PUT', '/api/v1/settings/sessionEarlyCheckInRefused', 200, self::answer('sessionEarlyCheckInRefused', 'boolean', true));
        $this->scriptSettings();

        $this->call('POST', '/admin/session-settings/every-session', [...self::everySession(), 'sessionEarlyCheckInMinutes' => '30', 'sessionEarlyCheckInRefused' => '1'], [], [], InPlace::pressed(self::PANEL, self::EVERY_SESSION))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::EVERY_SESSION);

        $minutes = $this->api->callsTo('PUT', '/api/v1/settings/sessionEarlyCheckInMinutes');
        $refused = $this->api->callsTo('PUT', '/api/v1/settings/sessionEarlyCheckInRefused');
        $this->assertSame([['value' => 30]], self::sent($minutes));
        $this->assertSame([['value' => true]], self::sent($refused));
        $this->assertSame(self::etag('sessionEarlyCheckInMinutes'), $minutes[0]['headers']['If-Match']);
        $this->assertSame(self::etag('sessionEarlyCheckInRefused'), $refused[0]['headers']['If-Match']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/sessionSeatHoldSeconds'), 'A setting typed as drawn is not sent.');
        $this->assertSame('Session settings saved', session('admin.done'));
    }

    public function test_a_setting_kept_in_seconds_is_drawn_in_its_largest_whole_unit_and_sent_as_seconds(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/sessionSeatHoldSeconds', 200, ViolationAnswers::setting('sessionSeatHoldSeconds', 900));
        $this->api->respond('PUT', '/api/v1/settings/sessionWaitlistReminderSeconds', 200, ViolationAnswers::setting('sessionWaitlistReminderSeconds', 86_400));
        $this->scriptSettings();

        $html = (string) $this->get(self::EVERY_SESSION)->assertOk()->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $drawn = static fn (string $key): array => [
            $document->querySelector('[name="'.$key.'[amount]"]')?->getAttribute('value'),
            $document->querySelector('[name="'.$key.'[unit]"] option[selected]')?->getAttribute('value'),
        ];
        $this->assertSame(['10', 'minutes'], $drawn('sessionSeatHoldSeconds'));
        $this->assertSame(['1', 'days'], $drawn('sessionSignReminderSeconds'));
        $this->assertSame(['2', 'days'], $drawn('sessionWaitlistOfferSeconds'));
        $this->assertSame(['2', 'hours'], $drawn('sessionWaitlistReminderSeconds'));
        $this->assertSame(['90', 'seconds'], $drawn('walkInCodeSeconds'), 'Seconds that are no whole number of minutes are drawn as they are.');
        $this->assertCount(0, $document->querySelectorAll('[name="sessionSeatHoldSeconds[unit]"] option[value="seconds"]'), 'Seconds are offered only where the value needs them.');
        $this->assertStringContainsString('How long a seat is held while the person pays', self::card($html, 'eventSettingRegistering'));

        $this->call('POST', '/admin/session-settings/every-session', [...self::everySession(), 'sessionSeatHoldSeconds' => ['amount' => '15', 'unit' => 'minutes'], 'sessionWaitlistReminderSeconds' => ['amount' => '1', 'unit' => 'days']], [], [], InPlace::pressed(self::PANEL, self::EVERY_SESSION))
            ->assertNoContent();

        $this->assertSame([['value' => 900]], self::sent($this->api->callsTo('PUT', '/api/v1/settings/sessionSeatHoldSeconds')));
        $this->assertSame([['value' => 86_400]], self::sent($this->api->callsTo('PUT', '/api/v1/settings/sessionWaitlistReminderSeconds')));
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/walkInCodeSeconds'), 'A time typed as drawn is not sent.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/sessionSignReminderSeconds'));
    }

    public function test_a_time_that_is_not_a_whole_number_of_its_unit_is_refused_beside_it_and_nothing_is_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptSettings();

        $this->from(self::EVERY_SESSION)->post('/admin/session-settings/every-session', [...self::everySession(), 'sessionSeatHoldSeconds' => ['amount' => '1.5', 'unit' => 'hours'], 'sessionEarlyCheckInMinutes' => '30'])
            ->assertRedirect(self::EVERY_SESSION);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/sessionEarlyCheckInMinutes'));
        $card = self::card((string) $this->get(self::EVERY_SESSION)->assertOk()->getContent(), 'eventSettingRegistering');
        $this->assertStringContainsString('Enter a whole number.', $card, 'The refusal stands beside its field, in its card.');
        $this->assertMatchesRegularExpression('#name="sessionSeatHoldSeconds\[amount\]"[^>]*value="1\.5"#', $card, 'What was typed is kept.');
    }

    public function test_without_the_permission_to_change_settings_every_control_is_drawn_disabled(): void
    {
        $this->signInHolding(['system.setting.view']);
        $this->scriptSettings();

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $card = self::card($html, 'eventSettingTerms');

        InPlace::assertDisabledIn(InPlace::part($html, self::PANEL), 'saveSessionSettings', ShowSessionSettings::NO_PERMISSION);
        $this->assertMatchesRegularExpression('#<fieldset[^>]*\bdisabled\b[^>]*data-testid="eventTermsFields"|<fieldset[^>]*data-testid="eventTermsFields"[^>]*\bdisabled\b#', $card, 'The fields are drawn disabled, never left out.');
        $this->assertStringContainsString('data-testid="eventTermsFields-noPermission">'.NoPermission::WORDS.'</p>', $card);
        $this->assertStringNotContainsString('type="submit"', InPlace::part($html, self::PANEL));
        $this->assertTrue(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('#eventSettingReviews-reviewsAsked')?->hasAttribute('disabled'), 'The switch is drawn disabled, never left out.');
        $everySession = (string) $this->get('/admin/session-settings/every-session')->assertOk()->getContent();
        InPlace::assertDisabledIn(InPlace::part($everySession, self::PANEL), 'saveSessionSettings', ShowSessionSettings::NO_PERMISSION);
        $checkInFields = HTMLDocument::createFromString($everySession, LIBXML_NOERROR);
        $this->assertTrue($checkInFields->querySelector('#eventSettingCheckIn-sessionEarlyCheckInMinutes')?->hasAttribute('disabled'), 'A number is drawn disabled, never left out.');
        $this->assertTrue($checkInFields->querySelector('#eventSettingCheckIn-sessionEarlyCheckInRefused')?->hasAttribute('disabled'), 'A switch is drawn disabled, never left out.');
        $this->assertTrue($checkInFields->querySelector('[name="sessionSeatHoldSeconds[unit]"]')?->hasAttribute('disabled'), 'A time with a unit is drawn disabled, never left out.');
        $this->assertControlsDisabledNotLeftOut('/admin/session-settings', [PermissionKey::SystemSettingView], function (): void {
            $this->scriptSettings();
        });
    }

    /**
     * Answer each read of the four settings of the terms, the setting of reviews, on, and each other setting of
     * the cards: as {@see SECONDS} or {@see NOT_NUMBERS} holds it, else 12.
     *
     * @param  array<string, int>  $values  The values of the terms that differ from {@see VALUES}.
     */
    private function scriptSettings(array $values = []): void
    {
        foreach ([...self::VALUES, ...$values] as $key => $value) {
            $this->api->fallback('GET', '/api/v1/settings/'.$key, 200, ViolationAnswers::setting($key, $value));
        }
        $this->api->fallback('GET', '/api/v1/settings/'.SessionTermsAnswers::REVIEWS, 200, SessionTermsAnswers::reviews(true));
        $this->api->fallback('GET', '/api/v1/settings/'.SessionTermsAnswers::KEEPS_FEE, 200, SessionTermsAnswers::keepsFee(false));
        foreach ([...self::listedKeys(SessionSettingCards::DEFAULTS), ...self::listedKeys(SessionSettingCards::EVERY_SESSION)] as $key) {
            $value = self::SECONDS[$key] ?? self::NOT_NUMBERS[$key] ?? 12;
            $this->api->fallback('GET', '/api/v1/settings/'.$key, 200, is_int($value) ? ViolationAnswers::setting($key, $value) : self::answer($key, is_bool($value) ? 'boolean' : 'text', $value));
        }
    }

    /**
     * The settings of a tab's cards drawn from their list, in order.
     *
     * @param  string  $tab  The tab.
     * @return list<string>
     */
    private static function listedKeys(string $tab): array
    {
        $keys = [];
        foreach (SessionSettingCards::of($tab) as $card) {
            if (! isset(SessionSettingCards::CARDS[$card]['view'])) {
                $keys = [...$keys, ...array_keys(SessionSettingCards::CARDS[$card]['settings'])];
            }
        }

        return $keys;
    }

    /**
     * One card, whole, found by its id for the tests.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The card's id ({@see SessionSettingCards::id()}).
     */
    private static function card(string $html, string $id): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $card = $document->querySelector('[data-testid="'.$id.'"]');
        self::assertNotNull($card, 'The page draws the card '.$id.'.');

        return $document->saveHtml($card);
    }

    /**
     * The ids of the cards a page draws, in order.
     *
     * @param  string  $html  The page.
     * @return list<string>
     */
    private static function cardsOf(string $html): array
    {
        $ids = [];
        foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('[data-testid^="eventSetting"].card') as $card) {
            $ids[] = (string) $card->getAttribute('data-testid');
        }

        return $ids;
    }

    /**
     * The tag a setting's read answers here.
     *
     * @param  string  $key  The setting's key.
     */
    private static function etag(string $key): string
    {
        return '"r'.substr(md5($key), 0, 32).'"';
    }

    /**
     * The bodies of the calls sent.
     *
     * @param  list<array<string, mixed>>  $calls  The calls, as the fake client keeps them.
     * @return list<mixed>
     */
    private static function sent(array $calls): array
    {
        return array_map(static fn (array $call): mixed => json_decode((string) json_encode($call['body']), true), $calls);
    }

    /**
     * A setting that is not a whole number as readSetting answers it.
     *
     * @param  string  $key  The setting's key.
     * @param  string  $type  Its declared type, `boolean` or `text`.
     * @param  bool|string  $value  Its value.
     * @return array<string, mixed>
     */
    private static function answer(string $key, string $type, bool|string $value): array
    {
        return ['key' => $key, 'etag' => self::etag($key), 'secret' => false, 'isSet' => true, 'type' => $type, 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $value, 'updatedAt' => A::MOMENT, 'default' => $value];
    }

    /**
     * The tab Defaults' form as drawn, each setting's tag, value and type as the reads gave them.
     *
     * @return array<string, mixed>
     */
    private static function defaults(): array
    {
        $etags = [];
        foreach ([...array_keys(self::VALUES), SessionTermsAnswers::KEEPS_FEE, 'reviewsAsked', 'sessionWaitlistMode'] as $key) {
            $etags[$key] = self::etag($key);
        }

        return [
            'etag' => $etags,
            'drawn' => ['registrationClosesHoursBefore' => '2', 'pricingLevelChangeHoursBefore' => '-1', 'cancelHoursBefore' => '48', 'keepsMaterialsFee' => '0', 'cancellationFeePercent' => '75', 'reviewsAsked' => '1', 'sessionWaitlistMode' => 'everyone'],
            'type' => ['reviewsAsked' => 'boolean', 'sessionWaitlistMode' => 'text'],
            'registrationClosesHoursBefore' => ['amount' => '2', 'unit' => 'hours'],
            'pricingLevelChangeHoursBefore' => ['amount' => '', 'unit' => 'hours'],
            'cancelHoursBefore' => ['amount' => '2', 'unit' => 'days'],
            'keepsMaterialsFee' => '0',
            'cancellationFeePercent' => '75',
            'reviewsAsked' => '1',
            'sessionWaitlistMode' => 'everyone',
        ];
    }

    /**
     * The tab Every program and session's form as drawn, each setting's tag, value and type as the reads gave
     * them; a setting kept in seconds as its amount and its unit.
     *
     * @return array<string, mixed>
     */
    private static function everySession(): array
    {
        $fields = [];
        $etags = [];
        $drawn = [];
        $types = [];
        foreach (self::listedKeys(SessionSettingCards::EVERY_SESSION) as $key) {
            $value = self::SECONDS[$key] ?? self::NOT_NUMBERS[$key] ?? 12;
            $fields[$key] = isset(self::SECONDS[$key]) ? TimeBefore::drawnSeconds(self::SECONDS[$key]) : SessionSettingCards::drawn($value);
            $etags[$key] = self::etag($key);
            $drawn[$key] = SessionSettingCards::drawn($value);
            $types[$key] = is_int($value) ? 'integer' : (is_bool($value) ? 'boolean' : 'text');
        }

        return ['etag' => $etags, 'drawn' => $drawn, 'type' => $types, ...$fields];
    }
}
