<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\RefusalType;
use App\Support\Refusal;
use Illuminate\Http\JsonResponse;

/**
 * A refusal as it leaves the server: the one envelope, `{"error": {"code", "message", "devMessage",
 * "fields"}}` (docs/design.md API-3), with the status its type gives, and for a missing permission one
 * more field, `permission`, its key (PRM-8, R238); for a set of people, `audience`; and for certifications
 * a class requires, `certifications`, each by its id and name (CERT-5); and for a session's attendance not
 * submitted for want of identity checks, `registrations`, each with its person (CERT-15); and for a person checked in already,
 * `checkIn`, the check-in as it stands (EVT-9); and for a cancel that would cancel linked registrations,
 * `linked`, those registrations (CERT-5, EVT-7); and for a class with a request to change it waiting,
 * `changeRequest`, that request by its id and type (EVT-11); and for a person scanned who is not registered,
 * `seatFree`; and for a scanned code not taken, `reason` (POR-12); and for a price not the one shown, `total`,
 * what the call would charge (EVT-40); and for a person who cannot register now, `blockedUntil`, when that
 * ends, or null where it holds until lifted (EVT-21); and for a check-in or a start of class too early, `opensAt`, from when it is taken (EVT-9). It keeps the refusal, so a later step can read the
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
                    ...($refusal->permission === null ? [] : ['permission' => $refusal->permission instanceof Permission ? $refusal->permission->value : $refusal->permission]),
                    ...($refusal->audience === null ? [] : ['audience' => ['set' => $refusal->audience->key->value, 'recordId' => $refusal->audience->recordId]]),
                    ...($refusal->certifications === [] ? [] : ['certifications' => $refusal->certifications]),
                    ...($refusal->registrations === [] ? [] : ['registrations' => $refusal->registrations]),
                    ...($refusal->checkIn === [] ? [] : ['checkIn' => $refusal->checkIn]),
                    ...($refusal->linked === [] ? [] : ['linked' => $refusal->linked]),
                    ...($refusal->changeRequest === [] ? [] : ['changeRequest' => $refusal->changeRequest]),
                    ...($refusal->seatFree === null ? [] : ['seatFree' => $refusal->seatFree]),
                    ...($refusal->reason === null ? [] : ['reason' => $refusal->reason->value]),
                    ...($refusal->total === null ? [] : ['total' => ['amount' => $refusal->total->amount, 'currency' => $refusal->total->currency]]),
                    ...($refusal->code !== RefusalCode::RegistrationBlocked ? [] : ['blockedUntil' => $refusal->blockedUntil?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')]),
                    ...($refusal->opensAt === null ? [] : ['opensAt' => $refusal->opensAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')]),
                ],
            ], ResponseWriter::JSON_FLAGS),
            self::statusOf($refusal->type()),
            $headers,
            0,
            true,
        );
    }

    /**
     * The HTTP status of a type of refusal. Nothing else chooses a status for one.
     *
     * @param  RefusalType  $type  The type.
     */
    public static function statusOf(RefusalType $type): int
    {
        return match ($type) {
            RefusalType::InvalidArgument => 400,
            RefusalType::NoCredential => 401,
            RefusalType::Forbidden => 403,
            RefusalType::NotFound => 404,
            RefusalType::Conflict => 409,
            RefusalType::PreconditionFailed => 412,
            RefusalType::PreconditionRequired => 428,
            RefusalType::Rule => 422,
            RefusalType::RateLimited => 429,
            RefusalType::TooLarge => 413,
            RefusalType::Unexpected => 500,
            RefusalType::Unavailable => 503,
        };
    }
}
