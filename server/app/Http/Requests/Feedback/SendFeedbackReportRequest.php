<?php

declare(strict_types=1);

namespace App\Http\Requests\Feedback;

use App\Http\Requests\ApiRequest;
use App\Services\Feedback\FeedbackFiles;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Files\Base64Files;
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
#[Example(['report' => '{"schemaVersion":1,"id":"0b9f6c1e-7d55-4a53-9a55-3f1c2f6f1a10","widgetVersion":"1.2.0","type":"bug","message":"Save does nothing on the event page","url":"https://members.example.org/admin/sessions","openedAt":"2026-01-01T15:02:41.000Z","sentAt":"2026-01-01T15:04:05.000Z"}'])]
final class SendFeedbackReportRequest extends ApiRequest
{
    /** The longest report taken, in characters: the protocol keeps a report under 256 KB. */
    public const int REPORT_MAX = 262_144;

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
            'screenshotBase64' => ['sometimes', 'string', 'min:4', 'max:'.Base64Files::length(2 * FeedbackFiles::SCREENSHOT_MAX_BYTES)],
            'videoBase64' => ['sometimes', 'string', 'min:4', 'max:'.Base64Files::length(2 * FeedbackFiles::VIDEO_MAX_BYTES)],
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
            if (! is_string($text) || ! Base64Files::isBase64($text)) {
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
     * A file's bytes, decoded into a temporary file kept in memory and rewound; null where none was sent.
     *
     * @param  string  $field  The field.
     */
    private function decoded(string $field): ?\SplFileObject
    {
        $text = $this->validated($field);

        return is_string($text) ? Base64Files::decoded($text) : null;
    }
}
