<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\RefusalCode;
use Illuminate\Http\JsonResponse;

/**
 * What the server answers when something it did not expect went wrong: the same envelope as a refusal,
 * so no answer leaves in another shape (docs/design.md API-3), with the catalogue's code for it,
 * `unexpected`, or `unavailable` while the server is down for maintenance, and the status that code's
 * type gives. It says nothing of what went wrong: that is in the log, under the request id.
 */
final class FailureResponse extends JsonResponse
{
    /**
     * @param  int  $status  500, or 503 while the server is down for maintenance.
     */
    public function __construct(int $status = 500)
    {
        $code = $status === 503 ? RefusalCode::Unavailable : RefusalCode::Unexpected;
        $unavailable = $code === RefusalCode::Unavailable;
        parent::__construct(
            json_encode([
                'error' => [
                    'code' => $code->value,
                    'message' => $unavailable ? 'The system is down for a short while. Please try again soon.' : 'Something went wrong. Please try again.',
                    'devMessage' => $unavailable ? 'The server is down for maintenance.' : 'The server failed unexpectedly. The request ID of this response finds it in the log.',
                    'fields' => (object) [],
                ],
            ], ResponseWriter::JSON_FLAGS),
            RefusalResponse::statusOf($code->type()),
            [],
            0,
            true,
        );
    }
}
