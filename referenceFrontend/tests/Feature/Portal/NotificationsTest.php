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
 * How a member is told, with the client faked: the Notifications page with the notices in the groups the server names
 * and the two calls it makes, a group's switch and boxes writing many choices in one batch and keeping a channel a
 * notice that must reach the person needs, no notice set by itself, the consent to texts given, refused and withdrawn,
 * and each press acting in place (NTF-3, POR-9, MSG-9).
 */
final class NotificationsTest extends PortalTestCase
{
    /** The version tag of the consent as {@see consent()} gives it, which a form drawn from it sends back. */
    private const string CONSENT_TAG = '"ra3da215006bc96cb4f8f8436663569f5"';

    /**
     * The press both tests send: the switch on, and email and chat ticked, chat's box drawn mixed, with the tag the
     * page drew for each choice of the group.
     *
     * @var array<string, mixed>
     */
    private const array PRESS = ['drawnOptional' => 'on', 'channels' => ['email', 'chatDirectMessage'], 'drawnChannels' => ['email' => 'on', 'chatDirectMessage' => 'mixed'],
        'etag' => ['events.waitlistOpened' => '"l00000000000000000000000000000001"', 'events.signReminder' => '"l00000000000000000000000000000002"', 'events.registered' => '"l00000000000000000000000000000003"', 'events.purchaseConfirmed' => '"l00000000000000000000000000000004"']];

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
        return ['etag' => '"ra3da215006bc96cb4f8f8436663569f5"', 'wording' => "Texts about your membership only.\nReply STOP to stop them.", 'wordingVersion' => '3', 'consented' => $consented,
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

    public function test_the_page_draws_a_card_for_each_group_and_no_notice_by_itself_from_two_calls(): void
    {
        $this->signInAsMember();
        $this->scriptNotices();
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

        $page = $this->get('/portal/notifications');

        self::assertPortalPage($page);
        self::assertAccountMenuOffers($page, 'Notifications');
        $page->assertSeeText('Email')->assertSeeText('always reaches you one way')->assertSeeText('You have not agreed to texts.')
            ->assertDontSeeText('Password changed')->assertDontSeeText('Weekly summary')->assertDontSeeText('security.passwordChanged')
            ->assertDontSee('/portal/notifications/security.passwordChanged', false);
        $this->assertSame(['Classes and events', 'Security'], self::groupTitles($page), 'One card for each group the person has, in the page\'s order, and none for a group they have nothing in.');
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/notificationPreferences'));
        $this->assertCount(1, $this->api->callsTo('GET', $this->person().'/textConsent'));
    }

    public function test_a_notice_to_a_role_the_person_holds_draws_the_card_of_its_group_and_the_five_groups_stand_in_order(): void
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
    }

