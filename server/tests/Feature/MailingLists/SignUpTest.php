<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Contracts\Notifications\DoNotSend;
use App\Enums\Catalogue\HookName;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Enums\People\NotWorkingReason;
use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Models\MailingLists\ListSubscription;
use App\Models\MailingLists\MailingList;
use App\Models\MailingLists\MessageAddress;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListBook;
use App\Services\Notifications\DoNotSendList;
use App\Support\MailingLists\MailingListChange;
use App\Support\MailingLists\MailingListNotices;
use App\Support\Notifications\NotificationSettings;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Illuminate\Support\Facades\DB;

/**
 * Signing up to a mailing list from the public page (docs/design.md MSG-3, SEC-14, SEC-16, SEC-32): the
 * answer is the same whatever is on file; the address's owner is sent an email to it alone, which carries
 * nothing the caller typed, within the address's day's cap and never to an address on the do-not-send
 * list; the address is on the list only once its owner presses the button the email's link leads to, and
 * opening the link changes nothing.
 */
final class SignUpTest extends MailingListsTestCase
{
    public function test_the_public_reads_the_lists_it_may_join_and_nothing_else(): void
    {
        $open = $this->lists->subscribed();
        $closed = $this->lists->subscribed(openToPublic: false);
        $imported = $this->lists->inSourceCharge();

        $response = $this->callOperation('GET', '/api/v1/publicMailingLists?limit=200')->assertStatus(200);

        $ids = array_column((array) $response->json('items'), 'id');
        $this->assertContains($open->public_id, $ids);
        $this->assertNotContains($closed->public_id, $ids);
        $this->assertNotContains($imported->public_id, $ids, 'A list the import source is in charge of takes no sign-up here.');
        $this->assertSame(['id', 'name', 'description'], array_keys((array) $response->json('items.0')));
    }

    public function test_asking_answers_the_same_whatever_is_on_file_and_adds_nobody(): void
    {
        $list = $this->lists->subscribed();
        $subscribed = $this->lists->subscribedTo($list);
        $unsubscribed = $this->lists->address();
        $this->app->make(ListSubscriptions::class)->unsubscribe($unsubscribed, null, ListUnsubscribeWay::Link);
        $listed = $this->lists->newAddress();
        DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add($listed, NotWorkingReason::Complained, null));
        $before = DB::table('list_subscriptions')->count();

        $answers = [];
        foreach ([$this->lists->newAddress(), $subscribed->address, $unsubscribed->address, $listed, strtoupper($subscribed->address)] as $address) {
            $response = $this->askToJoin($list->public_id, $address)->assertStatus(202);
            $answers[] = $response->getContent();
        }

