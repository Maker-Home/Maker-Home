<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\People\PersonMerger;
use App\Enums\Activity\ActivityType;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageActivity;
use App\Enums\Notifications\MessageState;
use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Models\Broadcasts\Broadcast;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Activity\ActivitySources;
use App\Services\Notifications\MessageActivitySource;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Api\MergedBound;
use Database\Fixtures\BroadcastFixture;
use Database\Fixtures\MailingListFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Activity\ReadsUnderMirrors;

/**
 * The message lines of a person's activity (docs/design.md ADM-2, R525, MSG-8, MEM-14), through the real
 * permission function: each message sent to the person, newest first, with its notification, channel,
 * status, test mark and, to a caller who may read broadcasts, its broadcast; never its address or a parameter;
 * two pages neither repeat nor skip; a caller without the permission to see messages is given no line
 * and the type is not offered; a merged record's messages are under the person kept; and the lines are
 * read in a fixed number of statements, whatever the limit.
 */
final class MessageActivityTest extends MembershipsTestCase
{
    use ReadsUnderMirrors;

    /** What an admin who reads the list and the person's messages holds. */
    private const array READER = [Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MessagesMessageView];

    /** An address a message went to, which no line carries. */
    private const string ADDRESS = 'activity.reader@example.test';

    /** A parameter's value a message kept, which no line carries. */
    private const string PARAMETER = 'Sample parameter value';

