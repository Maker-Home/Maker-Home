<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\RefusalKind;
use App\Support\Refusal;
use Illuminate\Http\JsonResponse;

/**
 * A refusal as it leaves the server: the one envelope, `{"error": {"code", "message", "devMessage",
 * "fields"}}` (docs/design.md API-3), with the status its kind gives, and for a missing permission one
 * more field, `permission`, its key (PRM-8, R238). It keeps the refusal, so a later step can read the
 * code without parsing the body.
 */
final class RefusalResponse extends JsonResponse
{
    /**
     * @param  Refusal  $refusal  The refusal.
     * @param  array<string, string>  $headers  Headers to add, such as `Retry-After`.
     */
    public function __construct(public readonly Refusal $refusal, array $headers = [])
    {
        parent::__construct(
            json_encode([
                'error' => [
                    'code' => $refusal->codeText(),
                    'message' => $refusal->message,
                    'devMessage' => $refusal->devMessage,
                    'fields' => (object) $refusal->fields,
                    ...($refusal->permission === null ? [] : ['permission' => $refusal->permission->value]),
                    ...($refusal->audience === null ? [] : ['audience' => ['set' => $refusal->audience->key->value, 'recordId' => $refusal->audience->recordId]]),
                ],
            ], AnswerWriter::JSON_FLAGS),
            self::statusOf($refusal->kind()),
            $headers,
            0,
            true,
        );
    }

    /**
     * The HTTP status of a kind of refusal. Nothing else chooses a status for one.
     *
     * @param  RefusalKind  $kind  The kind.
     */
    public static function statusOf(RefusalKind $kind): int
    {
        return match ($kind) {
            RefusalKind::Malformed => 400,
            RefusalKind::NoCredential => 401,
            RefusalKind::Forbidden => 403,
            RefusalKind::NotFound => 404,
            RefusalKind::Conflict => 409,
            RefusalKind::Rule => 422,
            RefusalKind::RateLimited => 429,
            RefusalKind::TooLarge => 413,
            RefusalKind::Unexpected => 500,
            RefusalKind::Unavailable => 503,
        };
    }
}
