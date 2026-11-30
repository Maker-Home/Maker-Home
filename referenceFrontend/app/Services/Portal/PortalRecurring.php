<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\RecurringItem;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StoreWords;

/**
 * What the card Recurring draws (resources/views/components/recurring.blade.php, docs/design.md POR-20):
 * the signed-in person's recurring items not ended, from `listPersonRecurringItems`, or the API's refusal
 * in its own words. The Store, the Membership page and the Payments page draw the card, and the Store's
 * controller asks for it as its page opens. One instance serves one request, so the list is asked for once
 * in a request and never kept past it.
 */
final class PortalRecurring
{
    /** How many of the person's recurring items are read: one page, more than are kept. */
    public const int LIST_LIMIT = 50;

    /** Whether the list has been asked for in this request. */
    private bool $read = false;

    /** @var list<RecurringItem> The recurring items listed, once read. */
    private array $items = [];

    /** The refusal, once read, where the API refused the list or who is calling. */
    private ?ShownRefusal $refused = null;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose recurring items these are.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly PortalPerson $person,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * The person's recurring items not ended, in the order the API lists them.
     *
     * @return list<RecurringItem> Empty where the list was refused.
     */
    public function items(): array
    {
        $this->read();

        return $this->items;
    }

    /**
     * The refusal of the list in the API's words, or null where it was answered.
     */
    public function refused(): ?ShownRefusal
    {
        $this->read();

        return $this->refused;
    }

    /**
     * Ask for the list, once in a request.
     */
    private function read(): void
    {
        if ($this->read) {
            return;
        }
        $this->read = true;
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            $this->refused = $this->refusals->forPerson($token ?? PortalRefusals::unreadable(), 'readCurrentToken');

            return;
        }
        $listed = $this->api->listPersonRecurringItems($token->person->id, null, self::LIST_LIMIT);
        if ($listed instanceof Refusal) {
            $this->refused = $this->refusals->forPerson($listed, 'listPersonRecurringItems');

            return;
        }
        $this->items = array_values(array_filter($listed->items, StoreWords::listed(...)));
    }
}
