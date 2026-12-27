<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\Attributes\Group;

/**
 * How many addresses a mailing list goes to, worked out at each read, leaves its tag (API-26, MSG-3).
 *
 * Out of the default run: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class MailingListTagsTest extends MailingListsTestCase
{
    /** What an admin who reads and keeps the lists holds. */
    private const array KEEPER = [Permission::MessagesMailingListView, Permission::MessagesMailingListCreate, Permission::MessagesMailingListEdit];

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
