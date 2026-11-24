<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Items\ChangeItemRequest;
use App\Models\Items\Item;
use App\Models\Items\ItemWaitlistEntry;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;

/**
 * Leaving an item's waitlist takes the place's tag (docs/design.md API-26, SVC-10), the clock stopped: it is
 * refused from a tag another's change moved past, with nothing written and no audit entry, and taken from the
 * current one, answering the place with its new tag. A place's position, worked out at each read from the
 * places ahead of it, leaves its tag as one ahead leaves.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class ItemWaitlistTagsTest extends ItemWaitlistsTestCase
{
    use GuardedWrites;

    /**
     * Call an operation, as the base class does, forgetting the item's change after it.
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
        $this->app->forgetInstance(ChangeItemRequest::class);

        return $response;
    }

    public function test_leaving_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        $this->assertStaleRefusedAndCurrentTaken(['leaveItemWaitlist' => [
            'record' => fn (): string => '/api/v1/itemWaitlistEntries/'.$this->joined($this->fullItem(), $member)->public_id,
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers),
            'meanwhile' => function (string $read) use ($admin): void {
                $itemKey = $this->stored(ItemWaitlistEntry::class)->where('public_id', basename($read))->value('item_id');
                $item = '/api/v1/items/'.$this->stored(Item::class)->whereKey($itemKey)->value('public_id');
                $this->callOperationFromRead('PATCH', $item, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $admin)->assertStatus(200);
            },
            'stored' => static fn (string $read): array => (array) DB::table('item_waitlist_entries')->where('public_id', basename($read))->first(),
        ]], $as);
    }

    public function test_one_ahead_leaving_leaves_the_tag_of_a_place_behind_it(): void
    {
        $item = $this->fullItem();
        $ahead = $this->joined($item, $this->member());
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $read = '/api/v1/itemWaitlistEntries/'.$this->joined($item, $member)->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('position', 2);

        DB::transaction(fn (): object => $this->waitlists()->leave($ahead, ActedBy::system()));

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('position', 1);
        $this->assertSame($before->json('etag'), $after->json('etag'), 'Its position is worked out at each read.');
    }
}
