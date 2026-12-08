<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Nobody acts on a violation of their own (docs/design.md VIO-2, VIO-8, PRM-10): nobody records, changes,
 * withdraws or reviews one on themselves, or adds or removes its files, and an integration key never on its
 * maker's record. The one home of the check every write on a violation asks.
 */
final readonly class ViolationOwnRecord
{
    /**
     * @param  ActedByCaller  $actors  Who calls: a person, or an integration key.
     * @param  ResponsiblePerson  $responsible  Whether a key's maker is the person.
     */
    public function __construct(
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
    ) {}

    /**
     * The refusal of a write on a person's violation by that person, or by a key they made; null otherwise.
     *
     * @param  Caller  $caller  Who calls.
     * @param  int  $personKey  The row key of the person whose violation it is.
     * @param  string  $personId  That person's public id.
     */
    public function refusal(Caller $caller, int $personKey, string $personId): ?Refusal
    {
        if ($caller->personId?->value === $personId) {
            return self::own();
        }
        $by = $this->actors->of($caller);

        return $by !== null && $by->isKey() && $this->responsible->is($by, $personKey) ? self::own() : null;
    }

    /**
     * The refusal of a write on a violation, by the violation's person key.
     *
     * @param  Caller  $caller  Who calls.
     * @param  int  $personKey  The row key of the person whose violation it is.
     */
    public function refusalFor(Caller $caller, int $personKey): ?Refusal
    {
        $publicId = Person::query()->whereKey($personKey)->value('public_id');

        return $this->refusal($caller, $personKey, (string) $publicId);
    }

    /**
     * The refusal of a violation of the caller's own record, or of the record of the maker of the key that calls.
     */
    public static function own(): Refusal
    {
        return new Refusal(RefusalCode::OwnRecord, 'You can\'t record or change a violation of your own. Another person does.', 'The violation is the caller\'s own, or the record of the person who made the integration key that calls, and nobody acts on a violation of their own (VIO-2, VIO-8).');
    }
}
