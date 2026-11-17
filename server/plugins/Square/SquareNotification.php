<?php

declare(strict_types=1);

namespace Plugins\Square;

/**
 * What a notification Square posts says, as its webhooks reference documents the body, read without
 * proving it: `merchant_id`, `type` (such as `payment.updated`), `event_id`, which Square sends again
 * unchanged when it retries the notification, `created_at`, and `data` with the object's `type`, its
 * `id` and the `object` itself under a field named for its type (`data.object.payment`).
 *
 * The record a notification is about is the payment, so every notification of one charge is worked in
 * order: a payment's own id, the payment a refund gives back from, and the payment a dispute disputes.
 * Any other names its object, else itself.
 */
final readonly class SquareNotification
{
    /** What an event's id looks like. */
    private const string EVENT_ID = '/^[A-Za-z0-9_-]{1,100}$/';

    /** What an object's id looks like, taken as a record's key. */
    private const string OBJECT_ID = '/^[A-Za-z0-9:_-]{1,190}$/';

    /**
     * @param  string  $type  The notification's type, such as payment.updated.
     * @param  string  $eventId  Square's own id for it, the same on each retry.
     * @param  \DateTimeImmutable  $createdAt  When Square made it, as its signed body says.
     * @param  string  $objectType  The type of the object it carries, such as payment.
     * @param  array<array-key, mixed>  $object  The object, as Square gives it; empty where it carries none.
     * @param  string  $recordKey  The record it is about.
     */
    private function __construct(
        public string $type,
        public string $eventId,
        public \DateTimeImmutable $createdAt,
        public string $objectType,
        public array $object,
        public string $recordKey,
    ) {}

    /**
     * Read a notification's body.
     *
     * @param  string  $body  The body as it arrived.
     * @return self|string The notification; why it is not one of Square's, in words that carry nothing of it.
     */
    public static function read(#[\SensitiveParameter] string $body): self|string
    {
        $data = json_decode($body, true, 32);
        if (! is_array($data)) {
            return 'The body is not a notification of Square\'s.';
        }
        $type = SquareTerms::text($data, 'type');
        $eventId = SquareTerms::text($data, 'event_id');
        $createdAt = SquareTerms::time($data['created_at'] ?? null);
        if ($type === null || preg_match('/^[a-z_]+(\.[a-z_]+){1,3}$/', $type) !== 1 || $eventId === null || preg_match(self::EVENT_ID, $eventId) !== 1 || $createdAt === null) {
            return 'The notification does not carry its type, its event id and when it was created, as Square gives them.';
        }
        $inner = SquareTerms::part($data, 'data');
        $objectType = SquareTerms::text($inner, 'type') ?? '';
        $object = $objectType === '' ? [] : SquareTerms::part(SquareTerms::part($inner, 'object'), $objectType);
        $key = match ($objectType) {
            'payment' => SquareTerms::text($inner, 'id'),
            'refund' => SquareTerms::text($object, 'payment_id') ?? SquareTerms::text($inner, 'id'),
            'dispute' => SquareTerms::text(SquareTerms::part($object, 'disputed_payment'), 'payment_id') ?? SquareTerms::text($inner, 'id'),
            default => SquareTerms::text($inner, 'id'),
        };

        return new self($type, $eventId, $createdAt, $objectType, $object, $key !== null && preg_match(self::OBJECT_ID, $key) === 1 ? $key : $eventId);
    }
}
