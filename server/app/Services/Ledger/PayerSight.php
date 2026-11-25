<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Whether a caller may be given the ledger's records of one payer (docs/design.md R129, SEC-10, D187):
 * every such record names its payer whole, by id and name, and is the payer's money, so it is given only
 * to a caller who sees both of that payer, as the permission function says. The one function the ledger's
 * operations ask where the layer does not (a person's lists, a payer named in a body) and that its words
 * for a reauthentication ask, so a payer the caller may not be given is refused exactly as an id that names nobody.
 */
final readonly class PayerSight
{
    /** @var list<VisibilityClass> What a caller must see of a payer to be given a record of their ledger. */
    public const array NEEDED = [VisibilityClass::Money, VisibilityClass::Name];

    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  VisibleClassesOfMany  $many  Says it for many payers at once.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private VisibleClassesOfMany $many,
    ) {}

    /**
     * Whether the caller sees the payer's name and money.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $payerId  The payer.
     */
    public function shows(Caller $caller, PublicId $payerId): bool
    {
        $seen = $this->permissions->visibleClasses($caller, $payerId);

        return array_diff(array_map(static fn (VisibilityClass $class): string => $class->value, self::NEEDED), array_map(static fn (VisibilityClass $class): string => $class->value, $seen)) === [];
    }

    /**
     * Whether the caller sees the name and the money of each of some payers, as {@see shows()} says it
     * for one, read for them all at once, so a list of many payers' records costs what one does.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $payers  The payers.
     * @return array<string, bool> By each payer's public id.
     */
    public function showsEach(Caller $caller, array $payers): array
    {
        $needed = array_map(static fn (VisibilityClass $class): string => $class->value, self::NEEDED);
        $shown = [];
        foreach ($this->many->visibleClassesOfMany($caller, $payers) as $payerId => $seen) {
            $shown[(string) $payerId] = array_diff($needed, array_map(static fn (VisibilityClass $class): string => $class->value, $seen)) === [];
        }

        return $shown;
    }

    /**
     * The answer for a list of one payer's records, asked by the operation's own code, which returns its
     * refusal: refused where the caller may not be given the payer, naming the permission that shows the
     * first class of {@see self::NEEDED} they do not see, exactly as for an id that names nobody. The request
     * is marked, and the refusal counted against the caller once the operation's transaction has ended, as
     * the layer counts its own (SEC-28).
     *
     * @param  Request  $request  The operation's request, which names the caller.
     * @param  Person  $payer  The person the path named.
     * @return true|Refusal A refusal with code `permissionMissing`.
     */
    public function forPayersList(Request $request, Person $payer): true|Refusal
    {
        $seen = array_map(static fn (VisibilityClass $class): string => $class->value, $this->permissions->visibleClasses(Caller::of($request), $payer->publicId()));
        foreach (self::NEEDED as $class) {
            if (! in_array($class->value, $seen, true)) {
                return RecordPermissions::notPermitted($request, $class);
            }
        }

        return true;
    }

    /**
     * Whether the caller sees the money and the name of everyone, as a list of every payer's records needs:
     * its rows would otherwise be left out one by one, and their count would tell what the rows do not.
     *
     * @param  Caller  $caller  Who is calling.
     * @return true|Refusal A refusal with code `permissionMissing` naming the permission that would show
     *                      the first class the caller does not see for everyone, money before the name,
     *                      or `secondFactorNeeded` where only their roles give it and those powers are not
     *                      live.
     */
    public function forEveryone(Caller $caller): true|Refusal
    {
        foreach (self::NEEDED as $class) {
            $held = $this->permissions->holdsForEveryRecord($caller, $class->seenWith());
            if ($held !== true) {
                return $held;
            }
        }

        return true;
    }
}
