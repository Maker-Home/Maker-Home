<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ItemWaitlists;

use App\Http\Resources\ItemWaitlists\ItemWaitlistEntry;
use App\Models\Items\ItemWaitlistEntry as ItemWaitlistEntryRecord;
use App\Services\Items\ItemWaitlistResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read an entry on the waitlist of an extra item (docs/design.md SVC-10): a client sent the hook
 * `item.waitlistOffered` reads the entry it names, and a page reads one entry again. Its person's own,
 * the payer's, a household adult's, or any for a role that sees people's accounts; one the caller may not
 * reach is answered not found. Where it stands and its position are worked out now.
 */
final readonly class ReadItemWaitlistEntry
{
    /**
     * @param  ItemWaitlistResources  $resources  The answer.
     */
    public function __construct(private ItemWaitlistResources $resources) {}

    /**
     * The entry.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  ItemWaitlistEntryRecord  $itemWaitlistEntryId  The entry the path names.
     */
    public function __invoke(Request $request, ItemWaitlistEntryRecord $itemWaitlistEntryId): ItemWaitlistEntry
    {
        return $this->resources->one($itemWaitlistEntryId, Caller::of($request));
    }
}
