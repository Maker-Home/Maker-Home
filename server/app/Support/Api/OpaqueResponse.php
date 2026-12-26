<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\Capabilities\WebhookResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * An answer whose body belongs to a plugin: what the door of the webhook queue answers a call with (INT-9),
 * the short text its receiver gave for its sender to read, or an empty body where it gave none. Its status
 * is 200 either way, so a sender reads one status of success. The answer writer passes it on as it is,
 * and the contract declares it as the plain text or the XML that {@see WebhookResponse} bounds, or none.
 */
final class OpaqueResponse extends Response
{
    /**
     * @param  ?WebhookResponse  $response  The body and its type, bounded in size; null for an empty body.
     */
    public function __construct(?WebhookResponse $response)
    {
        parent::__construct($response->body ?? '', 200, ['Content-Type' => $response->contentType ?? WebhookResponse::CONTENT_TYPE]);
    }
}
