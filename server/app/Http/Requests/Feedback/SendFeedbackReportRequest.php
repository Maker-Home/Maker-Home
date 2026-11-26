<?php

declare(strict_types=1);

namespace App\Http\Requests\Feedback;

use App\Http\Requests\ApiRequest;
use App\Services\Feedback\FeedbackFiles;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of sending a feedback report (docs/design.md ADM-19): the report as the Feedback widget's
 * protocol, version 1, writes it, as its JSON text, and its screenshot and screen recording, each a file's
 * bytes in base64. What the report holds is read by the operation, which names a field of it that is at fault.
 */
#[Describes('A feedback report and the files it carries, as the Feedback widget\'s request holds them.')]
#[Describes('The report, the JSON text the Feedback widget\'s protocol, version 1, writes: its schemaVersion, id, widgetVersion, type (bug, feature or message), message, url, openedAt and sentAt, and what else it holds. A field the server does not know is left out, and a text or a list past the protocol\'s cap is cut to it. The id is kept once for each sender: a report sent again under an id stored already stores nothing and is answered as the one stored.', field: 'report')]
#[Describes('The screenshot: a PNG, JPEG or WebP picture of at most 5 MB and 8,192 pixels on a side, its bytes in base64, the standard alphabet, padded. Its type is decided from its bytes.', field: 'screenshotBase64', checkedBeyondRules: true)]
#[Describes('The screen recording: a WebM or MP4 video of at most 12 MB, its bytes in base64, the standard alphabet, padded. Its type is decided from its bytes.', field: 'videoBase64', checkedBeyondRules: true)]
#[Example(['report' => '{"schemaVersion":1,"id":"0b9f6c1e-7d55-4a53-9a55-3f1c2f6f1a10","widgetVersion":"1.2.0","type":"bug","message":"Save does nothing on the event page","url":"https://members.example.org/admin/events","openedAt":"2026-01-01T15:02:41.000Z","sentAt":"2026-01-01T15:04:05.000Z"}'])]
final class SendFeedbackReportRequest extends ApiRequest
{
    /** The longest report taken, in characters: the protocol keeps a report under 256 KB. */
    public const int REPORT_MAX = 262_144;

    /** How many characters of base64 are decoded at a time: a whole number of groups of four, a megabyte of text. */
    private const int DECODED_CHUNK = 4 * 262_144;

    /**
     * The report, then each file.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'report' => ['required', 'string', 'min:2', 'max:'.self::REPORT_MAX],
            'screenshotBase64' => ['sometimes', 'string', 'min:4', 'max:'.self::base64Length(2 * FeedbackFiles::SCREENSHOT_MAX_BYTES)],
            'videoBase64' => ['sometimes', 'string', 'min:4', 'max:'.self::base64Length(2 * FeedbackFiles::VIDEO_MAX_BYTES)],
        ];
    }

    /**
     * The check the rules cannot state: each file is base64 of the standard alphabet, padded.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $check = fn (string $field, string $what): \Closure => function (Validator $validator) use ($field, $what): void {
            $text = $this->input($field);
            if ($validator->errors()->has($field) || $text === null) {
                return;
            }
            if (! is_string($text) || ! self::isBase64($text)) {
                $validator->errors()->add($field, "The {$what} could not be read.");
            }
        };

        return ['screenshotBase64' => $check('screenshotBase64', 'screenshot'), 'videoBase64' => $check('videoBase64', 'recording')];
    }

    /**
     * The report's JSON text, as sent.
     */
    public function report(): string
    {
        return (string) $this->validated('report');
    }

    /**
     * The screenshot's bytes, decoded into a temporary file kept in memory and rewound; null where none was sent.
     */
    public function screenshot(): ?\SplFileObject
    {
        return $this->decoded('screenshotBase64');
    }

    /**
     * The recording's bytes, decoded into a temporary file kept in memory and rewound; null where none was sent.
     */
    public function video(): ?\SplFileObject
    {
        return $this->decoded('videoBase64');
    }

    /**
     * A file's bytes, decoded a part at a time, each part let go at once, so the bytes are held once.
     *
     * @param  string  $field  The field.
     */
    private function decoded(string $field): ?\SplFileObject
    {
        $text = $this->validated($field);
        if (! is_string($text)) {
            return null;
        }
        $file = new \SplTempFileObject(-1);
        for ($at = 0, $length = strlen($text); $at < $length; $at += self::DECODED_CHUNK) {
            $file->fwrite((string) base64_decode(substr($text, $at, self::DECODED_CHUNK), true));
        }
        $file->rewind();

        return $file;
    }

    /**
     * The length of the base64 of some bytes, padded.
     *
     * @param  int  $bytes  How many bytes.
     */
    private static function base64Length(int $bytes): int
    {
        return 4 * intdiv($bytes + 2, 3);
    }

    /**
     * Whether a value is base64 of the standard alphabet, padded: its length a multiple of four, every character
     * but at most two `=` at its end of `A-Z`, `a-z`, `0-9`, `+` and `/`, and decoded as such, a part at a time.
     *
     * @param  string  $text  The value as sent.
     */
    private static function isBase64(string $text): bool
    {
        $length = strlen($text);
        if ($length === 0 || $length % 4 !== 0) {
            return false;
        }
        $padding = str_ends_with($text, '==') ? 2 : (str_ends_with($text, '=') ? 1 : 0);
        if (strspn($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/', 0, $length - $padding) !== $length - $padding) {
            return false;
        }
        for ($at = 0; $at < $length; $at += self::DECODED_CHUNK) {
            if (base64_decode(substr($text, $at, self::DECODED_CHUNK), true) === false) {
                return false;
            }
        }

        return true;
    }
}
