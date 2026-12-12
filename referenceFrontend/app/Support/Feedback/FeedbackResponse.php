<?php

declare(strict_types=1);

namespace App\Support\Feedback;

use App\ApiClient\FeedbackReport;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\JsonResponse;

/**
 * The answers the frontend's endpoint gives the Feedback widget (docs/design.md ADM-19), as the widget's
 * protocol, version 1, writes them: a stored report is 201 with its id; a refusal is a status and
 * `{"error": {"code", "message", "field"}}`, its code one of the protocol's, its message the server's words
 * for the person, and `field` the part or the report's field at fault where there is one. The server's own
 * code decides the protocol's: a field at fault is `invalid`, a report of another version
 * `unsupportedVersion`, no sign-in `unauthorized`, a file too large `tooLarge`, a file of a type not taken
 * `unsupportedMedia`, too many reports `rateLimited`; anything else keeps its status, and a fault of the
 * server or one it cannot answer now is a 500, which the widget offers to send again.
 */
final class FeedbackResponse
{
    /** The server's names of the files' fields, by the protocol's names of their parts. */
    private const array PARTS = ['screenshotBase64' => 'screenshot', 'videoBase64' => 'video'];

    /**
     * A report stored, or one stored already under its id.
     *
     * @param  FeedbackReport  $report  The report, as the server answered it.
     */
    public static function stored(FeedbackReport $report): JsonResponse
    {
        return new JsonResponse(['id' => $report->id], 201, ['Cache-Control' => 'no-store']);
    }

    /**
     * A refusal, as the protocol writes one.
     *
     * @param  int  $status  The HTTP status.
     * @param  string  $code  The protocol's code.
     * @param  string  $message  The words for the person.
     * @param  ?string  $field  The part or the field at fault; null for none.
     * @param  array<string, string>  $headers  Headers to add.
     */
    public static function refusal(int $status, string $code, string $message, ?string $field = null, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => ['code' => $code, 'message' => $message, ...($field === null ? [] : ['field' => $field])]], $status, ['Cache-Control' => 'no-store', ...$headers]);
    }

    /**
     * The server's refusal, as the protocol writes it.
     *
     * @param  Refusal  $refusal  The refusal.
     */
    public static function refused(Refusal $refusal): JsonResponse
    {
        $status = AdminResponses::statusOf(ShownRefusal::of($refusal));
        $error = $refusal->error;
        $field = array_key_first($error->fields);
        $field = $field === null ? null : (self::PARTS[$field] ?? $field);

        return match ($error->code) {
            'invalidArgument' => self::refusal(400, 'invalid', $error->message, $field),
            'reportVersionUnsupported' => self::refusal(400, 'unsupportedVersion', $error->message, $field),
            'noCredential', 'permissionMissing', 'scopeExcludes', 'secondFactorNeeded' => self::refusal($status, 'unauthorized', $error->message),
            'attachmentTooLarge', 'requestTooLarge' => self::refusal(413, 'tooLarge', $error->message, $field),
            'attachmentRefused' => self::refusal(415, 'unsupportedMedia', $error->message, $field),
            'overLimit' => self::refusal(429, 'rateLimited', $error->message),
            default => $status >= 500 ? self::refusal(500, $error->code, $error->message) : self::refusal($status, $error->code, $error->message, $field),
        };
    }
}
