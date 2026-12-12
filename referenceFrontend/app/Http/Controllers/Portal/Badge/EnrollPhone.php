<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Badge;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\EnrollBadgeRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\DeviceId;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\DeviceName;
use App\Support\Portal\PortalRefusals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/badge/enrollments`: enroll this phone for the signed-in person's badge (docs/design.md
 * ACC-5, ACC-26, `enrollBadge`). The badge's script sends the public key it made, as JSON:
 * `{"publicKey": "<32 bytes in base64url>"}`. The phone is listed by the browser's short name, as a
 * sign-in is, and names this browser's device id where the browser holds one ({@see DeviceId}), so a
 * phone set up again replaces its own earlier enrollment. A repeat with the same key answers the first enrollment, so a phone that lost the answer
 * sends it again.
 *
 * It answers JSON and is never stored: `201 {"personId", "enrollmentId", "name"}`, the person's name being
 * what the badge page shows; or a refusal, under the status that fits it, as `{"refused": <code>,
 * "message": <the sentence for the person>}`. The badge page holds no forgery secret, so the request
 * passes the forgery check by the browser's own mark that it comes from the same origin.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class EnrollPhone
{
    /** The field that holds the public key. */
    public const string KEY_FIELD = 'publicKey';

    /** The longest name a phone is listed by, as the operation takes it. */
    private const int LONGEST_NAME = 100;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose phone it is.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     * @param  DeviceId  $deviceId  This browser's device id.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private DeviceId $deviceId,
    ) {}

    /**
     * Enroll the phone.
     *
     * @param  Request  $request  The request, with the public key in its JSON body.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return self::refused($this->refusals->forPerson($token ?? PortalRefusals::unreadable(), 'readCurrentToken'));
        }
        $publicKey = $request->json(self::KEY_FIELD);
        if (! is_string($publicKey) || preg_match('/^[A-Za-z0-9_-]{43}$/', $publicKey) !== 1) {
            return self::refused(new ShownRefusal(RefusalCode::InvalidArgument->value, 'This phone\'s key could not be read. Open the page again.'));
        }
        $device = trim((string) $request->userAgent());
        $name = $device === '' ? Omitted::Field : mb_substr(DeviceName::of($device), 0, self::LONGEST_NAME);
        $enrolled = $this->api->enrollBadge($token->person->id, new EnrollBadgeRequest($publicKey, $name, $this->deviceId->held() ?? Omitted::Field), 'badge-'.$publicKey);
        if ($enrolled instanceof Refusal) {
            return self::refused($this->refusals->forPerson($enrolled, 'enrollBadge'));
        }

        return new JsonResponse(['personId' => $token->person->id, 'enrollmentId' => $enrolled->id, 'name' => $token->person->name], 201, ['Cache-Control' => 'no-store']);
    }

    /**
     * A refusal as the badge's script reads it.
     *
     * @param  ShownRefusal  $refusal  The refusal, as a person sees it.
     */
    private static function refused(ShownRefusal $refusal): JsonResponse
    {
        return new JsonResponse(['refused' => $refusal->code, 'message' => $refusal->message], AdminResponses::statusOf($refusal), ['Cache-Control' => 'no-store']);
    }
}
