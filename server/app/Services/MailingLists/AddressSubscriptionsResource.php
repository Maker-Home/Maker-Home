<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\MailingLists\ListAddressSubscriptions;
use App\Http\Resources\MailingLists\MailingListAddressSubscriptions;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;

/**
 * An address's subscriptions as the page a link to manage them opens gives them, built again under the
 * address's row lock, for the check of a change's `If-Match` (docs/design.md API-26, MSG-5): what
 * {@see ListAddressSubscriptions} answers, a record named by nothing of its own but the link's token. A caller
 * whose token stands for no address is given nothing by that read, drew no version, and is asked no tag.
 */
final readonly class AddressSubscriptionsResource implements PathRecordResource
{
    /** The name a write's `If-Match` gives the record. */
    public const string NAME = 'addressSubscriptions';

    /**
     * @param  SubscriptionResources  $resources  The read's answer, and the address the caller's token stands for.
     * @param  ListSubscriptions  $subscriptions  Holds the address's row.
     */
    public function __construct(
        private SubscriptionResources $resources,
        private ListSubscriptions $subscriptions,
    ) {}

    /**
     * Lock the address the caller's token stands for, and answer its subscriptions as the read would; nothing
     * where the token stands for none.
     *
     * @param  ResolvedPath  $path  The path's records: none.
     * @param  Caller  $caller  Who is calling, with the link's token.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?MailingListAddressSubscriptions
    {
        $address = $this->resources->addressOfToken($caller);
        if ($address === null) {
            return null;
        }
        $this->subscriptions->lock($address);

        return $this->resources->forAddress($address);
    }
}
