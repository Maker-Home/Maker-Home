<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\People\SignInAddressOutcome;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * The press of the button in a purchase's confirmation that proves its address (docs/design.md EVT-4,
 * D214, SEC-32): once, for every registration of the same purchase. It marks the address proven on each;
 * confirms the email on the buyer's record; and then, where no record signs in with that address, makes it
 * the buyer's sign-in address, so that record is their account and they sign in with a link; or, where one
 * record signs in with it, merges the buyer's record into that one, keeping the record on file and its
 * sign-in. Where the merge is refused, as for two dates of birth that differ, both stand, and an admin
 * finds the pair among the people who look alike. It signs nobody in. A second press changes nothing.
 */
final readonly class RegistrationAddressConfirmations
{
    /**
     * @param  ConnectionInterface  $database  The transaction of the press.
     * @param  Registrations  $registrations  Marks the address proven.
     * @param  RegistrationReader  $reader  The registrations of the same purchase.
     * @param  PersonRecords  $people  The buyer's address, and confirming it.
     * @param  SignInAddresses  $signIn  Who signs in with the address, and giving it to the buyer.
     * @param  PersonMerger  $merger  Merges the buyer's record into the one on file.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Registrations $registrations,
        private RegistrationReader $reader,
        private PersonRecords $people,
        private SignInAddresses $signIn,
        private PersonMerger $merger,
        private LoggerInterface $log,
    ) {}

    /**
     * Press the button for a registration.
     *
     * @param  Registration  $registration  The registration the link was issued for.
     * @return bool Whether the press did anything: false for a second press, and for a registration no
     *              purchase made.
     */
    public function press(Registration $registration): bool
    {
        if ($registration->purchase_id === null) {
            return false;
        }
        $purchaseKey = $registration->purchase_id;

        return $this->database->transaction(function () use ($purchaseKey): bool {
            $marked = false;
            $all = $this->reader->ofPurchase($purchaseKey);
            foreach ($all as $one) {
                $marked = $this->registrations->markAddressConfirmed($one) || $marked;
            }
            if (! $marked) {
                return false;
            }
            $buyer = Person::query()->whereKey($all[0]->registered_by_person_id)->first();
            $address = $buyer === null ? null : $this->people->email($buyer)?->value;
            if ($buyer === null || $address === null) {
                return true;
            }
            $this->people->confirmEmail($buyer, $address);
            if ($this->signIn->of($buyer) !== null) {
                return true;
            }
            $holder = $this->signIn->holderOf($address, $buyer);
            if ($holder === null && $this->signIn->changeOwn($buyer, $address) === SignInAddressOutcome::Changed) {
                $this->log->info('A registration\'s address proven became its buyer\'s sign-in address', ['personId' => $buyer->public_id]);

                return true;
            }
            $holder ??= $this->signIn->holderOf($address, $buyer);
            if ($holder === null) {
                return true;
            }
            $merged = $this->merger->merge($holder, $buyer, $holder);
            if ($merged instanceof Refusal) {
                $this->log->info('A registration\'s buyer was not merged into the record that signs in with its address; both stand', ['personId' => $buyer->public_id, 'code' => $merged->code->value]);
            } else {
                $this->log->info('A registration\'s buyer was merged into the record that signs in with its address', ['personId' => $merged->public_id]);
            }

            return true;
        });
    }
}
