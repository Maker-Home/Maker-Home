<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\SignInPages\LinkType;
use App\Models\SignInPages\SignInLink;
use App\Support\Audit\RecordGone;
use App\Support\SignInPages\NothingDone;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * An address for messages, confirmed by the link sent to it (docs/design.md SEC-14, NTF-7, R80, R242):
 * the press uses the link up and confirms the address in one transaction, in any browser, signed in or
 * not, since the link shows only that its owner receives there. An address changed since the link was
 * sent is not confirmed, and the link stays as it was. An address another person signs in with is
 * confirmed for nobody, and the press is answered as any other, so nobody learns who else is on file.
 */
final readonly class MessageAddressConfirmations
{
    /**
     * @param  ConnectionResolverInterface  $connections  The one transaction. Its default connection is asked at each call.
     * @param  SignInLinks  $links  Uses the link up.
     * @param  SignInAccounts  $accounts  The person it names, while they may sign in.
     * @param  PersonRepository  $people  Confirms the address.
     * @param  SignInAddressRepository  $signInAddresses  Whether another person signs in with the address.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private PersonRepository $people,
        private SignInAddressRepository $signInAddresses,
    ) {}

    /**
     * Confirm the address a link for messages names, using the link up.
     *
     * @param  SignInLink  $link  A link of the type {@see LinkType::MessageAddress}, still usable.
     * @param  ?Session  $pressedIn  The browser's session of the press.
     * @return bool True once confirmed, which an address another person signs in with is too; false when
     *              the link no longer works, is of another type, its person may no longer sign in, or the
     *              address changed since it was sent, so nothing changed.
     */
    public function confirm(SignInLink $link, ?Session $pressedIn): bool
    {
        $person = $link->type === LinkType::MessageAddress ? $this->accounts->byKey($link->person_id) : null;
        $address = $link->new_address;
        if ($person === null || $address === null) {
            return false;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($link, $pressedIn, $person, $address): bool {
                if (! $this->links->claim($link, $pressedIn)) {
                    return false;
                }
                if ($this->signInAddresses->isSignInAddressTaken($address, $person)) {
                    return true;
                }
                if (! $this->people->confirmEmail($person, $address)) {
                    throw new NothingDone;
                }

                return true;
            });
        } catch (NothingDone|RecordGone) {
            return false;
        }
    }
}
