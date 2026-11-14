<?php

declare(strict_types=1);

namespace Providers\SesEmail;

use App\Contracts\Capabilities\DeliveryReport;
use App\Enums\Integrations\DeliveryReportKind;

/**
 * What one of SES's notices says about a message it sent (docs/design.md MSG-6, R104), as Amazon
 * documents both forms: a configuration set's event (`eventType`) and an identity's feedback notice
 * (`notificationType`). A bounce or a complaint is one report for each address the message was sent to
 * (`mail.destination`), with the message's id as SES gave it when it took the message. The recipient a
 * bounce names is the final recipient of its delivery status notice, which for an address that forwards
 * is the address it was forwarded to, so it is not reported. A bounce is for good only when SES says it is
 * `Permanent`; a complaint puts the address on the list, but for one whose feedback says the message is
 * not spam (`not-spam`, such as a message taken out of the junk folder), which reports nothing. Every
 * other kind of event (a delivery, a send, a delay) reports nothing. The kind is named from a fixed list,
 * never with the notice's own words.
 */
final readonly class DeliveryNotice
{
    /** The kinds of notice, as a summary names them. */
    public const array KINDS = ['Bounce' => 'bounce', 'Complaint' => 'complaint'];

    /** What a summary calls every other kind. */
    public const string OTHER_KIND = 'another kind of event';

    /**
     * @param  ?string  $messageId  SES's id of the message it is about; null when it names none.
     * @param  string  $kind  The kind, from {@see KINDS} or {@see OTHER_KIND}.
     * @param  list<DeliveryReport>  $reports  The bounces or complaints it reports.
     */
    private function __construct(
        public ?string $messageId,
        public string $kind,
        public array $reports,
    ) {}

    /**
     * Read the notice SES wrote, which arrives as the text of a topic's notification.
     *
     * @param  string  $text  The notification's `Message`.
     * @return self|null Null when it is not one of SES's notices about a message.
     */
    public static function read(#[\SensitiveParameter] string $text): ?self
    {
        $data = json_decode($text, true, 32);
        if (! is_array($data)) {
            return null;
        }
        $kind = $data['eventType'] ?? $data['notificationType'] ?? null;
        $mail = $data['mail'] ?? null;
        $messageId = is_array($mail) ? ($mail['messageId'] ?? null) : null;
        if (! is_string($kind) || ! is_string($messageId) || trim($messageId) === '') {
            return null;
        }
        $destinations = self::destinations($mail);
        $reports = match ($kind) {
            'Bounce' => self::reports($messageId, $destinations, $data['bounce'] ?? null, DeliveryReportKind::Bounced),
            'Complaint' => self::reports($messageId, $destinations, $data['complaint'] ?? null, DeliveryReportKind::Complained),
            default => [],
        };

        return new self($messageId, self::KINDS[$kind] ?? self::OTHER_KIND, $reports);
    }

    /**
     * The reports of a bounce or a complaint: one for each address the message was sent to. A complaint
     * whose feedback says the message is not spam reports nothing.
     *
     * @param  string  $messageId  The message's id.
     * @param  list<string>  $destinations  The addresses the message was sent to.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $detail  The `bounce` or `complaint` object, as decoded.
     * @param  DeliveryReportKind  $kind  What it is.
     * @return list<DeliveryReport>
     */
    private static function reports(string $messageId, array $destinations, mixed $detail, DeliveryReportKind $kind): array
    {
        if (! is_array($detail)) {
            return [];
        }
        $complained = $kind === DeliveryReportKind::Complained;
        if ($complained && ($detail['complaintFeedbackType'] ?? null) === 'not-spam') {
            return [];
        }
        $permanent = $complained || ($detail['bounceType'] ?? null) === 'Permanent';
        $at = self::moment($detail['timestamp'] ?? null);

        return array_map(static fn (string $address): DeliveryReport => new DeliveryReport($messageId, $kind, $address, $permanent, $at), $destinations);
    }

    /**
     * The addresses the message was sent to, as `mail.destination` lists them.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $mail  The `mail` object, as decoded.
     * @return list<string>
     */
    private static function destinations(mixed $mail): array
    {
        $listed = is_array($mail) && is_array($mail['destination'] ?? null) ? $mail['destination'] : [];
        $addresses = [];
        foreach ($listed as $address) {
            if (is_string($address) && trim($address) !== '') {
                $addresses[] = trim($address);
            }
        }

        return $addresses;
    }

    /**
     * When SES says it happened; the start of the epoch when it does not say so readably, which no
     * decision rests on.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The `timestamp` field, as decoded.
     */
    private static function moment(mixed $value): \DateTimeImmutable
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/', $value) === 1) {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Exception) {
                // Read as unknown below.
            }
        }

        return new \DateTimeImmutable('@0');
    }
}
