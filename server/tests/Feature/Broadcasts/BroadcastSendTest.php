<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Catalogue\Permission;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Enums\Notifications\NotificationTextConsentEnding;
use App\Enums\People\SuppressionReason;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Notifications\Message;
use App\Services\Broadcasts\BroadcastSending;
use App\Services\Broadcasts\BroadcastWords;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListRecipients;
use App\Services\MailingLists\SubscriptionLinks;
use App\Services\Notifications\SuppressionListService;
use App\Services\Notifications\TextConsentRepository;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\System\SystemSettings;
use Database\Fixtures\BroadcastFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * Sending a broadcast (docs/design.md MSG-4, MSG-5, MSG-9, D102, D206): who it reaches and who it never reaches,
 * what each message carries, the pace, and that a send is handed over once whatever is repeated or cut off.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class BroadcastSendTest extends BroadcastsTestCase
{
    public function test_a_person_on_two_lists_gets_one_email_with_the_link_the_one_click_address_and_the_postal_address(): void
    {
        [$member, $address] = $this->knownMember();
        $computed = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $subscribed = $this->lists->subscribed();
        $this->lists->subscribedTo($subscribed, $this->app->make(ListSubscriptions::class)->address($address));
        $other = $this->lists->subscribedTo($subscribed);
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $broadcast = $this->broadcasts->draft([$computed, $subscribed]);

        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(202)
            ->assertJsonPath('status', 'scheduled')->assertJsonPath('sendOrderedBy.id', $admin->public_id);
        $this->tick();
        $this->work($broadcast);

        $to = array_column($this->carried(), 1);
        $this->assertSame(1, count(array_keys($to, $address, true)), 'The member on two lists gets one copy.');
        $this->assertContains($other->address, $to);
        $email = $this->outbox->to($address)[0];
        $this->assertSame(BroadcastFixture::SUBJECT, $email->subject);
        $this->assertStringStartsWith(BroadcastFixture::BODY."\n\n-- \n".BroadcastWords::MANAGE_LINE.' '.self::FRONTEND.SubscriptionLinks::MANAGE_PATH.'?secret=', $email->text);
        $this->assertStringEndsWith("\n".self::POSTAL, $email->text);
        $this->assertNotNull($email->unsubscribeUrl);
        $this->assertStringContainsString(SubscriptionLinks::ONE_CLICK_PATH.'?secret=', (string) $email->unsubscribeUrl);
        $this->assertNull($email->html, 'The words are sent as written, plain text.');
        $messages = $this->messagesOf($broadcast);
        $this->assertSame(['sent'], array_values(array_unique(array_map(static fn (Message $message): string => $message->state->value, $messages))));
        $this->assertSame($member->id, (new Message)->newQuery()->where('broadcast_id', $broadcast->id)->where('address', $address)->value('person_id'));
    }

    public function test_nobody_unsubscribed_on_the_do_not_send_list_or_without_consent_is_sent_to(): void
    {
        $list = $this->lists->subscribed();
        $kept = $this->lists->subscribedTo($list);
        $left = $this->lists->subscribedTo($list);
        $bounced = $this->lists->subscribedTo($list);
        $this->app->make(ListSubscriptions::class)->unsubscribe($left, $list, ListUnsubscribeWay::Link);
        DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($bounced->address, SuppressionReason::Bounced, null));
        [$texted, $textedAddress] = $this->knownMember();
        $number = $this->textable($texted);
        [, $notTextedAddress] = $this->knownMember();
        $computed = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list, $computed], [BroadcastChannel::Email, BroadcastChannel::Text]), now()->toImmutable());

        $this->tick();
        $this->work($broadcast);

        $carried = $this->carried();
        $this->assertContains(['email', $kept->address], $carried);
        $this->assertNotContains(['email', $left->address], $carried, 'An address that left the list is sent nothing.');
        $this->assertNotContains(['email', $bounced->address], $carried, 'An address on the do-not-send list is sent nothing.');
        $this->assertContains(['email', $textedAddress], $carried);
        $this->assertContains(['email', $notTextedAddress], $carried);
        $texts = array_values(array_filter($carried, static fn (array $one): bool => $one[0] === 'text'));
        $this->assertContains(['text', $number], $texts, 'The person who agreed to texts is texted at the confirmed number.');
        foreach ($texts as [, $to]) {
            $this->assertStringStartsWith('+', $to);
        }
        $this->assertSame(count(array_unique(array_column($texts, 1))), count($texts), 'Each number is texted once.');
        $text = $this->outbox->to($number)[0];
        $this->assertSame(BroadcastFixture::SHORT."\n\n".BroadcastWords::STOP_LINE, $text->text);
        $this->assertNull($text->unsubscribeUrl);
    }

    public function test_a_confirmed_number_without_consent_or_whose_consent_was_withdrawn_is_not_texted(): void
    {
        $list = $this->lists->subscribed();
        $numbers = [];
        foreach ([true, false, true] as $index => $consents) {
            [$person, $address] = $this->knownMember();
            $this->lists->subscribedTo($list, $this->app->make(ListSubscriptions::class)->address($address));
            $numbers[$index] = $this->textable($person, $consents);
            if ($index === 2) {
                $this->assertNotNull($this->app->make(TextConsentRepository::class)->withdraw($person, NotificationTextConsentEnding::Withdrawn));
            }
        }
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list], [BroadcastChannel::Text]), now()->toImmutable());

        $this->tick();
        $this->work($broadcast);

        $this->assertSame([['text', $numbers[0]]], $this->carried(), 'Only the number whose person agreed, and did not withdraw, is texted.');
    }

    public function test_what_changes_between_the_start_and_the_hand_over_is_asked_again(): void
    {
        $list = $this->lists->subscribed();
        $kept = $this->lists->subscribedTo($list);
        $left = $this->lists->subscribedTo($list);
        $bounced = $this->lists->subscribedTo($list);
        [$texted, $textedAddress] = $this->knownMember();
        $this->lists->subscribedTo($list, $this->app->make(ListSubscriptions::class)->address($textedAddress));
        $number = $this->textable($texted);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list], [BroadcastChannel::Email, BroadcastChannel::Text]), now()->toImmutable());
        $this->tick();
        $this->assertCount(5, $this->messagesOf($broadcast), 'Each was reached at the start.');

        $this->app->make(ListSubscriptions::class)->unsubscribe($left, $list, ListUnsubscribeWay::Link);
        DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($bounced->address, SuppressionReason::Bounced, null));
        $this->assertNotNull($this->app->make(TextConsentRepository::class)->withdraw($texted, NotificationTextConsentEnding::Withdrawn));
        $this->work($broadcast);

        $this->assertEqualsCanonicalizing([['email', $kept->address], ['email', $textedAddress]], $this->carried());
        $this->assertNotContains(['text', $number], $this->carried(), 'A consent withdrawn after the start ends the text.');
    }

    public function test_an_address_that_leaves_a_subscribed_list_after_the_start_is_not_kept_by_a_computed_list_it_was_never_in(): void
    {
        $subscribed = $this->lists->subscribed();
        $stranger = $this->lists->subscribedTo($subscribed);
        [, $memberAddress] = $this->knownMember();
        $computed = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$subscribed, $computed]), now()->toImmutable());
        $this->tick();

        $this->app->make(ListSubscriptions::class)->unsubscribe($stranger, $subscribed, ListUnsubscribeWay::Link);
        $this->work($broadcast);

        $to = array_column($this->carried(), 1);
        $this->assertNotContains($stranger->address, $to, 'An address in no computed list\'s set is not sent the broadcast once it left the list it was on.');
        $this->assertContains($memberAddress, $to);
    }

    public function test_an_email_whose_postal_address_was_emptied_after_the_send_was_set_is_not_handed_over(): void
    {
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->toImmutable());
        $this->tick();

        $this->settings->set(SystemSettings::ORGANIZATION_POSTAL_ADDRESS, '');
        $this->work($broadcast);

        $this->assertSame([], $this->carried(), 'No email of a broadcast leaves without the postal address.');
        $this->assertSame(['failed'], array_map(static fn (Message $message): string => $message->state->value, $this->messagesOf($broadcast)));
    }

    public function test_a_member_reading_their_own_messages_is_told_the_broadcast_s_name_only_once_they_may_read_broadcasts(): void
    {
        [$member] = $this->knownMember();
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding))]), now()->toImmutable());
        $this->tick();
        $this->work($broadcast);
        $path = '/api/v1/people/'.$member->public_id.'/messages';

        $this->callOperation('GET', $path, headers: $this->signedIn([], person: $member)[1])->assertStatus(200)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.broadcast', null);
        $this->callOperation('GET', $path, headers: $this->signedIn([Permission::MessagesMessageView, Permission::MessagesBroadcastView], person: $member)[1])->assertStatus(200)
            ->assertJsonPath('items.0.broadcast', ['id' => $broadcast->public_id, 'name' => $broadcast->name]);
    }

    public function test_a_post_goes_to_each_shared_place_once_as_the_short_version_alone(): void
    {
        $list = $this->lists->subscribed();
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list], [BroadcastChannel::ChatChannel], [$this->destination('sample-news'), $this->destination('sample-news'), $this->destination('sample-other')]), now()->toImmutable());

        $this->tick();
        $this->work($broadcast);

        $this->assertSame([['chat', 'sample-news'], ['chat', 'sample-other']], $this->carried());
        $this->assertSame(BroadcastFixture::SHORT, $this->outbox->to('sample-news')[0]->text);
        $this->assertSame([null, null], array_map(static fn (Message $message): ?int => $message->person_id, $this->messagesOf($broadcast)), 'A post is nobody\'s message.');
    }

    public function test_a_send_run_again_or_cut_off_hands_each_message_over_once(): void
    {
        $list = $this->lists->subscribed();
        $first = $this->lists->subscribedTo($list);
        $second = $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->toImmutable());
        $this->outbox->unavailable[$second->address] = 1;
        $before = (int) DB::table('jobs')->max('id');

        $this->assertSame(1, $this->tick()->started);
        $this->assertSame(0, $this->tick()->reached, 'A recipient reached once is not reached again.');
        $jobs = DB::table('jobs')->where('id', '>', $before)->orderBy('id')->pluck('payload')->all();
        $this->assertSame(['run' => 1, 'again' => 1], ApiTestCase::withoutTags($this->work($broadcast)), 'What the transport cannot take now is tried again.');
        $this->assertSame(['run' => 1, 'again' => 0], ApiTestCase::withoutTags($this->work($broadcast)));
        foreach ($jobs as $payload) {
            DB::table('jobs')->insert(['queue' => 'default', 'payload' => $payload, 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
        }
        $this->assertSame(['run' => 2, 'again' => 0], ApiTestCase::withoutTags($this->work($broadcast)), 'Both jobs run again, as after a worker that died.');
        $this->assertSame(1, $this->tick()->finished);

        $this->assertSame([['email', $first->address], ['email', $second->address]], $this->carried(), 'Each address is handed its email once.');
        $this->assertSame(2, count($this->messagesOf($broadcast)));
        $this->callOperation('GET', '/api/v1/broadcasts/'.$broadcast->public_id, headers: $this->signedIn(self::ADMIN)[1])->assertStatus(200)
            ->assertJsonPath('status', 'sent')
            ->assertJsonPath('results', [['channel' => 'email', 'recipients' => 2, 'waiting' => 0, 'sent' => 2, 'delivered' => 0, 'bounced' => 0, 'complained' => 0, 'failed' => 0, 'unsubscribed' => 0]]);
    }

    public function test_a_canceled_send_hands_over_no_more_and_reads_canceled(): void
    {
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $this->lists->subscribedTo($list);
        [, $as] = $this->signedIn(self::ADMIN);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->toImmutable());
        $this->tick();

        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/cancelSend', headers: $as)->assertStatus(200)->assertJsonPath('status', 'canceled');
        $this->work($broadcast);
        $this->tick();

        $this->assertSame([], $this->carried(), 'Nothing waiting is handed over once the send is canceled.');
        $this->assertSame(['failed', 'failed'], array_map(static fn (Message $message): string => $message->state->value, $this->messagesOf($broadcast)));
        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/cancelSend', headers: $as)->assertStatus(200)->assertJsonPath('status', 'canceled');
        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => null], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadySent');
    }

    public function test_a_send_canceled_before_it_starts_is_a_draft_again_and_sends_nothing(): void
    {
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        [, $as] = $this->signedIn(self::ADMIN);
        $broadcast = $this->broadcasts->draft([$list]);
        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/send', ['sendAt' => now()->addHour()->toIso8601String()], $as)->assertStatus(202)->assertJsonPath('status', 'scheduled');

        $this->callOperationFromRead('POST', '/api/v1/broadcasts/'.$broadcast->public_id.'/cancelSend', headers: $as)->assertStatus(200)->assertJsonPath('status', 'draft')->assertJsonPath('sendAt', null);
        $this->callOperationFromRead('PATCH', '/api/v1/broadcasts/'.$broadcast->public_id, ['name' => 'Renamed'], $as)->assertStatus(200)->assertJsonPath('name', 'Renamed');
        $this->travel(2)->hours();
        $this->tick();

        $this->assertSame([], $this->messagesOf($broadcast));
    }

    public function test_a_send_set_for_later_starts_when_its_time_comes(): void
    {
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->addMinutes(30)->toImmutable());

        $this->assertSame(0, $this->tick()->started);
        $this->travel(31)->minutes();

        $this->assertSame(1, $this->tick()->started);
        $this->assertCount(1, $this->messagesOf($broadcast));
    }

    public function test_no_text_leaves_outside_the_decent_hours(): void
    {
        [$person, $address] = $this->knownMember();
        $number = $this->textable($person);
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list, $this->app->make(ListSubscriptions::class)->address($address));
        $this->travelTo(now()->setTime(23, 0));
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list], [BroadcastChannel::Text]), now()->toImmutable());

        $this->tick();
        $this->assertSame([], $this->messagesOf($broadcast), 'No text is reached outside the decent hours.');
        $this->travelTo(now()->addDay()->setTime(9, 0));
        $this->tick();
        $this->travelTo(now()->setTime(21, 0));
        $this->assertSame(['run' => 0, 'again' => 1], ApiTestCase::withoutTags($this->work($broadcast)), 'A text that meets the end of the hours waits for them.');
        $this->assertNotContains(['text', $number], $this->carried());
        $this->work($broadcast, lastTry: true);

        $failed = array_values(array_filter($this->messagesOf($broadcast), static fn (Message $message): bool => $message->address === $number));
        $this->assertSame('failed', $failed[0]->state->value, 'On its last try it is given up.');
        $this->assertSame([], $this->carried());
    }

    #[Group('slow')]
    public function test_a_run_reaches_three_hundred_emails_and_the_rest_wait_until_those_are_handed_over(): void
    {
        $list = $this->lists->subscribed();
        for ($count = 0; $count < BroadcastSending::EMAILS_PER_RUN + 3; $count++) {
            $this->lists->subscribedTo($list);
        }
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->toImmutable());

        $this->assertSame(BroadcastSending::EMAILS_PER_RUN, $this->tick()->reached);
        $this->assertSame(0, $this->tick()->reached, 'While an email of the send waits to be handed over, no more are put in line.');
        $this->work($broadcast);
        $this->assertSame(3, $this->tick()->reached);
        $this->assertCount(BroadcastSending::EMAILS_PER_RUN + 3, $this->messagesOf($broadcast));
    }

    public function test_a_one_click_unsubscribe_from_a_broadcast_s_email_is_counted_in_its_results(): void
    {
        $list = $this->lists->subscribed();
        $address = $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->toImmutable());
        $this->tick();
        $this->work($broadcast);
        $oneClick = (string) $this->outbox->to($address->address)[0]->unsubscribeUrl;
        $this->assertSame(1, preg_match('#\?secret=([A-Za-z0-9_-]+)$#', $oneClick, $found));

        $this->sendForm(SubscriptionLinks::ONE_CLICK_PATH.'?secret='.($found[1] ?? ''))->assertStatus(200);

        $this->assertSame($broadcast->id, (int) DB::table('list_unsubscribes')->where('message_address_id', $address->id)->value('broadcast_id'));
        $this->callOperation('GET', '/api/v1/broadcasts/'.$broadcast->public_id, headers: $this->signedIn(self::ADMIN)[1])->assertStatus(200)
            ->assertJsonPath('results.0.unsubscribed', 1)->assertJsonPath('results.0.sent', 1);
        $this->assertSame([], $this->app->make(MailingListRecipients::class)->of([$list]), 'The address is sent the list no more.');
    }

    public function test_leaving_lists_from_the_page_a_broadcast_s_email_links_to_is_counted_in_its_results(): void
    {
        $list = $this->lists->subscribed();
        $address = $this->lists->subscribedTo($list);
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->toImmutable());
        $this->tick();
        $this->work($broadcast);
        $text = $this->outbox->to($address->address)[0]->text;
        $this->assertSame(1, preg_match('#'.preg_quote(SubscriptionLinks::MANAGE_PATH, '#').'\?secret=([A-Za-z0-9_-]+)#', $text, $found));

        $this->callOperationFromRead('PUT', '/api/v1/addressSubscriptions', ['subscribed' => []], $this->exchanged($found[1] ?? ''))->assertStatus(200);

        $this->assertSame($broadcast->id, (int) DB::table('list_unsubscribes')->where('message_address_id', $address->id)->value('broadcast_id'));
    }
}
