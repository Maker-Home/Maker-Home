<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Notifications\ShowNotifications;
use App\Http\Middleware\AnswerModal;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * How a member is told (docs/design.md NTF-3, MSG-9, D94), with the client faked: the Notifications page
 * with each type of notice in words and the two calls it makes; the form that chooses a notice's
 * channels, which keeps the last channel of a notice that must reach the person and offers text only
 * with a consent; the change and its refusal in the server's words; and the consent to texts given,
 * refused and withdrawn; and each press acting in place.
 */
final class NotificationsTest extends PortalTestCase
{
    /** The version tag of the consent as {@see consent()} gives it, which a form drawn from it sends back. */
    private const string CONSENT_TAG = '"ra3da215006bc96cb4f8f8436663569f5"';

    /** The version tag of a choice the form was drawn with, as the list of choices gave it. */
    private const string CHOICE_TAG = '"l0d4c976dcb29bb75c7e26cab0251947a"';

    /**
     * The member's path at the API.
     */
    private function person(): string
    {
        return '/api/v1/people/'.$this->personId;
    }

    /**
     * A person's choice for one notice.
     *
     * @param  string  $key  The notice's key.
     * @param  list<string>  $channels  The channels it may go on.
     * @param  list<string>  $chosen  The channels chosen; none for off.
     * @param  bool  $canBeTurnedOff  Whether it may be switched off.
     * @return array<string, mixed>
     */
    private static function preference(string $key, array $channels, array $chosen, bool $canBeTurnedOff = true): array
    {
        return ['etag' => '"r0d4c976dcb29bb75c7e26cab0251947a"', 'notificationKey' => $key, 'channels' => $channels, 'canBeTurnedOff' => $canBeTurnedOff, 'everywhere' => false,
            'chosen' => true, 'wanted' => $chosen !== [], 'chosenChannels' => $chosen];
    }

    /**
     * The person's consent to texts.
     *
     * @param  bool  $consented  Whether they hold one.
     * @return array<string, mixed>
     */
    private static function consent(bool $consented): array
    {
        return ['etag' => '"ra3da215006bc96cb4f8f8436663569f5"', 'wording' => "Texts about your own business only.\nReply STOP to stop them.", 'wordingVersion' => '3', 'consented' => $consented,
            'phone' => $consented ? '15555550100' : null, 'consentedWordingVersion' => $consented ? '3' : null, 'place' => $consented ? 'portal' : null,
            'givenAt' => $consented ? A::MOMENT : null, 'mayBeTexted' => $consented];
    }

    /**
     * Script the person's list of notices: a notice that must reach them, on email alone, and one they may
     * switch off, which is off.
     */
    private function scriptNotices(): void
    {
        $this->api->answer('GET', $this->person().'/notificationPreferences', 200, A::list([
            self::preference('security.passwordChanged', ['email', 'text'], ['email'], false),
            self::preference('events.weeklySummary', ['email', 'chatDirectMessage'], []),
        ]));
    }

