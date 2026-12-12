<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * One hook, as it was announced (docs/design.md section 6.3, INT-7): its name, its own id, the version of
 * its payload, when it happened, the payload, the request it came from, who caused it and the first-party
 * frontend the call came through. What a listener is given, and what every delivery to an outgoing
 * webhook is made from; the frontend is a listener's alone, so a link it sends lands there (API-13), and
 * no delivery carries it.
 *
 * The payload is what the announcer was told ({@see HookAnnouncer}), split by one rule: a key ending in
 * `Id` is an id of a record the hook is about and holds a public id, or null for none, which is left out;
 * every other key is a plain detail. The names of the fields that changed are given by the part that
 * announces, where it knows them, as the API names them; each is a lowerCamelCase name, given once.
 */
final readonly class HookAnnouncement
{
    /** The version of every hook's payload until a hook's payload changes shape. */
    public const int VERSION = 1;

    /**
     * @param  PublicId  $hookId  The hook's own id, the same on every delivery of it.
     * @param  HookName  $name  What happened.
     * @param  int  $version  The version of the payload.
     * @param  \DateTimeImmutable  $happenedAt  When, in UTC.
     * @param  array<string, string>  $ids  The public ids of the records it is about, by name.
     * @param  list<string>  $changedFields  The names of the fields that changed.
     * @param  array<string, string|int|bool|null>  $details  The plain details at that moment, by name.
     * @param  ?string  $requestId  The request it came from (LOG-2); null for work no request led to.
     * @param  ?string  $causedByPersonId  The public id of the person who caused it, when one did.
     * @param  ?string  $causedByIntegrationKeyId  The public id of the integration key that caused it, when one did.
     * @param  ?string  $frontendKeyId  The public id of the frontend's key the call came through, when one did.
     * @param  ?string  $frontendOrigin  The origin that frontend stated for itself, checked; null for none.
     */
    public function __construct(
        public PublicId $hookId,
        public HookName $name,
        public int $version,
        public \DateTimeImmutable $happenedAt,
        public array $ids,
        public array $changedFields,
        public array $details,
        public ?string $requestId,
        public ?string $causedByPersonId,
        public ?string $causedByIntegrationKeyId,
        public ?string $frontendKeyId = null,
        public ?string $frontendOrigin = null,
    ) {}

    /** What a changed field's name looks like: the API's lowerCamelCase (D64). */
    private const string FIELD_NAME = '/^[a-z][A-Za-z0-9]*$/';

    /**
     * Check the names an announcer gave as the fields that changed.
     *
     * @param  array<int, string>  $changedFields  The names, as announced.
     *
     * @throws \LogicException When a name is not a lowerCamelCase name, or is given twice: a bug in the
     *                         part that announced.
     */
    public static function checkChangedFields(array $changedFields): void
    {
        foreach ($changedFields as $field) {
            if (preg_match(self::FIELD_NAME, $field) !== 1) {
                throw new \LogicException("A hook's changed field {$field} is not a field's name in the API.");
            }
        }
        if (count(array_unique($changedFields)) !== count($changedFields)) {
            throw new \LogicException("A hook's changed fields name one field twice.");
        }
    }

    /**
     * The ids and the details of what an announcer was told.
     *
     * @param  array<string, string|int|bool|null>  $about  The ids and plain details, as announced.
     * @return array{ids: array<string, string>, details: array<string, string|int|bool|null>}
     *
     * @throws \LogicException When a key ending in `Id` holds anything but a public id or null: a bug in
     *                         the part that announced.
     */
    public static function split(array $about): array
    {
        $ids = [];
        $details = [];
        foreach ($about as $key => $value) {
            if (! str_ends_with($key, 'Id')) {
                $details[$key] = $value;

                continue;
            }
            if ($value === null) {
                continue;
            }
            if (! is_string($value) || PublicId::fromText($value) instanceof Refusal) {
                throw new \LogicException("A hook's {$key} is a public id or null.");
            }
            $ids[$key] = $value;
        }

        return ['ids' => $ids, 'details' => $details];
    }
}
