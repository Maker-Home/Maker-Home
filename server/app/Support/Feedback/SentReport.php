<?php

declare(strict_types=1);

namespace App\Support\Feedback;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Feedback\FeedbackCaptureSurface;
use App\Enums\Feedback\FeedbackErrorType;
use App\Enums\Feedback\FeedbackType;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Refusal;

/**
 * A feedback report as a page sent it (docs/design.md ADM-19), read from the JSON text of the Feedback
 * widget's protocol, version 1, and held to that protocol's caps on arrival: a text longer than its cap is
 * cut, a list longer than its cap keeps its newest entries, and what the server does not know is left out.
 * Everything here is the page's claim. A report that is not a JSON object, that nests deeper than the
 * protocol allows, whose version is not 1, or whose required fields are missing or wrong is refused, naming
 * the field at fault. A message that holds what could be a card's number is refused too, so no card's
 * number is kept (P4).
 */
final readonly class SentReport
{
    /** The only version of the report taken. */
    public const int SCHEMA_VERSION = 1;

    /** The longest message kept, in characters: the widget's own largest. */
    public const int MESSAGE_MAX = 20_000;

    /** The longest address kept, in characters. */
    public const int URL_MAX = 2_000;

    /** The longest title kept, in characters. */
    public const int TITLE_MAX = 200;

    /** The most errors kept. */
    public const int ERRORS_MAX = 100;

    /** The most requests kept. */
    public const int REQUESTS_MAX = 100;

    /** The most pages of a recording kept. */
    public const int PAGES_MAX = 50;

    /** The deepest a report may nest, with a level to spare for the document itself. */
    private const int DEPTH = 17;

    /** The longest text of an error kept, in characters. */
    private const int ERROR_MESSAGE_MAX = 500;

    /** The longest stack of an error kept, in characters. */
    private const int STACK_MAX = 2_000;

    /** The longest of the browser's own short texts kept, in characters. */
    private const int SHORT_MAX = 100;

    /** The longest user agent kept, in characters. */
    private const int USER_AGENT_MAX = 500;

    /** The field of an error that says what it was, as the protocol names it. */
    private const string ERROR_TYPE_FIELD = "\x6Bind";

    /** A report's id: a UUID. */
    private const string UUID_PATTERN = '/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/';

    /**
     * @param  string  $id  The id the page gave the report, in lower case.
     * @param  string  $widgetVersion  The widget's version.
     * @param  FeedbackType  $type  What the person picked.
     * @param  string  $message  What the person typed.
     * @param  string  $url  The page's address.
     * @param  ?string  $title  The page's title; null where none was sent.
     * @param  ?string  $referrer  The page before; null where none was sent.
     * @param  \DateTimeImmutable  $openedAt  When the panel was opened.
     * @param  \DateTimeImmutable  $sentAt  When Send was pressed.
     * @param  ?string  $release  The release the page said it was; null where none was sent.
     * @param  ?array<string, mixed>  $client  The browser's details, each the server knows; null where none were sent.
     * @param  list<array<string, mixed>>  $errors  The errors, oldest first, each in the server's names.
     * @param  list<array<string, mixed>>  $requests  The requests, oldest first.
     * @param  list<array<string, mixed>>  $pages  The pages a recording went through, oldest first.
     * @param  array<string, array<string, mixed>>  $attachments  What the page said of each file it attached, by `screenshot` and `video`.
     */
    private function __construct(
        public string $id,
        public string $widgetVersion,
        public FeedbackType $type,
        public string $message,
        public string $url,
        public ?string $title,
        public ?string $referrer,
        public \DateTimeImmutable $openedAt,
        public \DateTimeImmutable $sentAt,
        public ?string $release,
        public ?array $client,
        public array $errors,
        public array $requests,
        public array $pages,
        public array $attachments,
    ) {}

    /**
     * Read a report.
     *
     * @param  string  $text  The report's JSON text, as the page sent it.
     * @return self|Refusal A refusal with code `reportVersionUnsupported` for a report of another version, or
     *                      `invalidArgument` naming the field at fault, `report` for one that is no JSON object.
     */
    public static function read(string $text): self|Refusal
    {
        try {
            $report = json_decode($text, true, self::DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::invalid('report', 'The report could not be read. Reload the page and send it again.');
        }
        if (! is_array($report) || array_is_list($report)) {
            return self::invalid('report', 'The report could not be read. Reload the page and send it again.');
        }
        if (! is_int($report['schemaVersion'] ?? null)) {
            return self::invalid('schemaVersion', 'The report could not be read. Reload the page and send it again.');
        }
        if ($report['schemaVersion'] !== self::SCHEMA_VERSION) {
            return new Refusal(RefusalCode::ReportVersionUnsupported, 'This page is out of date. Reload it and send your report again.', 'The report\'s schemaVersion is not 1, the only version taken.', ['schemaVersion' => 'Only version 1 is taken.']);
        }
        $id = $report['id'] ?? null;
        if (! is_string($id) || preg_match(self::UUID_PATTERN, $id) !== 1) {
            return self::invalid('id', 'The report could not be read. Reload the page and send it again.');
        }
        $widgetVersion = self::text($report, 'widgetVersion', 20);
        if ($widgetVersion === null) {
            return self::invalid('widgetVersion', 'The report could not be read. Reload the page and send it again.');
        }
        $type = is_string($report['type'] ?? null) ? FeedbackType::tryFrom($report['type']) : null;
        if ($type === null) {
            return self::invalid('type', 'Choose Bug, Feature request or Message.');
        }
        $message = is_string($report['message'] ?? null) ? trim($report['message']) : '';
        if ($message === '') {
            return self::invalid('message', 'Type what you want to tell us.');
        }
        if (PaymentCardDigits::payerEntry()->holds($message)) {
            return self::invalid('message', 'Take the card number out of your message. Never send a card number here.');
        }
        $url = self::text($report, 'url', self::URL_MAX);
        if ($url === null) {
            return self::invalid('url', 'The report could not be read. Reload the page and send it again.');
        }
        $openedAt = self::moment($report['openedAt'] ?? null);
        if ($openedAt === null) {
            return self::invalid('openedAt', 'The report could not be read. Reload the page and send it again.');
        }
        $sentAt = self::moment($report['sentAt'] ?? null);
        if ($sentAt === null) {
            return self::invalid('sentAt', 'The report could not be read. Reload the page and send it again.');
        }

        return new self(
            strtolower($id),
            $widgetVersion,
            $type,
            mb_substr($message, 0, self::MESSAGE_MAX),
            $url,
            self::text($report, 'title', self::TITLE_MAX),
            self::text($report, 'referrer', self::URL_MAX),
            $openedAt,
            $sentAt,
            self::text($report, 'release', 40),
            self::client($report['client'] ?? null),
            self::entries($report['errors'] ?? null, self::ERRORS_MAX, self::error(...)),
            self::entries($report['requests'] ?? null, self::REQUESTS_MAX, self::request(...)),
            self::entries($report['pages'] ?? null, self::PAGES_MAX, self::page(...)),
            self::attachments($report['attachments'] ?? null),
        );
    }

    /**
     * The refusal of a report whose field is missing or wrong.
     *
     * @param  string  $field  The field at fault.
     * @param  string  $words  What the person is told.
     */
    private static function invalid(string $field, string $words): Refusal
    {
        $refusal = StandardRefusals::invalidArgument([$field => $words], "The report's field {$field} is missing or not what the protocol says.");

        return new Refusal($refusal->code, $words, $refusal->devMessage, $refusal->fields);
    }

    /**
     * A text of an object, cut to its cap; null where it is absent, not a text or empty.
     *
     * @param  array<array-key, mixed>  $object  The object.
     * @param  string  $field  The field.
     * @param  int  $max  The cap, in characters.
     */
    private static function text(array $object, string $field, int $max): ?string
    {
        $value = $object[$field] ?? null;
        if (! is_string($value) || trim($value) === '' || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        return mb_substr($value, 0, $max);
    }

    /**
     * A moment in ISO 8601 with its offset; null where it is not one.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  What was sent, as JSON decoded it.
     */
    private static function moment(mixed $value): ?\DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})\z/', $value) !== 1) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value)->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * A whole number of an object; null where it is not one.
     *
     * @param  array<array-key, mixed>  $object  The object.
     * @param  string  $field  The field.
     */
    private static function integer(array $object, string $field): ?int
    {
        $value = $object[$field] ?? null;

        return is_int($value) ? $value : (is_float($value) && is_finite($value) && abs($value) < 1e15 ? (int) round($value) : null);
    }

    /**
     * A pair of whole numbers, as a width and a height; null where it is not one.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  What was sent, as JSON decoded it.
     * @return ?list<int>
     */
    private static function size(mixed $value): ?array
    {
        return is_array($value) && array_is_list($value) && count($value) === 2 && is_int($value[0]) && is_int($value[1]) ? [$value[0], $value[1]] : null;
    }

    /**
     * The newest entries of a list, oldest first, each read; an entry that reads as nothing is left out.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  What was sent, as JSON decoded it.
     * @param  int  $max  The most kept.
     * @param  \Closure(array<array-key, mixed>): ?array<string, mixed>  $entry  Reads one entry.
     * @return list<array<string, mixed>>
     */
    private static function entries(mixed $value, int $max, \Closure $entry): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }
        $read = [];
        foreach (array_slice($value, -$max) as $one) {
            $kept = is_array($one) ? $entry($one) : null;
            if ($kept !== null) {
                $read[] = $kept;
            }
        }

        return $read;
    }

    /**
     * Drop the fields that hold nothing.
     *
     * @param  array<string, mixed>  $fields  The fields.
     * @return array<string, mixed>
     */
    private static function present(array $fields): array
    {
        return array_filter($fields, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The browser's details; null where none were sent.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  What was sent, as JSON decoded it.
     * @return ?array<string, mixed>
     */
    private static function client(mixed $value): ?array
    {
        if (! is_array($value) || array_is_list($value)) {
            return null;
        }
        $ratio = $value['pixelRatio'] ?? null;
        $client = self::present([
            'userAgent' => self::text($value, 'userAgent', self::USER_AGENT_MAX),
            'language' => self::text($value, 'language', self::SHORT_MAX),
            'timeZone' => self::text($value, 'timeZone', self::SHORT_MAX),
            'viewport' => self::size($value['viewport'] ?? null),
            'screen' => self::size($value['screen'] ?? null),
            'pixelRatio' => (is_int($ratio) || is_float($ratio)) && is_finite((float) $ratio) && $ratio > 0 && $ratio < 100 ? (float) $ratio : null,
            'online' => is_bool($value['online'] ?? null) ? $value['online'] : null,
            'touch' => is_bool($value['touch'] ?? null) ? $value['touch'] : null,
        ]);

        return $client === [] ? null : $client;
    }

    /**
     * One error; null where it has no text.
     *
     * @param  array<array-key, mixed>  $value  What was sent.
     * @return ?array<string, mixed>
     */
    private static function error(array $value): ?array
    {
        $message = self::text($value, 'message', self::ERROR_MESSAGE_MAX);
        if ($message === null) {
            return null;
        }
        $type = $value[self::ERROR_TYPE_FIELD] ?? null;
        $count = self::integer($value, 'count');

        return self::present([
            'type' => FeedbackErrorType::fromSent(is_string($type) ? $type : '')->value,
            'message' => $message,
            'source' => self::text($value, 'source', self::URL_MAX),
            'line' => self::integer($value, 'line'),
            'column' => self::integer($value, 'column'),
            'stack' => self::text($value, 'stack', self::STACK_MAX),
            'at' => self::moment($value['at'] ?? null)?->format('Y-m-d\TH:i:s.v\Z'),
            'count' => $count !== null && $count >= 1 ? $count : 1,
            'page' => self::text($value, 'page', self::URL_MAX),
        ]);
    }

    /**
     * One request; null where it has no address.
     *
     * @param  array<array-key, mixed>  $value  What was sent.
     * @return ?array<string, mixed>
     */
    private static function request(array $value): ?array
    {
        $url = self::text($value, 'url', self::URL_MAX);
        if ($url === null) {
            return null;
        }
        $status = self::integer($value, 'status');
        $ms = self::integer($value, 'ms');

        return self::present([
            'url' => $url,
            'status' => $status !== null && $status >= 0 && $status < 1000 ? $status : null,
            'ms' => $ms !== null && $ms >= 0 ? $ms : null,
            'at' => self::moment($value['at'] ?? null)?->format('Y-m-d\TH:i:s.v\Z'),
            'page' => self::text($value, 'page', self::URL_MAX),
        ]);
    }

    /**
     * One page a recording went through; null where it has no address.
     *
     * @param  array<array-key, mixed>  $value  What was sent.
     * @return ?array<string, mixed>
     */
    private static function page(array $value): ?array
    {
        $url = self::text($value, 'url', self::URL_MAX);

        return $url === null ? null : self::present([
            'url' => $url,
            'title' => self::text($value, 'title', self::TITLE_MAX),
            'at' => self::moment($value['at'] ?? null)?->format('Y-m-d\TH:i:s.v\Z'),
        ]);
    }

    /**
     * What the page said of each file it attached, by `screenshot` and `video`.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  What was sent, as JSON decoded it.
     * @return array<string, array<string, mixed>>
     */
    private static function attachments(mixed $value): array
    {
        if (! is_array($value) || array_is_list($value)) {
            return [];
        }
        $read = [];
        foreach (['screenshot', 'video'] as $part) {
            $file = $value[$part] ?? null;
            if (! is_array($file) || array_is_list($file)) {
                continue;
            }
            $surface = $file['surface'] ?? null;
            $ms = self::integer($file, 'ms');
            $read[$part] = self::present([
                'size' => self::size($file['size'] ?? null),
                'ms' => $ms !== null && $ms >= 0 ? $ms : null,
                'surface' => is_string($surface) ? FeedbackCaptureSurface::tryFrom($surface)?->value : null,
            ]);
        }

        return $read;
    }
}
