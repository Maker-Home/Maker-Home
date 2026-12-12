<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\Capabilities\WebhookResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * An answer whose body belongs to a plugin: what the door of the webhook queue answers a proven call
 * with when its receiver gave a short text for its sender to read (docs/design.md INT-9). The answer
 * writer passes it on as it is, and the contract declares it as the plain text or the XML that
 * {@see WebhookResponse} bounds, beside the usual answer with none.
 */
final class OpaqueResponse extends Response
{
    /**
     * @param  WebhookResponse  $response  The body and its type, bounded in size.
     */
    public function __construct(WebhookResponse $response)
    {
        parent::__construct($response->body, 200, ['Content-Type' => $response->contentType]);
    }
}