    /**
     * Call an operation, as the base class does, forgetting the form request of the list after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListPersonActivityRequest::class);

        return $response;
    }

    public function test_each_message_comes_newest_first_with_its_facts_and_the_broadcast_to_a_caller_who_may_read_broadcasts(): void
    {
        [, $as] = $this->signedIn([...self::READER, Permission::MessagesBroadcastView]);
        $person = $this->people->person();
        $broadcast = $this->broadcast();
        $notice = $this->message($person, now()->subHours(3));
        $test = $this->message($person, now()->subHours(2), test: true, state: MessageState::Delivered);
        $ofBroadcast = $this->message($person, now()->subHour(), broadcast: $broadcast, channel: Channel::Text);

        $response = $this->callOperation('GET', $this->activityOf($person).'?types=message', headers: $as);

        $response->assertStatus(200);
        $this->assertSame([$ofBroadcast->public_id, $test->public_id, $notice->public_id], $response->json('items.*.recordId'));
        $this->assertSame(['sent', 'sent', 'sent'], $response->json('items.*.what'));
        $this->assertSame(['channel' => 'text', 'status' => 'sent', 'broadcastId' => $broadcast->public_id], ApiTestCase::withoutTags($response->json('items.0.facts')));
        $this->assertSame(['notificationKey' => 'security.passwordChanged', 'channel' => 'email', 'status' => 'delivered', 'test' => 'true'], ApiTestCase::withoutTags($response->json('items.1.facts')));
        $this->assertSame(['notificationKey' => 'security.passwordChanged', 'channel' => 'email', 'status' => 'sent'], ApiTestCase::withoutTags($response->json('items.2.facts')));
        $this->assertStringNotContainsString(self::ADDRESS, (string) $response->getContent(), 'No line carries the address.');
        $this->assertStringNotContainsString(self::PARAMETER, (string) $response->getContent(), 'No line carries a parameter.');
    }

    public function test_the_broadcast_is_held_back_from_a_caller_who_may_not_read_broadcasts(): void
    {
        $as = $this->key(self::READER);
        $person = $this->people->person();
        $this->message($person, now()->subHour(), broadcast: $this->broadcast());

        $response = $this->callOperation('GET', $this->activityOf($person).'?types=message', headers: $as);

        $response->assertStatus(200)->assertJsonPath('items.0.facts', ['channel' => 'email', 'status' => 'sent']);
    }

    public function test_a_caller_without_the_permission_to_see_messages_is_given_no_line_and_the_type_is_not_offered(): void
    {
        $as = $this->key([Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->person();
        $this->message($person, now()->subHour());

        $response = $this->callOperation('GET', $this->activityOf($person), headers: $as);

        $response->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('offeredTypes', []);
    }

    public function test_two_pages_neither_repeat_nor_skip_among_messages_at_one_moment(): void
    {
        [$reader, $as] = $this->signedIn(self::READER);
        $person = $this->people->person();
        $moment = now()->subHour();
        $made = [];
        foreach ([$moment, $moment, $moment, $moment->copy()->subMinute()] as $at) {
            $made[] = $this->message($person, $at)->public_id;
        }

        $first = $this->callOperation('GET', $this->activityOf($person).'?types=message&limit=2', headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', $this->activityOf($person).'?types=message&limit=2&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);

        $atOnce = array_slice($made, 0, 3);
        usort($atOnce, static fn (string $one, string $other): int => strcmp($other, $one));
        $this->assertSame([...$atOnce, $made[3]], [...$first->json('items.*.recordId'), ...$second->json('items.*.recordId')]);
        $second->assertJsonPath('nextCursor', null);

        $caller = $this->callers->caller($reader);
        $this->assertReadsUnderMirrors($this->app->make(MessageActivitySource::class, ['caller' => static fn (): Caller => $caller]), $person);
    }

    public function test_a_merged_records_messages_are_under_the_person_kept(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $message = $this->message($merged, now()->subHour());
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, null));

        $lines = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Message)->lines($kept, MergedBound::newest(), 10);

        $this->assertSame([$message->public_id], array_map(static fn (ActivityLine $line): string => $line->recordId->value, $lines));
        $this->assertSame(MessageActivity::Sent, $lines[0]->what);
    }

    public function test_the_lines_are_read_in_a_fixed_number_of_statements_whatever_the_limit(): void
    {
        $person = $this->people->person();
        $made = $this->callers->signedIn();
        $this->give($made['person'], [...self::READER, Permission::MessagesBroadcastView]);
        $caller = new Caller(CredentialType::Token, $made['person']->publicId(), $made['session']->publicId(), [TokenScope::Everything]);
        $source = $this->app->make(MessageActivitySource::class, ['caller' => static fn (): Caller => $caller]);
        foreach (range(1, 6) as $hours) {
            $this->message($person, now()->subHours($hours), broadcast: $this->broadcast());
        }

        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        // The permission function reads the caller's roles once; that first read is not the source's.
        $source->lines($person, MergedBound::newest(), 1);
        $statements = [];
        foreach ([2, 6] as $limit) {
            $before = $count;
            $lines = $source->lines($person, MergedBound::newest(), $limit);
            $statements[] = $count - $before;
            $this->assertCount($limit, $lines);
            $this->assertArrayHasKey('broadcastId', $lines[$limit - 1]->facts);
        }

        $this->assertSame($statements[0], $statements[1]);
        $this->assertLessThanOrEqual(3, $statements[1]);
    }

    /**
     * A message to a person, made at a moment.
     *
     * @param  Person  $person  Whom it was for.
     * @param  \DateTimeInterface  $at  When it was made.
     * @param  bool  $test  Whether it was a test an admin sent themselves.
     * @param  MessageState  $state  How its delivery stands.
     * @param  ?Broadcast  $broadcast  The broadcast it was of; null for a notification.
     * @param  Channel  $channel  Its channel.
     */
    private function message(Person $person, \DateTimeInterface $at, bool $test = false, MessageState $state = MessageState::Sent, ?Broadcast $broadcast = null, Channel $channel = Channel::Email): Message
    {
        $this->travelTo($at);
        $message = new Message([
            'person_id' => $person->id,
            'notification_key' => $broadcast === null ? 'security.passwordChanged' : null,
            'channel' => $channel,
            'address' => self::ADDRESS,
            'state' => $state,
            'state_changed_at' => now(),
            'sent_at' => now(),
            'parameters' => (string) json_encode(['sample' => self::PARAMETER], JSON_THROW_ON_ERROR),
            'dedupe_key' => $this->ids->next()->value,
            'test' => $test,
            'broadcast_id' => $broadcast?->id,
        ]);
        DB::transaction(static fn (): bool => $message->save());
        $this->travelBack();

        return $message;
    }

    /**
     * A broadcast drafted to a list of its own.
     */
    private function broadcast(): Broadcast
    {
        return $this->app->make(BroadcastFixture::class)->draft([$this->app->make(MailingListFixture::class)->subscribed()], [BroadcastChannel::Email]);
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...self::READER, Permission::MessagesBroadcastView]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * The path of a person's activity.
     *
     * @param  Person  $person  The person.
     */
    private function activityOf(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/activity';
    }
}
