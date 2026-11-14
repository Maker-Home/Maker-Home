<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Http\JsonResponse;

/**
 * A JSON document an operation serves whole, as it is stored: the published contract (docs/design.md
 * API-9). It is the one answer that is not a resource class; the answer writer passes it on as it is,
 * and the contract declares it as an object of any fields. Any other response an operation returned
 * would pass the visibility filter by, so the generator stops at one.
 */
final class ServedDocument extends JsonResponse
{
    /**
     * @param  string  $json  The document, as JSON text.
     */
    public function __construct(string $json)
    {
        parent::__construct($json, 200, [], 0, true);
    }
}
