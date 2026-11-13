<?php

declare(strict_types=1);

namespace Providers\SesEmail;

use App\Contracts\Capabilities\DeliveryReport;
use App\Enums\Integrations\DeliveryReportKind;

/**
 * What one of SES's notices says about a message it sent (docs/design.md MSG-6), as Amazon documents
 * both forms: a configuration set's event (`eventType`) and an identity's feedback notice
 * (`notificationType`). A bounce or a complaint is one report for each recipient it names, with the
 * message's id as SES gave it when it took the message. A bounce is for good only when SES says it is
 * `Permanent`; a complaint always puts the address on the list. Every other kind of event (a delivery,
 * a send, a delay) reports nothing.
 */
final readonly class DeliveryNotice
{
    /**
     * @param  ?string  $messageId  SES's id of the message it is about; null when it names none.
     * @param  string  $kind  The kind of event, as SES names it.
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
        $reports = match ($kind) {
            'Bounce' => self::reports($messageId, $data['bounce'] ?? null, 'bouncedRecipients', DeliveryReportKind::Bounced),
            'Complaint' => self::reports($messageId, $data['complaint'] ?? null, 'complainedRecipients', DeliveryReportKind::Complained),
            default => [],
        };

        return new self($messageId, $kind, $reports);
    }

    /**
     * The reports of a bounce or a complaint: one for each recipient with an address.
     *
     * @param  string  $messageId  The message's id.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $detail  The `bounce` or `complaint` object, as decoded.
     * @param  string  $recipientsField  The field that lists its recipients.
     * @param  DeliveryReportKind  $kind  What it is.
     * @return list<DeliveryReport>
     */
    private static function reports(string $messageId, mixed $detail, string $recipientsField, DeliveryReportKind $kind): array
    {
        if (! is_array($detail) || ! is_array($detail[$recipientsField] ?? null)) {
            return [];
        }
        $permanent = $kind === DeliveryReportKind::Complained || ($detail['bounceType'] ?? null) === 'Permanent';
        $at = self::moment($detail['timestamp'] ?? null);
        $reports = [];
        foreach ($detail[$recipientsField] as $recipient) {
            $address = is_array($recipient) ? ($recipient['emailAddress'] ?? null) : null;
            if (is_string($address) && trim($address) !== '') {
                $reports[] = new DeliveryReport($messageId, $kind, trim($address), $permanent, $at);
            }
        }

        return $reports;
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
