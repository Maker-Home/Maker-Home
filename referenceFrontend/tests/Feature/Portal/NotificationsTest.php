<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Notifications\ShowNotifications;
use App\Http\Middleware\RespondToModal;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * How a member is told (docs/design.md NTF-3, POR-9, MSG-9, D94), with the client faked: the Notifications page
 * with the notices in the groups the server names, each in words, and the two calls it makes; a group's switch
 * and boxes, which write many choices in one batch, keep a channel a notice that must reach the person needs,
 * and are half ticked where the choices disagree; the form that chooses a notice's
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
     * @param  string  $group  The group it is listed under.
     * @param  bool  $everywhere  Whether it goes by every way whatever is chosen.
     * @return array<string, mixed>
     */
    private static function preference(string $key, array $channels, array $chosen, bool $canBeTurnedOff = true, string $group = 'classesAndEvents', bool $everywhere = false): array
    {
        return ['etag' => '"l0d4c976dcb29bb75c7e26cab0251947a"', 'notificationKey' => $key, 'group' => $group, 'channels' => $channels, 'canBeTurnedOff' => $canBeTurnedOff, 'everywhere' => $everywhere,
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
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([
            self::preference('security.passwordChanged', ['email', 'text'], ['email'], false, 'security'),
            self::preference('events.weeklySummary', ['email', 'chatDirectMessage'], []),
        ]));
    }

    public function test_the_page_names_each_notice_in_words_with_its_channels_from_two_calls(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

        $page = $this->get('/portal/notifications');

        self::assertPortalPage($page);
        self::assertAccountMenuOffers($page, 'Notifications');
        $page->assertSeeText('Password changed')->assertSeeText('Weekly summary')->assertSeeText('Email')->assertSeeText('Off')
            ->assertSeeText('always reaches you one way')->assertSeeText('You have not agreed to texts.')
            ->assertDontSeeText('security.passwordChanged')->assertDontSeeText('chatDirectMessage');
        $this->assertSame(['Classes and events', 'Security'], self::groupTitles($page), 'One card for each group the person has, in the page\'s order, and none for a group they have nothing in.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="notice"'));
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/notificationPreferences'));
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/textConsent'));
    }

    public function test_a_notice_to_a_role_the_person_holds_is_drawn_in_the_card_of_its_group_and_the_five_groups_in_order(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([
            self::preference('security.passwordChanged', ['email'], ['email'], false, 'security'),
            self::preference('sessionRequest.suggested', ['email', 'chatDirectMessage'], ['email'], group: 'teaching'),
            self::preference('events.registered', ['email'], ['email'], false),
            self::preference('membership.canceled', ['email'], ['email'], false, 'membershipAndAccount'),
            self::preference('recovery.paymentFailed', ['email'], ['email'], false, 'billing'),
        ]));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

        $page = $this->get('/portal/notifications')->assertOk();

        $this->assertSame(['Billing', 'Membership and account', 'Classes and events', 'Teaching', 'Security'], self::groupTitles($page), 'Five cards, one for each group, in the page\'s order.');
        $html = (string) $page->getContent();
        $teaching = substr($html, (int) strpos($html, '>Teaching</h2>'), (int) strpos($html, '>Security</h2>') - (int) strpos($html, '>Teaching</h2>'));
        $this->assertStringContainsString('Session request: suggested', $teaching, 'A notice to a role is listed under what it is about.');
    }

    public function test_the_page_and_a_notices_form_leave_out_no_control_for_want_of_a_permission(): void
    {
        foreach (['/portal/notifications', '/portal/notifications/security.passwordChanged/edit'] as $url) {
            $this->assertControlsDisabledNotLeftOut($url, [], function (): void {
                $this->scriptNotices();
                $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(true));
            });
        }
    }

    public function test_a_refused_list_says_so_in_the_servers_words_and_the_consent_is_still_drawn(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', $this->person().'/notificationPreferences', 429, A::refusal('overLimit', 'Too many requests just now. Try again in a minute.'));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(true));

        $this->get('/portal/notifications')->assertOk()->assertSeeText('Too many requests just now. Try again in a minute.')
            ->assertSeeText('You agreed to texts at 15555550100.')->assertSee('Withdraw your consent');
    }

    public function test_the_last_channel_of_a_notice_that_must_reach_the_person_cannot_be_cleared_and_text_needs_a_consent(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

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
        $this->api->respond('PUT', $this->person().'/notificationPreferences/events.weeklySummary', 200, self::preference('events.weeklySummary', ['email', 'chatDirectMessage'], ['email', 'chatDirectMessage']));

        $this->put('/portal/notifications/events.weeklySummary', ['channels' => ['email', 'chatDirectMessage', 'email', 'carrierPigeon'], 'etag' => self::CHOICE_TAG])
            ->assertStatus(303)->assertRedirect('/portal/notifications');
        $this->assertSame(self::CHOICE_TAG, $this->api->callsTo('PUT', $this->person().'/notificationPreferences/events.weeklySummary')[0]['headers']['If-Match'] ?? null, 'A change goes with the tag of the choice the form was drawn with.');

        $this->assertSame(['channels' => ['email', 'chatDirectMessage']], $this->api->callsTo('PUT', $this->person().'/notificationPreferences/events.weeklySummary')[0]['body']);
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([]));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->get('/portal/notifications')->assertSeeText('Notification saved');
    }

    public function test_a_change_saved_in_the_modal_closes_it_and_redraws_the_notifications_saying_so(): void
    {
        $this->signInAsMember();
        $this->api->respond('PUT', $this->person().'/notificationPreferences/events.weeklySummary', 200, self::preference('events.weeklySummary', ['email', 'chatDirectMessage'], ['email']));
        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->assertMatchesRegularExpression('#/events\.weeklySummary/edit" data-mh-modal(="")? data-mh-target="'.ShowNotifications::GROUPS.'">Edit#', (string) $this->get('/portal/notifications')->getContent());

        $this->call('PUT', '/portal/notifications/events.weeklySummary', ['channels' => ['email'], 'etag' => self::CHOICE_TAG], [], [], InPlace::fromModal(url('/portal/notifications')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/notifications'));
        $this->drawAfresh();
        $this->signInAsMember();
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([self::preference('events.weeklySummary', ['email', 'chatDirectMessage'], ['email'])]));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $html = (string) $this->get('/portal/notifications', InPlace::read(ShowNotifications::GROUPS))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="noticeChannels"[^>]*>Email</td>#', InPlace::part($html, ShowNotifications::GROUPS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Notification saved</div>', $html);
    }

    public function test_none_ticked_switches_a_notice_off(): void
    {
        $this->signInAsMember();
        $this->api->respond('PUT', $this->person().'/notificationPreferences/events.weeklySummary', 200, self::preference('events.weeklySummary', ['email'], []));

        $this->put('/portal/notifications/events.weeklySummary', ['etag' => self::CHOICE_TAG])->assertRedirect('/portal/notifications');

        $this->assertSame(['channels' => []], $this->api->callsTo('PUT', $this->person().'/notificationPreferences/events.weeklySummary')[0]['body']);
    }

    public function test_a_refused_change_goes_back_to_the_form_with_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->api->respond('PUT', $this->person().'/notificationPreferences/security.passwordChanged', 422, A::refusal('channelNeeded', 'This notice must reach you, so keep at least one way on.'));

        $this->from('/portal/notifications/security.passwordChanged/edit')
            ->put('/portal/notifications/security.passwordChanged', ['etag' => self::CHOICE_TAG])
            ->assertRedirect('/portal/notifications/security.passwordChanged/edit');

        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->get('/portal/notifications/security.passwordChanged/edit')->assertSeeText('This notice must reach you, so keep at least one way on.')
            ->assertSee('data-mh-modal-refusal', false);
    }

    public function test_the_consent_form_shows_the_servers_words_and_the_number_and_agreeing_sends_both(): void
    {
        $this->signInAsMember();
        $this->api->fallback('GET', $this->person(), 200, self::personResponse($this->personId));
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 202, ['phone' => '+15555550100', 'confirmed' => true, 'codeExpiresAt' => null]);
        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/portal/notifications/texts');
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

        $this->get('/portal/notifications/texts')->assertOk()->assertSeeText('Texts about your own business only.')->assertSeeText('Reply STOP to stop them.')
            ->assertSeeText('Texts go to +15555550100.')->assertSee('I agree to texts');

        $this->api->respond('PUT', $this->person().'/textConsent', 200, self::consent(true));
        $this->put('/portal/notifications/texts', ['phone' => '+15555550100', 'wordingVersion' => '3', 'etag' => self::CONSENT_TAG])->assertRedirect('/portal/notifications');
        $this->assertSame(['phone' => '+15555550100', 'wordingVersion' => '3'], $this->api->callsTo('PUT', $this->person().'/textConsent')[0]['body']);
        $this->assertSame(self::CONSENT_TAG, $this->api->callsTo('PUT', $this->person().'/textConsent')[0]['headers']['If-Match'] ?? null, 'Agreeing goes with the tag of the consent the form was drawn with.');
    }

    public function test_agreeing_in_the_modal_closes_it_and_redraws_the_card_of_texts_saying_so(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->assertStringContainsString('data-mh-modal data-mh-target="'.ShowNotifications::TEXTS_AND_GROUPS.'" data-testid="agreeToTexts"', (string) $this->get('/portal/notifications')->getContent());
        $this->api->respond('PUT', $this->person().'/textConsent', 200, self::consent(true));

        $this->call('PUT', '/portal/notifications/texts', ['phone' => '+15555550100', 'wordingVersion' => '3', 'etag' => self::CONSENT_TAG], [], [], InPlace::fromModal(url('/portal/notifications')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/notifications'));
        $this->drawAfresh();
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(true));
        $html = (string) $this->get('/portal/notifications', InPlace::read(ShowNotifications::TEXTS))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="textConsentGiven">You agreed to texts at 15555550100.</p>', InPlace::part($html, ShowNotifications::TEXTS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Consent given</div>', $html);
    }

    public function test_with_no_phone_number_the_consent_form_says_to_add_one_and_draws_no_button(): void
    {
        $this->signInAsMember(['phone' => null]);
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

        $this->get('/portal/notifications/texts')->assertOk()->assertSee('data-testid="textConsentNoPhone"', false)->assertDontSee('I agree to texts');
    }

    public function test_a_number_not_confirmed_is_refused_in_the_servers_words_at_the_step_that_asks_for_a_code(): void
    {
        $this->signInAsMember();
        $this->api->respond('PUT', $this->person().'/textConsent', 422, A::refusal('phoneNotConfirmed', 'Confirm your phone number first, from the code we text to it.'));

        $this->put('/portal/notifications/texts', ['phone' => '+15555550100', 'wordingVersion' => '3', 'etag' => self::CONSENT_TAG])->assertRedirect('/portal/notifications/texts');

        $this->get('/portal/notifications/texts')->assertSeeText('Confirm your phone number first, from the code we text to it.')
            ->assertSee('data-testid="beginPhoneConfirmationForm"', false)->assertDontSee('I agree to texts');
        $this->assertCount(0, $this->api->callsTo('GET', $this->person().'/textConsent'), 'The first step draws no wording, so reads none.');
    }

    public function test_withdrawing_the_consent_says_so(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', $this->person().'/textConsent', 200, self::consent(false));

        $this->delete('/portal/notifications/texts', ['etag' => self::CONSENT_TAG])->assertRedirect('/portal/notifications');

        $this->assertCount(1, $this->api->callsTo('DELETE', $this->person().'/textConsent'));
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([]));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->get('/portal/notifications')->assertDontSee('data-testid="done"', false);
    }

    public function test_withdraw_acts_in_place_redrawing_the_card_of_texts_saying_so(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', $this->person().'/textConsent', 200, self::consent(false));

        $this->call('DELETE', '/portal/notifications/texts', ['etag' => self::CONSENT_TAG], [], [], InPlace::pressed(ShowNotifications::TEXTS, url('/portal/notifications')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/notifications'));
        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $html = (string) $this->get('/portal/notifications', InPlace::read(ShowNotifications::TEXTS))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="textConsentNone"', InPlace::part($html, ShowNotifications::TEXTS));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_a_chat_direct_message_is_named_by_the_chat_service_that_carries_it(): void
    {
        $this->api->respond('GET', '/api/v1/organization', 200, ['etag' => '"ra62450c182c016df3a72a27061e51dc8"', ...A::organization('UTC'), 'chatTransportName' => 'Slack']);
        $this->signInAsMember();
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([
            self::preference('events.registered', ['email', 'chatDirectMessage'], ['chatDirectMessage', 'email'], false),
        ]));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

        $page = $this->get('/portal/notifications');

        $page->assertOk()->assertSeeText('Slack direct message, then email')->assertDontSeeText('Chat direct message');
        $this->assertStringContainsString('Slack direct message</span>', (string) $page->getContent(), 'The group\'s box names the service too.');
    }

    public function test_a_groups_switch_and_boxes_stand_as_its_choices_do(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([
            self::preference('events.waitlistOpened', ['email', 'chatDirectMessage'], ['email']),
            self::preference('events.signReminder', ['email', 'chatDirectMessage'], []),
            self::preference('events.registered', ['email', 'chatDirectMessage'], ['email'], false),
            self::preference('events.purchaseConfirmed', ['email'], ['email'], false),
            self::preference('billing.cardExpired', ['email', 'chatDirectMessage'], ['email', 'chatDirectMessage'], false, 'billing', true),
            self::preference('payment.received', ['email', 'chatDirectMessage'], ['chatDirectMessage'], false, 'billing'),
        ]));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

        $html = (string) $this->get('/portal/notifications')->assertOk()->getContent();

        $classes = substr($html, (int) strpos($html, 'id="noticeGroupClassesAndEventsTitle"'));
        $this->assertMatchesRegularExpression('#id="noticeGroupClassesAndEvents-optional" name="optional" value="on"[^>]*data-mh-send-on-change[^>]*data-mh-mixed#', $classes, 'One of two that may be turned off is on, so the switch is half ticked.');
        $this->assertStringContainsString('2 of 4 can be turned off.', $classes);
        $this->assertMatchesRegularExpression('#id="noticeGroupClassesAndEvents-channel-email"[^>]*checked[^>]*disabled#', $classes, 'Clearing email would leave a notice that must reach the person with none.');
        $this->assertStringContainsString('<input type="hidden" name="channels[]" value="email">', $classes, 'The locked box is still sent.');
        $this->assertStringContainsString('1 of these go by email alone, whatever you tick.', $classes);
        $billing = substr($html, 0, (int) strpos($html, 'id="noticeGroupClassesAndEventsTitle"'));
        $this->assertStringContainsString('data-testid="noticeGroupAlwaysOn">Always on</span>', $billing);
        $this->assertMatchesRegularExpression('#id="noticeGroupBilling-channel-email"[^>]*data-mh-mixed#', $billing, 'One goes by email and one does not.');
        $this->assertStringContainsString('1 of these go by every way you have', $billing);
        $this->assertStringContainsString('Always on, every way', $billing);
    }

    public function test_a_press_on_a_group_writes_every_choice_it_changes_in_one_batch_and_redraws_the_group(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([
            self::preference('events.waitlistOpened', ['email', 'chatDirectMessage'], ['email']),
            self::preference('events.signReminder', ['email', 'chatDirectMessage'], ['chatDirectMessage', 'email']),
            self::preference('events.registered', ['email', 'chatDirectMessage'], ['email'], false),
            self::preference('events.purchaseConfirmed', ['email'], ['email'], false),
            self::preference('billing.cardExpired', ['email', 'chatDirectMessage'], ['email'], false, 'billing'),
        ]));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->api->respond('POST', $this->person().'/notificationPreferences/batchChange', 200, ['notificationPreferences' => []]);

        $this->call('PUT', '/portal/notifications/groups/classesAndEvents', ['drawnOptional' => 'on', 'channels' => ['email', 'chatDirectMessage'], 'drawnChannels' => ['email' => 'on', 'chatDirectMessage' => 'mixed']], [], [], InPlace::pressed(ShowNotifications::GROUPS, url('/portal/notifications')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/notifications'));

        $sent = $this->api->callsTo('POST', $this->person().'/notificationPreferences/batchChange');
        $this->assertCount(1, $sent, 'One batch for the whole press.');
        $this->assertSame(['changes' => [
            ['notificationKey' => 'events.waitlistOpened', 'etag' => self::CHOICE_TAG, 'channels' => []],
            ['notificationKey' => 'events.signReminder', 'etag' => self::CHOICE_TAG, 'channels' => []],
            ['notificationKey' => 'events.registered', 'etag' => self::CHOICE_TAG, 'channels' => ['email', 'chatDirectMessage']],
        ]], $sent[0]['body'], 'The switch turned off both that may be; the newly ticked box adds chat to the one that must reach the person; the notice that goes by email alone and the other group are not touched.');
    }

    public function test_a_refused_batch_is_drawn_in_the_groups_card_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $this->api->respond('POST', $this->person().'/notificationPreferences/batchChange', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));

        $this->from('/portal/notifications')->put('/portal/notifications/groups/classesAndEvents', ['drawnOptional' => 'off', 'optional' => 'on', 'drawnChannels' => ['email' => 'off', 'chatDirectMessage' => 'off']])
            ->assertRedirect('/portal/notifications');

        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
        $html = (string) $this->get('/portal/notifications')->getContent();
        $this->assertStringContainsString('Someone changed this since you opened it.', InPlace::part($html, ShowNotifications::GROUPS));
    }

    /**
     * The titles of the groups' cards, in the page's order.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @return list<string>
     */
    private static function groupTitles(TestResponse $page): array
    {
        preg_match_all('#<h2 class="card-title" id="noticeGroup[A-Za-z]+Title">([^<]+)</h2>#', (string) $page->getContent(), $titles);

        return $titles[1];
    }
}
