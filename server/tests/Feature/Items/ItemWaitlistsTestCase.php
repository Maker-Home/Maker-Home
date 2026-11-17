<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Http\Requests\ItemWaitlists\JoinItemWaitlistRequest;
use App\Http\Requests\ItemWaitlists\ListItemWaitlistEntriesRequest;
use App\Jobs\Items\OfferItemUnits;
use App\Jobs\Items\SendItemWaitlistNotice;
use App\Models\Items\Item;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\People\Person;
use App\Services\Items\ItemWaitlists;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The base of the waitlists' tests: the holdings' base, with the waitlists' own form requests forgotten
 * after each call, a full item, an entry joined, the job run as the scheduler runs it, and the notices
 * the waitlists queued.
 */
abstract class ItemWaitlistsTestCase extends RecurringItemsTestCase
{
    /** The form requests the waitlists' operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [JoinItemWaitlistRequest::class, ListItemWaitlistEntriesRequest::class];

    /**
     * Call an operation, as the base class does, forgetting the form request the call bound.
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
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * An item with numbered units, every one of them held by a holding brought for someone.
     *
     * @param  int  $units  How many units it has.
     */
    protected function fullItem(int $units = 1): Item
    {
        $item = $this->items->item();
        for ($made = 0; $made < $units; $made++) {
            $this->holdings->brought($this->people->person(), $this->yearly($item), $this->items->unit($item));
        }

        return $item;
    }

    /**
     * A person joins an item's waitlist through the writer.
     *
     * @param  Item  $item  The item.
     * @param  Person  $person  Who joins.
     */
    protected function joined(Item $item, Person $person): ItemWaitlistEntry
    {
        $entry = DB::transaction(fn (): object => $this->waitlists()->join($item, $person));
        $this->assertInstanceOf(ItemWaitlistEntry::class, $entry);

        return $entry;
    }

    /**
     * An entry as it is stored now.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     */
    protected function fresh(ItemWaitlistEntry $entry): ItemWaitlistEntry
    {
        return $this->stored(ItemWaitlistEntry::class)->whereKey($entry->id)->sole();
    }

    /**
     * The waitlists' writer.
     */
    protected function waitlists(): ItemWaitlists
    {
        return $this->app->make(ItemWaitlists::class);
    }

    /**
     * Run the job once, as the scheduler does.
     */
    protected function runJob(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:'.OfferItemUnits::key()), fn (): mixed => $this->app->call([new OfferItemUnits, 'handle']));
    }

    /**
     * The notices the waitlists queued about one entry, by key, in the order they were pushed.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     * @return list<string>
     */
    protected function noticesOf(ItemWaitlistEntry $entry): array
    {
        $keys = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendItemWaitlistNotice::class]]) : null;
            if ($sent instanceof SendItemWaitlistNotice && $sent->entryId === $entry->public_id) {
                $keys[] = $sent->notice;
            }
        }

        return $keys;
    }

    /**
     * How many hooks `item.waitlistOffered` the outbox holds about one entry.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     */
    protected function offeredHooks(ItemWaitlistEntry $entry): int
    {
        return DB::table('hook_outbox')->where('name', 'item.waitlistOffered')->whereRaw("ids->>'itemWaitlistEntryId' = ?", [$entry->public_id])->count();
    }
}