    public function test_the_page_leaves_out_no_control_for_want_of_a_permission(): void
    {
        $this->assertControlsDisabledNotLeftOut('/portal/notifications', [], function (): void {
            $this->scriptNotices();
            $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(true));
        });
    }

    public function test_a_refused_list_says_so_in_the_servers_words_and_the_consent_is_still_drawn(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', $this->person().'/notificationPreferences', 429, A::refusal('overLimit', 'Too many requests just now. Try again in a minute.'));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(true));

        $this->get('/portal/notifications')->assertOk()->assertSeeText('Too many requests. Wait 60 seconds and reload.')
            ->assertSeeText('You agreed to texts at 15555550100.')->assertSee('Withdraw your consent');
    }

    public function test_the_consent_form_shows_the_servers_words_and_the_number_and_agreeing_sends_both(): void
    {
        $this->signInAsMember();
        $this->api->fallback('GET', $this->person(), 200, self::personResponse($this->personId));
        $this->api->respond('POST', $this->person().'/phoneConfirmations', 202, ['phone' => '+15555550100', 'confirmed' => true, 'codeExpiresAt' => null]);
        $this->post('/portal/notifications/texts/confirmations', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/portal/notifications/texts');
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

        $this->get('/portal/notifications/texts')->assertOk()->assertSeeText('Texts about your membership only.')->assertSeeText('Reply STOP to stop them.')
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

        $page->assertOk()->assertDontSeeText('Chat direct message');
        $this->assertStringContainsString('Slack direct message</span>', (string) $page->getContent(), 'The group\'s box names the service.');
    }

    public function test_a_groups_switch_and_boxes_stand_as_its_choices_do(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([
            self::preference('events.waitlistOpened', ['email', 'chatDirectMessage'], ['email']),
            self::preference('events.signReminder', ['email', 'chatDirectMessage'], []),
            self::preference('events.registered', ['email', 'chatDirectMessage'], ['email'], false),
            self::preference('events.purchaseConfirmed', ['email'], ['email'], false),
            self::preference('security.secondFactorReset', ['email', 'chatDirectMessage'], ['email', 'chatDirectMessage'], false, 'security', true),
            self::preference('security.passwordChanged', ['email', 'chatDirectMessage'], ['chatDirectMessage'], false, 'security'),
        ]));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));

        $html = (string) $this->get('/portal/notifications')->assertOk()->getContent();

        $classes = substr($html, (int) strpos($html, 'id="noticeGroupClassesAndEventsTitle"'));
        $this->assertMatchesRegularExpression('#id="noticeGroupClassesAndEvents-optional" name="optional" value="on"[^>]*data-mh-send-on-change[^>]*data-mh-mixed#', $classes, 'One of two that may be turned off is on, so the switch is half ticked.');
        $this->assertStringContainsString('2 of 4 can be turned off.', $classes);
        $this->assertMatchesRegularExpression('#id="noticeGroupClassesAndEvents-channel-email"[^>]*checked[^>]*disabled#', $classes, 'Clearing email would leave a notice that must reach the person with none.');
        $this->assertStringContainsString('<input type="hidden" name="channels[]" value="email">', $classes, 'The locked box is still sent.');
        $this->assertStringContainsString('1 of these go by email alone, whatever you tick.', $classes);
        $security = substr($html, (int) strpos($html, 'id="noticeGroupSecurityTitle"'));
        $this->assertStringContainsString('data-testid="noticeGroupAlwaysOn">Always on</span>', $security);
        $this->assertMatchesRegularExpression('#id="noticeGroupSecurity-channel-email"[^>]*data-mh-mixed#', $security, 'One goes by email and one does not.');
        $this->assertStringContainsString('1 of these go by every way you have', $security);
    }

    public function test_a_group_whose_every_notice_goes_everywhere_and_none_can_be_turned_off_draws_no_form_and_says_how_they_reach_the_person(): void
    {
        $this->api->respond('GET', '/api/v1/organization', 200, ['etag' => '"ra62450c182c016df3a72a27061e51dc8"', ...A::organization('UTC'), 'chatTransportName' => 'Slack']);
        $this->signInAsMember();
        $this->scriptFixedGroup();

        $html = (string) $this->get('/portal/notifications')->assertOk()->getContent();

        $billing = substr($html, 0, (int) strpos($html, 'id="noticeGroupSecurityTitle"'));
        $this->assertStringContainsString('id="noticeGroupBillingTitle"', $billing, 'The card of the group is drawn.');
        $this->assertStringContainsString('There is nothing to choose here. Each of these always reaches you by every way you have: by email and by Slack direct message where your account is linked. Email goes to both your addresses where you keep a separate one for messages. A text is sent only about a payment problem, and only if you agreed to texts.', $billing);
        $this->assertStringNotContainsString('noticeGroupForm', $billing, 'No form, so no switch and no box to choose with.');
        $this->assertStringNotContainsString('noticeGroupChannel', $billing);
        $this->assertStringContainsString('data-testid="noticeGroupForm"', substr($html, strlen($billing)), 'A group with something to choose still draws its form.');
    }

    public function test_a_press_on_a_group_that_has_nothing_to_choose_sends_no_choice(): void
    {
        $this->signInAsMember();
        $this->scriptFixedGroup();

        $this->call('PUT', '/portal/notifications/groups/billing', ['channels' => ['email'], 'drawnChannels' => ['email' => 'on', 'chatDirectMessage' => 'on']], [], [], InPlace::pressed(ShowNotifications::GROUPS, url('/portal/notifications')))
            ->assertNoContent();

        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] === 'PUT')));
    }

    public function test_a_press_on_a_group_sets_each_choice_it_changes_by_a_call_of_its_own_with_its_tag_and_redraws_the_group(): void
    {
        $this->signInAsMember();
        $this->scriptPressedGroup();
        foreach (['events.waitlistOpened', 'events.signReminder', 'events.registered'] as $key) {
            $this->api->respond('PUT', $this->person().'/notificationPreferences/'.$key, 200, self::preference($key, ['email', 'chatDirectMessage'], []));
        }

        $this->call('PUT', '/portal/notifications/groups/classesAndEvents', self::PRESS, [], [], InPlace::pressed(ShowNotifications::GROUPS, url('/portal/notifications')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/notifications'));

        $sent = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] === 'PUT'));
        $this->assertSame([
            ['events.waitlistOpened', self::tag(1), ['channels' => []]],
            ['events.signReminder', self::tag(2), ['channels' => []]],
            ['events.registered', self::tag(3), ['channels' => ['email', 'chatDirectMessage']]],
        ], array_map(static fn (array $call): array => [basename($call['path']), $call['headers']['If-Match'] ?? null, $call['body']], $sent),
            'The switch turned off both that may be; the newly ticked box adds chat to the one that must reach the person; each goes in the list\'s order with the tag the page drew for it, not the one read anew; the notice that goes by email alone and the other group are not touched.');
    }

    public function test_the_first_refused_choice_stops_the_rest_and_is_drawn_in_the_groups_card_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->scriptPressedGroup();
        $this->api->respond('PUT', $this->person().'/notificationPreferences/events.waitlistOpened', 200, self::preference('events.waitlistOpened', ['email', 'chatDirectMessage'], []));
        $this->api->respond('PUT', $this->person().'/notificationPreferences/events.signReminder', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));

        $this->from('/portal/notifications')->put('/portal/notifications/groups/classesAndEvents', self::PRESS)
            ->assertRedirect('/portal/notifications');

        $this->assertSame([], $this->api->callsTo('PUT', $this->person().'/notificationPreferences/events.registered'), 'The choice after the refused one is not sent.');
        $this->scriptPressedGroup();
        $html = (string) $this->get('/portal/notifications')->getContent();
        $this->assertStringContainsString('Someone changed this since you opened it.', InPlace::part($html, ShowNotifications::GROUPS));
        $this->assertStringContainsString('<input type="hidden" name="etag[events.waitlistOpened]" value="&quot;'.trim(self::tag(11), '"').'&quot;">', $html, 'A choice saved before the refusal leaves the group drawn from the choices as they stand, each with its tag, and not the tag the press sent.');
    }

    /**
     * A tag of its own for the choice at a place in the list.
     *
     * @param  int  $place  The place, from 1.
     */
    private static function tag(int $place): string
    {
        return '"l'.str_pad((string) $place, 32, '0', STR_PAD_LEFT).'"';
    }

    /**
     * The person's choices the press reads anew, each with a tag newer than the page drew, and their consent to texts.
     */
    private function scriptPressedGroup(): void
    {
        $rows = [
            self::preference('events.waitlistOpened', ['email', 'chatDirectMessage'], ['email']),
            self::preference('events.signReminder', ['email', 'chatDirectMessage'], ['chatDirectMessage', 'email']),
            self::preference('events.registered', ['email', 'chatDirectMessage'], ['email'], false),
            self::preference('events.purchaseConfirmed', ['email'], ['email'], false),
            self::preference('billing.cardExpired', ['email', 'chatDirectMessage'], ['email'], false, 'billing'),
        ];
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list(array_map(static fn (array $row, int $at): array => [...$row, 'etag' => self::tag($at + 11)], $rows, array_keys($rows))));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
    }

    /**
     * The person's choices with a group whose every notice goes by every way they have and none can be turned off, as
     * the server gives Billing, beside a group with something to choose.
     */
    private function scriptFixedGroup(): void
    {
        $this->api->respond('GET', $this->person().'/notificationPreferences', 200, A::list([
            self::preference('payment.received', ['email', 'chatDirectMessage'], ['email'], false, 'billing', true),
            self::preference('recovery.paymentProblem', ['email', 'chatDirectMessage', 'text'], ['chatDirectMessage'], false, 'billing', true),
            self::preference('security.passwordChanged', ['email', 'chatDirectMessage'], ['email'], false, 'security'),
        ]));
        $this->api->respond('GET', $this->person().'/textConsent', 200, self::consent(false));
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