        $this->assertCount(1, array_unique($answers), 'Every address is answered alike.');
        $this->assertSame(['mailingListId' => $list->public_id], $this->askToJoin($list->public_id, $this->lists->newAddress())->json());
        $this->assertSame($before, DB::table('list_subscriptions')->count(), 'Asking adds nobody.');
        $this->assertSame(0, DB::table('list_subscription_requests')->where('mailing_list_id', $list->id)->count(), 'The call itself reads and writes nothing of the address.');
    }

    public function test_asking_needs_a_key_a_list_that_takes_sign_ups_and_an_address(): void
    {
        $list = $this->lists->subscribed();
        $closed = $this->lists->subscribed(openToPublic: false);
        $path = "/api/v1/publicMailingLists/{$list->public_id}/subscriptionRequests";

        $this->callOperation('POST', $path, ['address' => $this->lists->newAddress()])->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->askToJoin($closed->public_id, $this->lists->newAddress())->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->askToJoin($this->unknownId()->value, $this->lists->newAddress())->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->askToJoin($list->public_id, 'not an address')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['address']]]);
        $this->callOperation('POST', $path, ['address' => $this->lists->newAddress(), 'name' => 'Typed'], ['Idempotency-Key' => 'signUp-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->assertSame(0, $this->runSignUps($closed->public_id));
    }

    public function test_the_owner_is_sent_one_email_to_the_address_alone_carrying_nothing_typed(): void
    {
        $list = $this->lists->subscribed();
        $address = 'Sample.'.$this->lists->newAddress();

        $this->askToJoin($list->public_id, $address)->assertStatus(202);
        $this->assertSame(1, $this->runSignUps($list->public_id));

        $lower = mb_strtolower($address);
        $carried = $this->outbox->to($lower);
        $this->assertCount(1, $carried, 'The email goes to the address in lower case.');
        $this->assertStringContainsString($list->name, $carried[0]->text);
        $this->assertStringContainsString(self::FRONTEND.'/lists/confirm?secret=', $carried[0]->text);
        $this->assertStringNotContainsString($address, $carried[0]->text, 'Nothing the caller typed is in it.');
        $this->assertStringNotContainsString($lower, $carried[0]->text);
        $message = DB::table('messages')->where('notification_key', MailingListNotices::CONFIRM_SUBSCRIPTION)->whereRaw('lower(address) = ?', [$lower])->sole();
        $this->assertNull($message->person_id, 'The message names no person.');
        $this->assertNull($message->place);
        $this->assertSame('email', $message->channel);
        $this->assertStringNotContainsString('secret', (string) $message->parameters, 'The link is kept nowhere.');
        $this->assertSame(0, DB::table('list_subscriptions')->where('mailing_list_id', $list->id)->count(), 'Nobody is on the list yet.');
    }

    public function test_an_address_is_sent_no_more_than_its_day_s_cap_and_nothing_on_the_do_not_send_list(): void
    {
        $this->settings->set(NotificationSettings::UNCONFIRMED_PER_DAY, 2);
        $address = $this->lists->newAddress();
        $listed = $this->lists->newAddress();
        DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add($listed, NotWorkingReason::Complained, null));
        $lists = [$this->lists->subscribed(), $this->lists->subscribed(), $this->lists->subscribed()];

        foreach ($lists as $list) {
            $this->askToJoin($list->public_id, $address)->assertStatus(202);
            $this->askToJoin($list->public_id, $listed)->assertStatus(202);
            $this->runSignUps($list->public_id);
        }

        $this->assertCount(2, $this->outbox->to($address), 'An address nobody confirmed is sent its day\'s number and no more.');
        $this->assertSame([], $this->outbox->to($listed), 'Nothing goes to an address on the do-not-send list.');
        $this->assertSame(NotWorkingReason::Complained, $this->app->make(DoNotSend::class)->reasonFor($listed));
    }

    public function test_asking_again_the_same_day_sends_no_second_email_alike_and_makes_no_second_request(): void
    {
        $list = $this->lists->subscribed();
        $address = $this->lists->newAddress();

        $this->askToJoin($list->public_id, $address);
        $this->askToJoin($list->public_id, $address);
        $this->runSignUps($list->public_id);

        $this->assertCount(1, $this->outbox->to($address));
        $this->assertSame(1, DB::table('list_subscription_requests')->where('mailing_list_id', $list->id)->count());
    }

    public function test_opening_the_link_changes_nothing_and_the_press_subscribes_the_address_once(): void
    {
        $list = $this->lists->subscribed();
        $address = $this->lists->newAddress();
        $this->askToJoin($list->public_id, $address);
        $this->runSignUps($list->public_id);

        $token = $this->exchanged($this->secretSentTo($address));
        $this->assertSame(0, DB::table('list_subscriptions')->where('mailing_list_id', $list->id)->count(), 'Opening the link changes nothing.');

        $first = $this->callOperation('POST', '/api/v1/listSubscriptionConfirmations', [], $token)->assertStatus(200);
        $first->assertJsonPath('mailingListId', $list->public_id)->assertJsonPath('name', $list->name);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        // The request stops standing in the press's own transaction, so its token stops with it.
        $this->callOperation('POST', '/api/v1/listSubscriptionConfirmations', [], $token)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $record = (new MessageAddress)->newQuery()->where('address', $address)->sole();
        $this->assertSame(1, DB::table('list_subscriptions')->where('mailing_list_id', $list->id)->where('message_address_id', $record->id)->count());
        $this->assertTrue($this->app->make(ListSubscriptions::class)->isOn($list, $record));
        $this->assertNotSame([], array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::MailingListSubscribed && $hook[1]['mailingListId'] === $list->public_id));
        $entry = DB::table('audit_entries')->where('record_kind', 'listSubscription')->orderByDesc('id')->first();
        $this->assertSame('confirmListSubscription', $entry?->operation_id);
    }

    public function test_a_confirming_token_reaches_its_request_and_nothing_else(): void
    {
        $list = $this->lists->subscribed();
        [, $secret] = $this->lists->signUp($list);
        $token = $this->exchanged($secret);

        $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/mailingLists/'.$list->public_id, headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', '/api/v1/listSubscriptionConfirmations', ['mailingListId' => $list->public_id], $token)->assertStatus(400);
        $this->callOperation('POST', '/api/v1/listSubscriptionConfirmations', [])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        [, $member] = $this->signedIn();
        $this->callOperation('POST', '/api/v1/listSubscriptionConfirmations', [], $member)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_a_request_that_ran_out_or_whose_list_closed_is_confirmed_by_nobody(): void
    {
        $list = $this->lists->subscribed();
        [, $secret] = $this->lists->signUp($list);
        $token = $this->exchanged($secret);
        $this->travel($this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkKind::ConfirmSubscription)) + 1)->seconds();

        $this->callOperation('POST', '/api/v1/listSubscriptionConfirmations', [], $token)->assertStatus(401);
        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');

        $closing = $this->lists->subscribed();
        [, $closingSecret] = $this->lists->signUp($closing);
        $closingToken = $this->exchanged($closingSecret);
        $this->assertInstanceOf(MailingList::class, $this->app->make(MailingListBook::class)->change($closing, new MailingListChange(openToPublic: false)));
        $this->callOperation('POST', '/api/v1/listSubscriptionConfirmations', [], $closingToken)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertSame(0, (new ListSubscription)->newQuery()->whereIn('mailing_list_id', [$list->id, $closing->id])->count());
    }
}
