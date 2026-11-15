<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

use App\Enums\Catalogue\HookName;
use App\Support\Hooks\HookAnnouncement;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * A hook as it is delivered to an outside address (docs/design.md INT-7, INT-8): the one declaration of
 * the body every outgoing webhook receives. The contract's `webhooks.hookDelivery` and its schema are
 * written from this class, and every delivery's body is written from it by the answer writer.
 *
 * A subscription that does not carry personal data receives the ids and the names of the fields that
 * changed, and `facts` is null.
 */
final readonly class HookDelivery
{
    /**
     * @param  PublicId  $id  The hook's own id. The same on every delivery of it.
     * @param  HookName  $name  The hook.
     * @param  int  $version  The version of this hook's payload.
     * @param  \DateTimeInterface  $happenedAt  When it happened.
     * @param  array<string, PublicId>  $ids  The ids of the records the hook is about, by name.
     * @param  list<string>  $changedFields  The names of the fields that changed.
     * @param  array<string, mixed>|null  $facts  A snapshot of the facts at that moment. Null unless the
     *                                            subscription is marked as carrying personal data.
     */
    public function __construct(
        public PublicId $id,
        public HookName $name,
        public int $version,
        public \DateTimeInterface $happenedAt,
        public array $ids,
        public array $changedFields,
        public ?array $facts,
    ) {}

    /**
     * The body of one hook for one subscription.
     *
     * @param  HookAnnouncement  $hook  The hook.
     * @param  bool  $carriesPersonalData  Whether the subscription is marked as carrying personal data.
     *
     * @throws \LogicException When an id is not a public id, which the announcement already refused.
     */
    public static function of(HookAnnouncement $hook, bool $carriesPersonalData): self
    {
        $ids = [];
        foreach ($hook->ids as $name => $id) {
            $ids[$name] = self::publicId($id);
        }

        return new self($hook->hookId, $hook->name, $hook->version, $hook->happenedAt, $ids, $hook->changedFields, $carriesPersonalData ? $hook->facts : null);
    }

    /**
     * The body as it was sent, read back from its JSON text.
     *
     * @param  string  $body  The body, as the delivery keeps it.
     *
     * @throws \LogicException When it is not a body this class wrote, or no longer reads as one
     *                         ({@see readBody()}).
     */
    public static function fromBody(string $body): self
    {
        return self::readBody($body) ?? throw new \LogicException('A delivery keeps the body its hook was written as.');
    }

    /**
     * The body as it was sent, or null where what is kept no longer reads as a body of this declaration:
     * not JSON, another shape, or a hook, an id or a time the code does not know, as a body kept from
     * before its hook was renamed holds. Such a body is never sent again (docs/design.md INT-8).
     *
     * @param  string  $body  The body, as the delivery keeps it.
     */
    public static function readBody(string $body): ?self
    {
        try {
            $read = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($read) || ! is_string($read['id'] ?? null) || ! is_string($read['name'] ?? null) || ! is_int($read['version'] ?? null)
            || ! is_string($read['happenedAt'] ?? null) || ! is_array($read['ids'] ?? null) || ! is_array($read['changedFields'] ?? null)
            || ! array_key_exists('facts', $read) || ! (is_array($read['facts']) || $read['facts'] === null)) {
            return null;
        }
        $name = HookName::tryFrom($read['name']);
        $id = PublicId::fromText($read['id']);
        $happenedAt = self::moment($read['happenedAt']);
        if ($name === null || $id instanceof Refusal || $happenedAt === null) {
            return null;
        }
        $ids = [];
        foreach ($read['ids'] as $idName => $text) {
            $named = PublicId::fromText(is_string($text) ? $text : '');
            if ($named instanceof Refusal) {
                return null;
            }
            $ids[(string) $idName] = $named;
        }
        $changed = array_values(array_map(static fn (mixed $field): string => is_string($field) ? $field : '', $read['changedFields']));
        $facts = null;
        if (is_array($read['facts'])) {
            $facts = [];
            foreach ($read['facts'] as $factName => $fact) {
                $facts[(string) $factName] = $fact;
            }
        }

        return new self($id, $name, $read['version'], $happenedAt, $ids, $changed, $facts);
    }

    /**
     * A moment from the text a body gives it; null where it is not one.
     *
     * @param  string  $text  The moment, as ISO 8601.
     */
    private static function moment(string $text): ?\DateTimeImmutable
    {
        try {
            return CarbonImmutable::parse($text)->utc()->toDateTimeImmutable();
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /**
     * A public id from its text.
     *
     * @param  string  $text  The id.
     *
     * @throws \LogicException When it is not one.
     */
    private static function publicId(string $text): PublicId
    {
        $id = PublicId::fromText($text);
        if ($id instanceof Refusal) {
            throw new \LogicException('A hook names its records by their public ids.');
        }

        return $id;
    }
}
