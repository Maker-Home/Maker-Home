<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SignInPages\RecoveryStamps;
use App\Models\People\SignInAddressChange;
use App\Models\SignInPages\Password;

/**
 * The recovery stamp of an address read from the records (docs/design.md SEC-20, SEC-29, R240): the
 * moment the password of the person who signs in with it was last set, and the id of their latest change
 * of sign-in address. The same reads are made for an address on file and one that is not.
 */
final readonly class StoredRecoveryStamps implements RecoveryStamps
{
    /**
     * @param  SignInAccounts  $accounts  Who the address names.
     */
    public function __construct(private SignInAccounts $accounts) {}

    /**
     * The stamp for an address.
     *
     * @param  string  $address  The address typed, or the person's sign-in address.
     */
    #[\Override]
    public function stampFor(string $address): string
    {
        $personKey = $this->accounts->byAddress($address)->id ?? 0;
        $setAt = Password::query()->where('person_id', $personKey)->value('updated_at');
        $change = SignInAddressChange::query()->where('person_id', $personKey)->orderByDesc('created_at')->orderByDesc('id')->value('public_id');
        if ($personKey === 0) {
            return '';
        }

        return 'password:'.($setAt instanceof \DateTimeInterface ? $setAt->format('U.u') : '').'|change:'.(is_string($change) ? $change : '');
    }
}
