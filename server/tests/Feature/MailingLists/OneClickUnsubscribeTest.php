<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\RateLimitClass;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\SignIn\SinglePurposeLinkService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\MemoryLogger;
use Tests\Support\RateLimits\GuessesCountedOnce;
use Tests\Support\TableText;

/**
 * A mail application's one-click unsubscribe (docs/design.md MSG-5, SEC-32, LOG-3; decision 47 of the
 * plan): the request unsubscribes the address from every list with no press and no exchange; its secret,
 * in the query, is in no log, no audit entry and no kept answer; a secret that does not work is refused in
 * one answer, written as a refused credential and counted once, as a failure of its class; and it takes the form a mail application sends and nothing else.
 */
final class OneClickUnsubscribeTest extends MailingListsTestCase
{
    use GuessesCountedOnce;

    public function test_the_request_unsubscribes_the_address_from_every_list_with_no_press(): void
    {
        $first = $this->lists->subscribed();
        $second = $this->lists->subscribed();
        $address = $this->lists->subscribedTo($second, $this->lists->subscribedTo($first));
        $secret = $this->lists->manageSecret($address);
        $sessions = DB::table('sign_in_sessions')->count();

        $response = $this->sendForm('/api/v1/addressSubscriptions/unsubscribe?secret='.$secret)->assertStatus(200);

        $this->assertSame(['unsubscribed' => true], ApiTestCase::withoutTags($response->json()));
        $subscriptions = $this->app->make(ListSubscriptions::class);
        $this->assertFalse($subscriptions->isOn($first, $address));
        $this->assertFalse($subscriptions->isOn($second, $address));
        $this->assertTrue($subscriptions->unsubscribedFromEveryList($address));
        $this->assertSame(1, DB::table('list_unsubscribes')->where('message_address_id', $address->id)->whereNull('mailing_list_id')->where('way', 'oneClick')->count());
        $this->assertSame($sessions, DB::table('sign_in_sessions')->count(), 'Nothing is exchanged: no session is made.');
        $this->assertSame(0, DB::table('link_exchanges')->whereIn('single_purpose_link_id', DB::table('single_purpose_links')->select('id')->where('fingerprint', SinglePurposeLinkService::fingerprint($secret)))->count());

        $this->sendForm('/api/v1/addressSubscriptions/unsubscribe?secret='.$secret)->assertStatus(200);
        $this->assertSame(1, DB::table('list_unsubscribes')->where('message_address_id', $address->id)->count(), 'A second request changes nothing.');
    }

    public function test_the_secret_is_in_no_log_no_audit_entry_and_no_kept_answer(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(SinglePurposeLinkService::class);
        $address = $this->lists->subscribedTo($this->lists->subscribed());
        $secret = $this->lists->manageSecret($address);

        $this->sendForm('/api/v1/addressSubscriptions/unsubscribe?secret='.$secret)->assertStatus(200);

        $this->assertStringNotContainsString($secret, json_encode($log->entries(), JSON_THROW_ON_ERROR));
        foreach (['audit_entries', 'idempotency_keys', 'jobs', 'list_unsubscribes', 'single_purpose_links', 'log_entries'] as $table) {
            $this->assertFalse(TableText::anyHolds([$table], $secret), "Nothing in {$table} holds it.");
        }
        $this->assertGreaterThan(0, DB::table('audit_entries')->where('record_type', 'listUnsubscribe')->where('operation_id', 'unsubscribeOneClick')->count(), 'The unsubscribe is audited, with no secret.');
    }

    public function test_a_secret_that_does_not_work_is_one_answer_written_once_and_counted_once_as_a_failure(): void
    {
        $address = $this->lists->subscribedTo($this->lists->subscribed());
        [, $confirming] = $this->lists->signUp($this->lists->subscribed());
        $secret = $this->lists->manageSecret($address);
        $caller = $this->countGuessesOf(RateLimitClass::PublicWriting);

        $this->assertEachGuessCountedOnce(
            $caller,
            fn (): TestResponse => $this->sendForm('/api/v1/addressSubscriptions/unsubscribe?secret='.$confirming),
            [401, 'linkRefused'],
            fn (): TestResponse => $this->sendForm('/api/v1/addressSubscriptions/unsubscribe?secret='.$secret),
            200,
            $confirming,
            static fn (): int => DB::table('list_unsubscribes')->where('message_address_id', $address->id)->count(),
        );
        $this->sendForm('/api/v1/addressSubscriptions/unsubscribe?secret=NoSuchSecret0123456789')->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
    }

    public function test_it_takes_the_form_a_mail_application_sends_with_the_secret_in_the_query_alone(): void
    {
        $address = $this->lists->subscribedTo($this->lists->subscribed());
        $secret = $this->lists->manageSecret($address);

        $this->sendForm('/api/v1/addressSubscriptions/unsubscribe?secret='.$secret, 'List-Unsubscribe=Other')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['List-Unsubscribe']]]);
        $this->sendForm('/api/v1/addressSubscriptions/unsubscribe', 'List-Unsubscribe=One-Click&secret='.$secret)->assertStatus(400);
        $this->callOperation('POST', '/api/v1/addressSubscriptions/unsubscribe?secret='.$secret, ['List-Unsubscribe' => 'One-Click'])->assertStatus(400);

        $this->assertSame(0, DB::table('list_unsubscribes')->where('message_address_id', $address->id)->count());
    }
}