    public function test_the_page_names_each_notice_in_words_with_its_channels_from_two_calls(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));

        $page = $this->get('/portal/notifications');

        self::assertPortalPage($page);
        self::assertAccountMenuOffers($page, 'Notifications');
        $page->assertSeeText('Security: password changed')->assertSeeText('Events: weekly summary')->assertSeeText('Email')->assertSeeText('Off')
            ->assertSeeText('always reaches you one way')->assertSeeText('You have not agreed to texts.')
            ->assertDontSeeText('security.passwordChanged')->assertDontSeeText('chatDirectMessage');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="notice"'));
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/notificationPreferences'));
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/textConsent'));
    }

    public function test_the_page_and_a_notices_form_leave_out_no_control_for_want_of_a_permission(): void
    {
        foreach (['/portal/notifications', '/portal/notifications/security.passwordChanged/edit'] as $address) {
            $this->assertControlsDisabledNotLeftOut($address, [], function (): void {
                $this->scriptNotices();
                $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(true));
            });
        }
    }

    public function test_a_refused_list_says_so_in_the_servers_words_and_the_consent_is_still_drawn(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', $this->person().'/notificationPreferences', 429, A::refusal('overLimit', 'Too many requests just now. Try again in a minute.'));
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(true));

        $this->get('/portal/notifications')->assertOk()->assertSeeText('Too many requests just now. Try again in a minute.')
            ->assertSeeText('You agreed to texts at 15555550100.')->assertSee('Withdraw your consent');
    }

    public function test_the_last_channel_of_a_notice_that_must_reach_the_person_cannot_be_cleared_and_text_needs_a_consent(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));

        $form = $this->get('/portal/notifications/security.passwordChanged/edit');

        $form->assertOk()->assertSee('data-mh-modal-body', false)->assertSeeText('Tick another way first to stop this one.')
            ->assertSeeText('Agree to texts on the Notifications page first.');
        $html = (string) $form->getContent();
        $this->assertMatchesRegularExpression('#<input class="form-check-input" type="checkbox" id="noticeChannel-email" value="email"\s+disabled checked#', $html, 'The last channel is ticked and cannot be cleared.');
        $this->assertStringContainsString('<input type="hidden" name="channels[]" value="email">', $html, 'The last channel is still sent.');
        $this->assertMatchesRegularExpression('#id="noticeChannel-text" value="text"\s+name="channels\[\]"\s+disabled#', $html, 'Text is not offered without a consent.');
    }

    public function test_a_notice_that_may_be_switched_off_offers_every_box_and_asks_nothing_of_the_consent_without_text(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();

        $form = $this->get('/portal/notifications/events.weeklySummary/edit');

        $form->assertOk()->assertSeeText('Clear every box to turn it off.')->assertDontSeeText('Tick another way first');
        $this->assertSame([], $this->api->callsTo('GET', $this->person().'/textConsent'), 'The consent is read only where text is a channel.');
    }

    public function test_a_notice_the_list_does_not_hold_is_not_found(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();

        $this->get('/portal/notifications/events.nothingLikeThis/edit')->assertNotFound()->assertSeeText('There is no such notification among yours.');
    }

    public function test_a_change_sends_the_channels_ticked_in_their_order_and_says_what_was_saved(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->person().'/notificationPreferences/events.weeklySummary', 200, self::preference('events.weeklySummary', ['email', 'chatDirectMessage'], ['email', 'chatDirectMessage']));

        $this->put('/portal/notifications/events.weeklySummary', ['channels' => ['email', 'chatDirectMessage', 'email', 'carrierPigeon'], 'etag' => self::CHOICE_TAG])
            ->assertStatus(303)->assertRedirect('/portal/notifications');
        $this->assertSame(self::CHOICE_TAG, $this->api->callsTo('PUT', $this->person().'/notificationPreferences/events.weeklySummary')[0]['headers']['If-Match'] ?? null, 'A change goes with the tag of the choice the form was drawn with.');

        $this->assertSame(['channels' => ['email', 'chatDirectMessage']], $this->api->callsTo('PUT', $this->person().'/notificationPreferences/events.weeklySummary')[0]['body']);
        $this->api->answer('GET', $this->person().'/notificationPreferences', 200, A::list([]));
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->get('/portal/notifications')->assertSeeText('Events: weekly summary now goes by email, then chat direct message.');
    }

    public function test_a_change_saved_in_the_modal_closes_it_and_redraws_the_notifications_saying_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->person().'/notificationPreferences/events.weeklySummary', 200, self::preference('events.weeklySummary', ['email', 'chatDirectMessage'], ['email']));
        $this->scriptNotices();
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->assertMatchesRegularExpression('#/events\.weeklySummary/edit" data-mh-modal(="")? data-mh-target="'.ShowNotifications::CHOICES.'">Edit#', (string) $this->get('/portal/notifications')->getContent());

        $this->call('PUT', '/portal/notifications/events.weeklySummary', ['channels' => ['email'], 'etag' => self::CHOICE_TAG], [], [], InPlace::fromModal(url('/portal/notifications')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/notifications'));
        $this->drawAfresh();
        $this->signInAsMember();
        $this->api->answer('GET', $this->person().'/notificationPreferences', 200, A::list([self::preference('events.weeklySummary', ['email', 'chatDirectMessage'], ['email'])]));
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));
        $html = (string) $this->get('/portal/notifications', InPlace::read(ShowNotifications::CHOICES))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="noticeChannels"[^>]*>Email</td>#', InPlace::part($html, ShowNotifications::CHOICES));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Events: weekly summary now goes by email.</div>', $html);
    }

    public function test_none_ticked_switches_a_notice_off(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->person().'/notificationPreferences/events.weeklySummary', 200, self::preference('events.weeklySummary', ['email'], []));

        $this->put('/portal/notifications/events.weeklySummary', ['etag' => self::CHOICE_TAG])->assertRedirect('/portal/notifications');

        $this->assertSame(['channels' => []], $this->api->callsTo('PUT', $this->person().'/notificationPreferences/events.weeklySummary')[0]['body']);
    }

    public function test_a_refused_change_goes_back_to_the_form_with_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->person().'/notificationPreferences/security.passwordChanged', 422, A::refusal('channelNeeded', 'This notice must reach you, so keep at least one way on.'));

        $this->from('/portal/notifications/security.passwordChanged/edit')
            ->put('/portal/notifications/security.passwordChanged', ['etag' => self::CHOICE_TAG])
            ->assertRedirect('/portal/notifications/security.passwordChanged/edit');

        $this->scriptNotices();
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->get('/portal/notifications/security.passwordChanged/edit')->assertSeeText('This notice must reach you, so keep at least one way on.')
            ->assertSee('data-mh-modal-refusal', false);
    }

    public function test_the_consent_form_shows_the_servers_words_and_the_number_and_agreeing_sends_both(): void
    {
        $this->signInAsMember();
        $this->api->fallback('GET', $this->person(), 200, self::personAnswer($this->personId));
        $this->api->answer('POST', $this->person().'/phoneConfirmations', 202, ['phone' => '+15555550100', 'confirmed' => true, 'codeExpiresAt' => null]);
        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/portal/notifications/texts');
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));

        $this->get('/portal/notifications/texts')->assertOk()->assertSeeText('Texts about your own business only.')->assertSeeText('Reply STOP to stop them.')
            ->assertSeeText('Texts go to +15555550100.')->assertSee('I agree to texts');

        $this->api->answer('PUT', $this->person().'/textConsent', 200, self::consent(true));
        $this->put('/portal/notifications/texts', ['phone' => '+15555550100', 'wordingVersion' => '3', 'etag' => self::CONSENT_TAG])->assertRedirect('/portal/notifications');
        $this->assertSame(['phone' => '+15555550100', 'wordingVersion' => '3'], $this->api->callsTo('PUT', $this->person().'/textConsent')[0]['body']);
        $this->assertSame(self::CONSENT_TAG, $this->api->callsTo('PUT', $this->person().'/textConsent')[0]['headers']['If-Match'] ?? null, 'Agreeing goes with the tag of the consent the form was drawn with.');
    }

    public function test_agreeing_in_the_modal_closes_it_and_redraws_the_card_of_texts_saying_so(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->assertStringContainsString('data-mh-modal data-mh-target="'.ShowNotifications::TEXTS.'" data-testid="agreeToTexts"', (string) $this->get('/portal/notifications')->getContent());
        $this->api->answer('PUT', $this->person().'/textConsent', 200, self::consent(true));

        $this->call('PUT', '/portal/notifications/texts', ['phone' => '+15555550100', 'wordingVersion' => '3', 'etag' => self::CONSENT_TAG], [], [], InPlace::fromModal(url('/portal/notifications')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/notifications'));
        $this->drawAfresh();
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(true));
        $html = (string) $this->get('/portal/notifications', InPlace::read(ShowNotifications::TEXTS))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="textConsentGiven">You agreed to texts at 15555550100.</p>', InPlace::part($html, ShowNotifications::TEXTS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">You agreed to texts at 15555550100.</div>', $html);
    }

    public function test_with_no_phone_number_the_consent_form_says_to_add_one_and_draws_no_button(): void
    {
        $this->signInAsMember(['phone' => null]);
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));

        $this->get('/portal/notifications/texts')->assertOk()->assertSee('data-testid="textConsentNoPhone"', false)->assertDontSee('I agree to texts');
    }

    public function test_a_number_not_confirmed_is_refused_in_the_servers_words_at_the_step_that_asks_for_a_code(): void
    {
        $this->signInAsMember();
        $this->api->answer('PUT', $this->person().'/textConsent', 422, A::refusal('phoneNotConfirmed', 'Confirm your phone number first, from the code we text to it.'));

        $this->put('/portal/notifications/texts', ['phone' => '+15555550100', 'wordingVersion' => '3', 'etag' => self::CONSENT_TAG])->assertRedirect('/portal/notifications/texts');

        $this->get('/portal/notifications/texts')->assertSeeText('Confirm your phone number first, from the code we text to it.')
            ->assertSee('data-testid="beginPhoneConfirmationForm"', false)->assertDontSee('I agree to texts');
        $this->assertCount(0, $this->api->callsTo('GET', $this->person().'/textConsent'), 'The first step draws no wording, so reads none.');
    }

    public function test_withdrawing_the_consent_says_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('DELETE', $this->person().'/textConsent', 200, self::consent(false));

        $this->delete('/portal/notifications/texts', ['etag' => self::CONSENT_TAG])->assertRedirect('/portal/notifications');

        $this->assertCount(1, $this->api->callsTo('DELETE', $this->person().'/textConsent'));
        $this->api->answer('GET', $this->person().'/notificationPreferences', 200, A::list([]));
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->get('/portal/notifications')->assertSeeText('You withdrew your consent to texts.');
    }

    public function test_withdraw_acts_in_place_redrawing_the_card_of_texts_saying_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('DELETE', $this->person().'/textConsent', 200, self::consent(false));

        $this->call('DELETE', '/portal/notifications/texts', ['etag' => self::CONSENT_TAG], [], [], InPlace::pressed(ShowNotifications::TEXTS, url('/portal/notifications')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/notifications'));
        $this->scriptNotices();
        $this->api->answer('GET', $this->person().'/textConsent', 200, self::consent(false));
        $html = (string) $this->get('/portal/notifications', InPlace::read(ShowNotifications::TEXTS))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="textConsentNone"', InPlace::part($html, ShowNotifications::TEXTS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">You withdrew your consent to texts. No texts will be sent to you.</div>', $html);
    }
}
