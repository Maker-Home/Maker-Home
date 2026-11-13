<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\Capabilities\CallAnswer;
use Symfony\Component\HttpFoundation\Response;

/**
 * An answer whose body belongs to a provider (the contract's `x-opaqueBody` on an answer): what the door
 * of the webhook queue answers a proven call with when its receiver gave a body for its sender to read
 * (docs/design.md INT-9). The answer writer passes it on as it is, and the contract declares it as a body
 * of any type, beside the usual answer with none.
 */
final class OpaqueAnswer extends Response
{
    /**
     * @param  CallAnswer  $answer  The body and its type, bounded in size.
     */
    public function __construct(CallAnswer $answer)
    {
        parent::__construct($answer->body, 200, ['Content-Type' => $answer->contentType]);
    }
}
