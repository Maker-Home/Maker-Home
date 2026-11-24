<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\RequireIfMatch;
use App\Services\MailingLists\ListSubscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of a mailing list and of an address's subscriptions take their tag (docs/design.md API-26, MSG-3,
 * MSG-5), the clock stopped: changing a list, and choosing an address's lists on the page a link opens, are each
 * refused without the tag and from a tag another change moved past, with nothing written, and taken from the
 * current one, answering the record with its new tag. How many addresses a list goes to is worked out at each
 * read, so a new subscriber leaves the list's tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class MailingListTagsTest extends MailingListsTestCase
{
    use GuardedWrites;

    /** What an admin who reads and keeps the lists holds. */
    private const array KEEPER = [Permission::MessagesMailingListView, Permission::MessagesMailingListCreate, Permission::MessagesMailingListEdit];

    public function test_a_change_of_a_list_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);
        [, $other] = $this->signedIn(self::KEEPER);
        $writes = ['changeMailingList' => [
            'record' => fn (): string => '/api/v1/mailingLists/'.$this->lists->subscribed()->public_id,
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['description' => 'Changed '.bin2hex(random_bytes(3))], $headers),
            'meanwhile' => function (string $read) use ($other): void {
                $this->callOperationFromRead('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $other)->assertStatus(200);
            },
            'stored' => static fn (string $read): array => (array) DB::table('mailing_lists')->where('public_id', basename($read))->first(),
        ]];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }

    public function test_a_choice_of_an_addresss_lists_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        $joined = $this->lists->subscribed();
        $other = $this->lists->subscribed();
        $address = $this->lists->subscribedTo($joined);
        $token = $this->exchanged($this->lists->manageSecret($address));
        $read = '/api/v1/addressSubscriptions';
        $choose = fn (array $headers): TestResponse => $this->callOperation('PUT', $read, ['subscribed' => [$other->public_id]], $headers);
        $stale = $this->withTagOf($read, $token);
        $this->assertArrayHasKey(RequireIfMatch::HEADER, $stale);

        $choose($token)->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
        $this->lists->subscribedTo($other, $address);
        $choose($stale)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertTrue($this->app->make(ListSubscriptions::class)->isOn($joined, $address), 'Nothing was left.');

        $taken = $choose($this->withTagOf($read, $token))->assertStatus(200);
        $this->assertSame($this->callOperation('GET', $read, headers: $token)->json('etag'), $taken->json('etag'));
    }

    public function test_a_new_subscriber_changes_the_size_of_a_list_and_leaves_its_tag(): void
    {
        [, $as] = $this->signedIn(self::KEEPER);
        $list = $this->lists->subscribed();
        $read = '/api/v1/mailingLists/'.$list->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $this->lists->subscribedTo($list);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotSame($before->json('size'), $after->json('size'));
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }
}
