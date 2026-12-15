<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Events\EventSettings\ShowEventSettings;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\Events\EventSettingCards;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\EventTermsAnswers;
use Tests\Support\Admin\ViolationAnswers;
use Tests\Support\InPlace;

/**
 * The Event settings page (docs/design.md ADM-21, EVT-7, EVT-44), with the client faked: its card Registration
 * and cancellation drawn with the four settings and each one's tag, Switch pricing level empty where none is
 * allowed and saved so where it is emptied, last in the menu's events group; its Save
 * sending each setting typed otherwise, by setSetting with that setting's tag, in place, after a
 * reauthentication where the server asks one; a field left empty refused with nothing sent; a refusal drawn
 * in the card in the server's words with what was typed kept; and every control drawn disabled without the
 * permission to change settings; its second card, Reviews, drawn with the setting whether a course's
 * classes ask their attendees for a review and saved by setSetting with its tag, in place; and the cards drawn
 * from a list of settings, Waiting list default under Defaults and those of the part Every class and event,
 * each setting by its declared type, each card saved on its own.
 */
final class EventSettingsPageTest extends AdminScreenTestCase
{
    /** An admin who may change settings. */
    private const array MANAGER = ['system.setting.view', 'system.setting.edit'];

    /** The page. */
    private const string PAGE = 'http://localhost/admin/eventSettings';

    /** The settings of the cards drawn from a list that are not whole numbers, with their values. */
    private const array NOT_NUMBERS = ['eventWaitlistMode' => 'everyone', 'eventEarlyCheckInRefused' => false, 'eventSignRemindersEnabled' => true];

    /** The settings as the card reads them. */
    private const array VALUES = ['eventRegistrationClosesHoursBefore' => 2, 'eventPricingLevelChangeHoursBefore' => -1, 'eventCancelHoursBefore' => 48, 'eventCancellationFeePercent' => 75];

    public function test_the_card_is_drawn_with_each_setting_and_its_tag(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptSettings();

        $page = $this->get('/admin/eventSettings');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Event settings', 'Events');
        $page->assertSee('What every course and event follows unless its own page sets otherwise.');
        $page->assertSeeInOrder(['Registration and cancellation', 'Before the class starts', 'Until', 'Registration closes', 'Switch pricing level', 'Not allowed', 'Cancel for a full refund', 'Cancellation fee after deadline', 'Save']);
        $card = InPlace::part((string) $page->getContent(), ShowEventSettings::TERMS);
        $document = HTMLDocument::createFromString('<!doctype html><body>'.$card, LIBXML_NOERROR);
        $value = static fn (string $name): string => (string) $document->querySelector('[name="'.$name.'"]')?->getAttribute('value');
        $this->assertSame(['2', '', '2', '75'], [$value('registrationClosesHoursBefore[amount]'), $value('pricingLevelChangeHoursBefore[amount]'), $value('cancelHoursBefore[amount]'), $value('cancellationFeePercent')]);
        $this->assertSame('days', $document->querySelector('[name="cancelHoursBefore[unit]"] option[selected]')?->getAttribute('value'), 'Two days are drawn in days.');
        foreach (array_keys(self::VALUES) as $key) {
            $this->assertSame(ViolationAnswers::setting($key, 0)['etag'], $value('etag['.$key.']'), 'Each setting carries its own tag.');
        }
        $this->assertSame(['2', '-1', '48', '75'], [$value('drawn[registrationClosesHoursBefore]'), $value('drawn[pricingLevelChangeHoursBefore]'), $value('drawn[cancelHoursBefore]'), $value('drawn[cancellationFeePercent]')]);
    }

