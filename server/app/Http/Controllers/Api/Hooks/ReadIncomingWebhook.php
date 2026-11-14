<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Resources\Hooks\IncomingWebhook;
use App\Services\Integrations\PluginRecords;
use App\Support\Api\StandardRefusals;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Refusal;

/**
 * Read one stored incoming webhook (docs/design.md INT-9): with the stored message, which can hold a
 * payer's address or a reference to a payment method, so the operation asks for a recent fresh proof.
 */
final readonly class ReadIncomingWebhook
{
    /**
     * @param  PluginRecords  $records  The plugins' ids.
     */
    public function __construct(private PluginRecords $records) {}

    /**
     * Read it.
     *
     * @param  IncomingWebhookRow  $incomingWebhookId  The call the path named.
     * @return IncomingWebhook|Refusal A refusal with code `notFound` when its plugin's record is gone.
     */
    public function __invoke(IncomingWebhookRow $incomingWebhookId): IncomingWebhook|Refusal
    {
        $pluginId = $this->records->publicIds()[$incomingWebhookId->pluginRecordId] ?? null;

        return $pluginId === null ? StandardRefusals::notFound() : IncomingWebhook::of($incomingWebhookId, $pluginId, true);
    }
}
