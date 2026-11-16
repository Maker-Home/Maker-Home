<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hooks;

use App\Http\Resources\Hooks\IncomingWebhook;
use App\Services\IncomingWebhooks\IncomingWebhookReplays;
use App\Services\Integrations\PluginRecords;
use App\Support\Api\StandardRefusals;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Refusal;

/**
 * Read one stored incoming webhook (docs/design.md INT-9): with the stored message, which can hold a
 * payer's address or a reference to a payment method, so the operation asks for a recent reauthentication.
 * A call whose kept message cannot be read with the keys the server holds now is answered too, and says
 * so.
 */
final readonly class ReadIncomingWebhook
{
    /**
     * @param  PluginRecords  $records  The plugins' ids.
     * @param  IncomingWebhookReplays  $replays  Whether it can be given up now.
     */
    public function __construct(
        private PluginRecords $records,
        private IncomingWebhookReplays $replays,
    ) {}

    /**
     * Read it.
     *
     * @param  IncomingWebhookRow  $incomingWebhookId  The call the path named.
     * @return IncomingWebhook|Refusal A refusal with code `notFound` when its plugin's record is gone.
     */
    public function __invoke(IncomingWebhookRow $incomingWebhookId): IncomingWebhook|Refusal
    {
        $pluginId = $this->records->publicIds()[$incomingWebhookId->pluginRecordId] ?? null;

        return $pluginId === null ? StandardRefusals::notFound() : IncomingWebhook::of($incomingWebhookId, $pluginId, true, $this->replays->mayGiveUp($incomingWebhookId));
    }
}
