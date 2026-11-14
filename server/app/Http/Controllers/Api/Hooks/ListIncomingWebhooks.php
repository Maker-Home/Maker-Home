<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Requests\Hooks\ListIncomingWebhooksRequest;
use App\Http\Resources\Hooks\IncomingWebhook;
use App\Http\Resources\Hooks\IncomingWebhookList;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\Integrations\ProviderRecords;
use App\Support\Refusal;

/**
 * Read the log of incoming webhooks (docs/design.md INT-9, OPS-13, ADM-5): every call a provider's
 * outside system made, the newest first, and where its processing stands, without the bodies. A provider
 * id that names no provider lists nothing. A call that is done with, refused or processed, is removed
 * once it is older than a setting keeps calls; one that waits or has failed stays.
 */
final readonly class ListIncomingWebhooks
{
    /**
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  ProviderRecords  $records  The providers' ids.
     */
    public function __construct(
        private IncomingWebhookRows $rows,
        private ProviderRecords $records,
    ) {}

    /**
     * One page of the log.
     *
     * @param  ListIncomingWebhooksRequest  $request  The filters and the page.
     * @return IncomingWebhookList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListIncomingWebhooksRequest $request): IncomingWebhookList|Refusal
    {
        $ids = $this->records->publicIds();
        $providerRecordId = null;
        if ($request->providerId() !== null) {
            $providerRecordId = 0;
            foreach ($ids as $recordId => $publicId) {
                if ($publicId->value === $request->providerId()) {
                    $providerRecordId = $recordId;
                }
            }
        }
        $page = $this->rows->page($providerRecordId, $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $items = [];
        foreach ($page->items as $row) {
            $providerId = $ids[$row->providerRecordId] ?? null;
            if ($providerId !== null) {
                $items[] = IncomingWebhook::of($row, $providerId, false);
            }
        }

        return new IncomingWebhookList($items, $page->nextCursor);
    }
}
