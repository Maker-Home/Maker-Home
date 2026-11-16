<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\AddressOnFile;
use App\Contracts\People\SignInAddresses;
use App\Enums\Imports\ImportLinkType;
use App\Enums\People\ContactPointType;
use App\Models\Imports\ImportLink;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Imports\ImportLinkColumns;

/**
 * Whether an email address is on file, and for whom (docs/design.md D224, MEM-4, MIG-4): the person who
 * signs in with it, by the sign-in address rule; where nobody does, each person the move brought from the
 * old system who signs in with no address yet and holds this one confirmed. A record whose address nobody
 * confirmed, as one a purchase made from what a buyer typed, is on file for nobody.
 */
final readonly class OnFileAddresses implements AddressOnFile
{
    /**
     * @param  SignInAddresses  $signInAddresses  Who signs in with an address.
     * @param  ImportLinkColumns  $links  Which links from an import source still lead to their records.
     */
    public function __construct(
        private SignInAddresses $signInAddresses,
        private ImportLinkColumns $links,
    ) {}

    /**
     * The records an address is on file for.
     *
     * @param  string  $email  The address typed.
     * @param  ?Person  $except  A person left out.
     * @return list<Person>
     */
    #[\Override]
    public function recordsOf(string $email, ?Person $except = null): array
    {
        $holder = $this->signInAddresses->holderOf($email, $except);

        return $holder !== null ? [$holder] : $this->broughtHolding($email, $except);
    }

    /**
     * The people the move brought, by a link from an import source that still leads to them and not
     * merged into another, who sign in with no address and hold this one confirmed, ignoring case, oldest
     * first.
     *
     * @param  string  $email  The address typed.
     * @param  ?Person  $except  A person left out.
     * @return list<Person>
     */
    private function broughtHolding(string $email, ?Person $except): array
    {
        $brought = $this->links->live(ImportLink::query())->where('type', ImportLinkType::Person->value)->whereNotNull('person_id')->select('person_id');
        $holding = ContactPoint::query()->where('type', ContactPointType::Email->value)->whereNotNull('confirmed_at')
            ->whereRaw('lower(value) = lower(?)', [$email])
            ->whereIn('person_id', $brought)
            ->whereNotIn('person_id', ContactPoint::query()->where('for_sign_in', true)->select('person_id'));
        if ($except !== null) {
            $holding->where('person_id', '<>', $except->id);
        }

        return array_values(Person::query()->whereIn('id', $holding->select('person_id'))->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }
}
