<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\AddressOnFile;
use App\Enums\Imports\ImportLinkType;
use App\Enums\People\ContactPointType;
use App\Models\Imports\ImportLink;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Imports\ImportLinkColumns;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * Whether an email address is on file, and for whom (docs/design.md D224, MEM-4, MIG-4): the person who
 * signs in with it, by the sign-in address rule; where nobody does, each person the move brought from the
 * old system who signs in with no address yet and holds this one confirmed. A record whose address nobody
 * confirmed, as one a purchase made from what a buyer typed, is on file for nobody.
 */
final readonly class OnFileAddresses implements AddressOnFile
{
    /**
     * @param  ImportLinkColumns  $links  Which links from an import source still lead to their records.
     */
    public function __construct(
        private ImportLinkColumns $links,
    ) {}

    /**
     * The records an address is on file for, read in one statement whatever is on file, so how long the
     * answer takes tells nothing of whom it finds (SEC-16, D214).
     *
     * @param  string  $email  The address typed.
     * @param  ?Person  $except  A person left out.
     * @return list<Person>
     */
    #[\Override]
    public function listByEmail(string $email, ?Person $except = null): array
    {
        $signingIn = ContactPoint::query()->where('for_sign_in', true)->whereRaw('lower(value) = lower(?)', [$email]);
        if ($except !== null) {
            $signingIn->where('person_id', '<>', $except->id);
        }
        $brought = $this->broughtHolding($email, $except);

        return array_values(Person::query()
            ->where(static function (EloquentBuilder $records) use ($signingIn, $brought): void {
                $records->whereIn('id', $signingIn->clone()->select('person_id'))
                    ->orWhere(static function (EloquentBuilder $broughtRecords) use ($signingIn, $brought): void {
                        $broughtRecords->whereNotExists($signingIn->clone()->select('id')->toBase())
                            ->whereIn('id', $brought)->whereNull('merged_into_person_id');
                    });
            })
            ->orderBy('id')->get()->all());
    }

    /**
     * Who the move brought, by a link from an import source that still leads to them, who sign in with no
     * address and hold this one confirmed, ignoring case: the keys of their people, as a query to read
     * them by. They are the records an address is on file for where nobody signs in with it.
     *
     * @param  string  $email  The address typed.
     * @param  ?Person  $except  A person left out.
     * @return EloquentBuilder<ContactPoint>
     */
    private function broughtHolding(string $email, ?Person $except): EloquentBuilder
    {
        $brought = $this->links->live(ImportLink::query())->where('type', ImportLinkType::Person->value)->whereNotNull('person_id')->select('person_id');
        $holding = ContactPoint::query()->where('type', ContactPointType::Email->value)->whereNotNull('confirmed_at')
            ->whereRaw('lower(value) = lower(?)', [$email])
            ->whereIn('person_id', $brought)
            ->whereNotIn('person_id', ContactPoint::query()->where('for_sign_in', true)->select('person_id'));
        if ($except !== null) {
            $holding->where('person_id', '<>', $except->id);
        }

        return $holding->select('person_id');
    }
}