    public function test_switch_pricing_level_saves_its_hours_and_emptied_saves_no_switching(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/eventPricingLevelChangeHoursBefore', 200, ViolationAnswers::setting('eventPricingLevelChangeHoursBefore', -1));
        $this->scriptSettings(['eventPricingLevelChangeHoursBefore' => 24]);

        $this->call('POST', '/admin/eventSettings/terms', [...self::form(), 'drawn' => [...self::form()['drawn'], 'pricingLevelChangeHoursBefore' => '24']], [], [], InPlace::pressed(ShowEventSettings::TERMS, self::PAGE))
            ->assertNoContent();
        $this->call('POST', '/admin/eventSettings/terms', [...self::form(), 'pricingLevelChangeHoursBefore' => ['amount' => '2', 'unit' => 'days']], [], [], InPlace::pressed(ShowEventSettings::TERMS, self::PAGE))
            ->assertNoContent();

        $sent = array_map(static fn (array $call): mixed => json_decode((string) json_encode($call['body']), true), $this->api->callsTo('PUT', '/api/v1/settings/eventPricingLevelChangeHoursBefore'));
        $this->assertSame([['value' => -1], ['value' => 48]], $sent, 'Emptied, it allows no switching; typed, it is its hours.');
    }

    public function test_save_sends_each_setting_changed_with_its_tag_and_redraws_the_card_in_place(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/eventCancelHoursBefore', 200, ViolationAnswers::setting('eventCancelHoursBefore', 72));
        $this->api->respond('PUT', '/api/v1/settings/eventCancellationFeePercent', 200, ViolationAnswers::setting('eventCancellationFeePercent', 50));
        $this->scriptSettings();

        $this->call('POST', '/admin/eventSettings/terms', [...self::form(), 'cancelHoursBefore' => ['amount' => '3', 'unit' => 'days'], 'cancellationFeePercent' => '50'], [], [], InPlace::pressed(ShowEventSettings::TERMS, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowEventSettings::TERMS))->assertOk()->getContent();

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/eventRegistrationClosesHoursBefore'), 'A setting typed as drawn is not sent.');
        $cancel = $this->api->callsTo('PUT', '/api/v1/settings/eventCancelHoursBefore');
        $fee = $this->api->callsTo('PUT', '/api/v1/settings/eventCancellationFeePercent');
        $this->assertSame([['value' => 72]], array_map(static fn (array $call): mixed => json_decode((string) json_encode($call['body']), true), $cancel));
        $this->assertSame([['value' => 50]], array_map(static fn (array $call): mixed => json_decode((string) json_encode($call['body']), true), $fee));
        $this->assertSame(ViolationAnswers::setting('eventCancelHoursBefore', 0)['etag'], $cancel[0]['headers']['If-Match']);
        $this->assertSame(ViolationAnswers::setting('eventCancellationFeePercent', 0)['etag'], $fee[0]['headers']['If-Match']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Event settings saved</div>', $html);
    }

    public function test_a_field_left_empty_is_refused_beside_it_and_nothing_is_sent(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptSettings();

        $this->from(self::PAGE)->post('/admin/eventSettings/terms', [...self::form(), 'cancelHoursBefore' => ['amount' => '', 'unit' => 'hours'], 'cancellationFeePercent' => '50'])->assertRedirect(self::PAGE);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/eventCancellationFeePercent'));
        $this->get(self::PAGE)->assertSee('Enter a number.');
    }

    public function test_a_refusal_is_drawn_in_the_card_in_the_servers_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/eventCancellationFeePercent', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->scriptSettings(['eventCancellationFeePercent' => 60]);

        $this->call('POST', '/admin/eventSettings/terms', [...self::form(), 'cancellationFeePercent' => '50'], [], [], InPlace::pressed(ShowEventSettings::TERMS, self::PAGE))
            ->assertRedirect(self::PAGE);
        $card = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowEventSettings::TERMS))->assertOk()->getContent(), ShowEventSettings::TERMS);

        $this->assertMatchesRegularExpression('#data-code="changedSinceRead".*Someone changed this since you opened it\..*data-testid="eventTermsFields"#s', $card, 'The refusal stands above the table.');
        $this->assertMatchesRegularExpression('#name="cancellationFeePercent"\s+value="50"#', $card, 'What was typed is kept, as every form keeps it after a refusal.');
    }

    public function test_a_save_the_server_asks_a_reauthentication_of_is_sent_again_after_it(): void
    {
        $this->signInHolding(self::MANAGER);

        $again = $this->sendThroughReauthentication('PUT', '/api/v1/settings/eventRegistrationClosesHoursBefore', 200, ViolationAnswers::setting('eventRegistrationClosesHoursBefore', 5), '/admin/eventSettings', 'POST', '/admin/eventSettings/terms',
            [...self::form(), 'registrationClosesHoursBefore' => ['amount' => '5', 'unit' => 'hours']], 'setSetting', ['settingKey' => 'eventRegistrationClosesHoursBefore']);

        $again->assertRedirect(self::PAGE);
        $this->assertSame('Event settings saved', session('admin.done'));
    }

    public function test_the_reviews_card_is_drawn_with_its_setting_and_its_save_sends_it_with_its_tag_in_place(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/classReviewsAsked', 200, EventTermsAnswers::reviews(false));
        $this->scriptSettings();

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEventSettings::REVIEWS);
        $document = HTMLDocument::createFromString('<!doctype html><body>'.$card, LIBXML_NOERROR);
        $this->assertStringContainsString('Ask attendees for a review', $card);
        $this->assertTrue($document->querySelector('#eventReviews-classReviewsAsked')?->hasAttribute('checked'), 'The switch is drawn as the setting holds it.');
        $this->assertSame(EventTermsAnswers::reviews(true)['etag'], $document->querySelector('[name="etag"]')?->getAttribute('value'));
        $this->assertSame('1', $document->querySelector('[name="drawn"]')?->getAttribute('value'));

        $this->call('POST', '/admin/eventSettings/reviews', ['etag' => EventTermsAnswers::reviews(true)['etag'], 'drawn' => '1', 'classReviewsAsked' => '0'], [], [], InPlace::pressed(ShowEventSettings::REVIEWS, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);

        $sent = $this->api->callsTo('PUT', '/api/v1/settings/classReviewsAsked');
        $this->assertSame([['value' => false]], array_map(static fn (array $call): mixed => json_decode((string) json_encode($call['body']), true), $sent));
        $this->assertSame(EventTermsAnswers::reviews(true)['etag'], $sent[0]['headers']['If-Match']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/eventCancelHoursBefore'), 'The card saves its own setting alone.');
    }

    public function test_the_page_draws_both_parts_and_every_card_with_each_setting_by_its_type(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->scriptSettings();

        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $page->assertSeeInOrder(['Defaults', 'What every course and event follows unless its own page sets otherwise.', 'Registration and cancellation', 'Reviews', 'Waiting list default',
            'Every class and event', 'These apply to every class and event. No course or event changes them.', 'Check-in', 'After a class', 'Review windows', 'Registering', 'Waiting list', 'Repeats']);
        foreach (explode(' ', EventSettingCards::PARTS) as $part) {
            $this->assertNotSame('', InPlace::part($html, $part), 'The cards of each part are a part a Save redraws.');
        }
        foreach (EventSettingCards::CARDS as $card => $listed) {
            $part = self::card($html, EventSettingCards::form($card));
            foreach (array_keys($listed['settings']) as $key) {
                $this->assertStringContainsString('name="etag['.$key.']"', $part, 'Each setting carries its own tag in its card.');
            }
        }
        $this->assertSame('12', $document->querySelector('#eventSettingCheckIn-eventEarlyCheckInMinutes')?->getAttribute('value'), 'A whole number is drawn as it is held.');
        $this->assertStringContainsString('<span class="input-group-text">minutes</span>', self::card($html, 'eventSettingCheckIn'), 'With its unit in words.');
        $this->assertStringContainsString('<span class="input-group-text">seconds</span>', self::card($html, 'eventSettingRegistering'));
        $refused = $document->querySelector('#eventSettingCheckIn-eventEarlyCheckInRefused');
        $this->assertNotNull($refused);
        $this->assertSame('checkbox', $refused->getAttribute('type'), 'A yes-or-no is a switch.');
        $this->assertFalse($refused->hasAttribute('checked'));
        $this->assertTrue($document->querySelector('#eventSettingRegistering-eventSignRemindersEnabled')?->hasAttribute('checked'));
        $this->assertStringContainsString('name="eventWaitlistMode" value="everyone" checked', self::card($html, 'eventSettingWaitlistDefault'), 'The waiting list default is its choices.');
        $this->assertSame('/admin/settings/classReviewQuestions', parse_url((string) $document->querySelector('[data-testid="eventSettingReviewWindows-more"]')?->getAttribute('href'), PHP_URL_PATH), 'The questions link to their own page.');
        $this->assertStringContainsString(EventSettingCards::MORE, $html);
    }

    public function test_a_cards_save_sends_a_number_and_a_switch_changed_by_their_types_with_their_tags_in_place(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/eventEarlyCheckInMinutes', 200, ViolationAnswers::setting('eventEarlyCheckInMinutes', 30));
        $this->api->respond('PUT', '/api/v1/settings/eventEarlyCheckInRefused', 200, self::answer('eventEarlyCheckInRefused', 'boolean', true));
        $this->scriptSettings();
        $form = [
            'etag' => ['eventEarlyCheckInMinutes' => ViolationAnswers::setting('eventEarlyCheckInMinutes', 0)['etag'], 'eventEarlyCheckInRefused' => self::answer('eventEarlyCheckInRefused', 'boolean', false)['etag']],
            'drawn' => ['eventEarlyCheckInMinutes' => '12', 'eventEarlyCheckInRefused' => '0'],
            'type' => ['eventEarlyCheckInMinutes' => 'integer', 'eventEarlyCheckInRefused' => 'boolean'],
            'eventEarlyCheckInMinutes' => '30',
            'eventEarlyCheckInRefused' => '1',
        ];

        $this->call('POST', '/admin/eventSettings/cards/checkIn', $form, [], [], InPlace::pressed(EventSettingCards::PARTS, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);

        $minutes = $this->api->callsTo('PUT', '/api/v1/settings/eventEarlyCheckInMinutes');
        $refused = $this->api->callsTo('PUT', '/api/v1/settings/eventEarlyCheckInRefused');
        $this->assertSame([['value' => 30]], array_map(static fn (array $call): mixed => json_decode((string) json_encode($call['body']), true), $minutes));
        $this->assertSame([['value' => true]], array_map(static fn (array $call): mixed => json_decode((string) json_encode($call['body']), true), $refused));
        $this->assertSame($form['etag']['eventEarlyCheckInMinutes'], $minutes[0]['headers']['If-Match']);
        $this->assertSame($form['etag']['eventEarlyCheckInRefused'], $refused[0]['headers']['If-Match']);
        $this->assertSame('Event settings saved', session('admin.done'));
    }

    public function test_the_waiting_list_default_saves_the_way_chosen(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->respond('PUT', '/api/v1/settings/eventWaitlistMode', 200, self::answer('eventWaitlistMode', 'text', 'inTurn'));
        $this->scriptSettings();
        $etag = self::answer('eventWaitlistMode', 'text', 'everyone')['etag'];

        $this->call('POST', '/admin/eventSettings/cards/waitlistDefault', ['etag' => ['eventWaitlistMode' => $etag], 'drawn' => ['eventWaitlistMode' => 'everyone'], 'type' => ['eventWaitlistMode' => 'text'], 'eventWaitlistMode' => 'inTurn'],
            [], [], InPlace::pressed(EventSettingCards::PARTS, self::PAGE))->assertNoContent();

        $sent = $this->api->callsTo('PUT', '/api/v1/settings/eventWaitlistMode');
        $this->assertSame([['value' => 'inTurn']], array_map(static fn (array $call): mixed => json_decode((string) json_encode($call['body']), true), $sent));
        $this->assertSame($etag, $sent[0]['headers']['If-Match']);
    }

    public function test_without_the_permission_to_change_settings_every_control_is_drawn_disabled(): void
    {
        $this->signInHolding(['system.setting.view']);
        $this->scriptSettings();

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEventSettings::TERMS);

        InPlace::assertDisabledIn($card, 'saveEventTerms', ShowEventSettings::NO_PERMISSION);
        $this->assertMatchesRegularExpression('#<fieldset[^>]*\bdisabled\b[^>]*data-testid="eventTermsFields"|<fieldset[^>]*data-testid="eventTermsFields"[^>]*\bdisabled\b#', $card, 'The fields are drawn disabled, never left out.');
        $this->assertStringContainsString('data-testid="eventTermsFields-noPermission">'.NoPermission::WORDS.'</p>', $card);
        $this->assertStringNotContainsString('type="submit"', $card);
        $reviews = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowEventSettings::REVIEWS);
        InPlace::assertDisabledIn($reviews, 'saveEventReviews', ShowEventSettings::NO_PERMISSION);
        $this->assertTrue(HTMLDocument::createFromString('<!doctype html><body>'.$reviews, LIBXML_NOERROR)->querySelector('#eventReviews-classReviewsAsked')?->hasAttribute('disabled'), 'The switch is drawn disabled, never left out.');
        $checkIn = self::card((string) $this->get(self::PAGE)->assertOk()->getContent(), 'eventSettingCheckIn');
        InPlace::assertDisabledIn($checkIn, 'saveEventSettingCheckIn', ShowEventSettings::NO_PERMISSION);
        $checkInFields = HTMLDocument::createFromString('<!doctype html><body>'.$checkIn, LIBXML_NOERROR);
        $this->assertTrue($checkInFields->querySelector('#eventSettingCheckIn-eventEarlyCheckInMinutes')?->hasAttribute('disabled'), 'A number is drawn disabled, never left out.');
        $this->assertTrue($checkInFields->querySelector('#eventSettingCheckIn-eventEarlyCheckInRefused')?->hasAttribute('disabled'), 'A switch is drawn disabled, never left out.');
        $this->assertControlsDisabledNotLeftOut('/admin/eventSettings', [PermissionKey::SystemSettingView], function (): void {
            $this->scriptSettings();
        });
    }

    /**
     * Answer each read of the four settings of the terms, the setting of reviews, on, and each setting of the
     * cards drawn from a list: 12 where it is a whole number, else as {@see NOT_NUMBERS} holds it.
     *
     * @param  array<string, int>  $values  The values that differ from {@see VALUES}.
     */
    private function scriptSettings(array $values = []): void
    {
        foreach ([...self::VALUES, ...$values] as $key => $value) {
            $this->api->fallback('GET', '/api/v1/settings/'.$key, 200, ViolationAnswers::setting($key, $value));
        }
        $this->api->fallback('GET', '/api/v1/settings/'.EventTermsAnswers::REVIEWS, 200, EventTermsAnswers::reviews(true));
        foreach (EventSettingCards::keys() as $key) {
            $value = self::NOT_NUMBERS[$key] ?? 12;
            $this->api->fallback('GET', '/api/v1/settings/'.$key, 200, is_int($value) ? ViolationAnswers::setting($key, $value) : self::answer($key, is_bool($value) ? 'boolean' : 'text', $value));
        }
    }

    /**
     * One card drawn from the list of its settings, whole, found by its name for the tests.
     *
     * @param  string  $html  The page.
     * @param  string  $form  The card's form's name ({@see EventSettingCards::form()}).
     */
    private static function card(string $html, string $form): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $card = $document->querySelector('[data-testid="'.$form.'"]');
        self::assertNotNull($card, 'The page draws the card '.$form.'.');

        return $document->saveHtml($card);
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
        return ['key' => $key, 'etag' => '"r'.substr(md5($key), 0, 32).'"', 'secret' => false, 'isSet' => true, 'type' => $type, 'keyed' => false, 'value' => $value, 'updatedAt' => A::MOMENT, 'default' => $value];
    }

    /**
     * The card's form as drawn, each setting's tag and value as the read gave them.
     *
     * @return array<string, mixed>
     */
    private static function form(): array
    {
        $etags = [];
        foreach (array_keys(self::VALUES) as $key) {
            $etags[$key] = ViolationAnswers::setting($key, 0)['etag'];
        }

        return [
            'etag' => $etags,
            'drawn' => ['registrationClosesHoursBefore' => '2', 'pricingLevelChangeHoursBefore' => '-1', 'cancelHoursBefore' => '48', 'cancellationFeePercent' => '75'],
            'registrationClosesHoursBefore' => ['amount' => '2', 'unit' => 'hours'],
            'pricingLevelChangeHoursBefore' => ['amount' => '', 'unit' => 'hours'],
            'cancelHoursBefore' => ['amount' => '2', 'unit' => 'days'],
            'cancellationFeePercent' => '75',
        ];
    }
}
