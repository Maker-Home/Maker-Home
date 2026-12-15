<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\NamedLock;
use App\Contracts\People\AddressOnFile;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\People\SignInAddressResult;
use App\Enums\Sessions\RegistrationAccountOutcome;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPurchase;
use App\Services\Purchases\Purchases;
use App\Support\Registrations\AddressConfirmed;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The press of the button that proves the address a registration's confirmation went to (docs/design.md
 * EVT-4, EVT-34, D214, SEC-32). For a registration an admin made, which no purchase made, it marks that
 * registration's address proven, once, and moves nothing: the person is on record already, so it answers
 * `notLinked`. For a purchase's confirmation it does so once, for every registration of the same purchase, in one transaction under the lock of
 * the buyer's address as a sign-in address. It proves the address and moves the registrations to the one
 * record on file, and writes nothing typed into that record: what was typed, the children typed, every
 * signature and the payment stay on the record the purchase made, and only an admin's merge joins the two.
 *
 * Where the buyer's address is no longer the one the purchase was made with, nothing is marked. Otherwise
 * each registration is marked proven, and the one decider of whether the address is on file
 * ({@see AddressOnFile}) is asked, leaving the buyer out: for nobody, the address is confirmed and becomes
 * the buyer's sign-in address; for one record, that record registered each registration now, takes the
 * buyer's own seat where it holds none at the session, and the registrations' links go to it; for more,
 * nothing moves. What it came to is kept on the purchase's session row, and a later press answers it and
 * does nothing. It signs nobody in.
 */
final readonly class RegistrationAddressConfirmations
{
    /** How long the press waits for another change of the same address, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of the press. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The lock of the address.
     * @param  Registrations  $registrations  Marks the address proven, and moves a registration.
     * @param  RegistrationReader  $reader  The registrations of the same purchase, and who holds one at the session.
     * @param  Purchases  $purchases  Whether the purchase was made with the buyer's address.
     * @param  PersonRepository  $people  The buyer's address, and confirming it.
     * @param  SignInAddressRepository  $signIn  Giving the address to the buyer.
     * @param  AddressOnFile  $onFile  Whom the address is on file for.
     * @param  SinglePurposeLinkRepository  $links  Moves the registrations' links.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private Registrations $registrations,
        private RegistrationReader $reader,
        private Purchases $purchases,
        private PersonRepository $people,
        private SignInAddressRepository $signIn,
        private AddressOnFile $onFile,
        private SinglePurposeLinkRepository $links,
        private LoggerInterface $log,
    ) {}

    /**
     * Press the button for a registration.
     *
     * @param  Registration  $registration  The registration the link was issued for.
     *
     * @throws \RuntimeException When another change of the address holds its lock past the wait.
     */
    public function press(Registration $registration): AddressConfirmed
    {
        if ($registration->purchase_id === null) {
            return $this->connections->connection()->transaction(function () use ($registration): AddressConfirmed {
                $this->registrations->markAddressConfirmed($registration);

                return new AddressConfirmed($this->reader->byKey($registration->id)?->address_confirmed_at, RegistrationAccountOutcome::NotLinked);
            });
        }
        $purchase = Purchase::query()->whereKey($registration->purchase_id)->first();
        $sessionPurchase = $purchase === null ? null : SessionPurchase::query()->where('purchase_id', $purchase->id)->first();
        if ($purchase === null || $sessionPurchase === null) {
            return new AddressConfirmed($registration->address_confirmed_at, RegistrationAccountOutcome::NotLinked);
        }

        return $this->connections->connection()->transaction(function () use ($purchase, $sessionPurchase): AddressConfirmed {
            $buyer = $purchase->buyer_person_id === null ? null : Person::query()->whereKey($purchase->buyer_person_id)->first();
            $email = $buyer === null ? null : $this->people->getEmail($buyer)?->value;
            if ($email !== null && ! $this->locks->acquireForTransaction(SignInAddressRepository::LOCK_PREFIX.mb_strtolower($email), self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
                throw new \RuntimeException('Another change of this address did not finish in time.');
            }
            $stored = SessionPurchase::query()->whereKey($sessionPurchase->id)->lockForUpdate()->firstOrFail();
            $all = $this->reader->ofPurchase($purchase->id);
            if ($stored->address_outcome !== null) {
                return new AddressConfirmed(self::firstConfirmed($all), $stored->address_outcome);
            }
            if ($buyer === null || $email === null || ! $this->purchases->holdsEmail($purchase, $email)) {
                $this->log->info('A purchase\'s address was not confirmed: the buyer\'s address is no longer the one it was made with', ['purchaseId' => $purchase->public_id]);

                return $this->kept($stored, $all, RegistrationAccountOutcome::NotLinked);
            }
            foreach ($all as $one) {
                $this->registrations->markAddressConfirmed($one);
            }
            $all = $this->reader->ofPurchase($purchase->id);
            $records = $this->onFile->listByEmail($email, $buyer);
            $outcome = match (count($records)) {
                0 => $this->given($buyer, $email),
                1 => $this->linked($buyer, $records[0], $all),
                default => RegistrationAccountOutcome::NotLinked,
            };
            $this->log->info('A purchase\'s address was confirmed', ['purchaseId' => $purchase->public_id, 'account' => $outcome->value]);

            return $this->kept($stored, $all, $outcome);
        });
    }

    /**
     * Nobody is on file: the buyer's email is confirmed and becomes their sign-in address.
     *
     * @param  Person  $buyer  The record the purchase made.
     * @param  string  $email  Its address.
     */
    private function given(Person $buyer, string $email): RegistrationAccountOutcome
    {
        $this->people->confirmEmail($buyer, $email);
        $given = $this->signIn->changeOwnAddress($buyer, $email);

        return in_array($given, [SignInAddressResult::Changed, SignInAddressResult::Unchanged], true) ? RegistrationAccountOutcome::Created : RegistrationAccountOutcome::NotLinked;
    }

    /**
     * One record is on file: it registered each registration now, takes the buyer's own seat where it holds
     * none at the session, and each registration's links go to it. The buyer's email is not confirmed.
     *
     * @param  Person  $buyer  The record the purchase made.
     * @param  Person  $onFile  The record on file.
     * @param  list<Registration>  $all  The purchase's registrations.
     */
    private function linked(Person $buyer, Person $onFile, array $all): RegistrationAccountOutcome
    {
        foreach ($all as $one) {
            $seatsThem = $one->person_id === $buyer->id && $this->reader->liveOfPeople($one->session_id, [$onFile->id]) === [];
            $this->registrations->moveToRecordOnFile($one, $onFile, $seatsThem);
            foreach ([SinglePurposeLinkType::ManageRegistration, SinglePurposeLinkType::ConfirmRegistrationAddress] as $type) {
                $this->links->moveToPerson($type, $one->public_id, $onFile);
            }
        }

        return RegistrationAccountOutcome::Linked;
    }

    /**
     * Keep what the press came to, and answer it.
     *
     * @param  SessionPurchase  $stored  The purchase's session row, locked.
     * @param  list<Registration>  $all  The purchase's registrations, as they stand.
     * @param  RegistrationAccountOutcome  $outcome  What it came to.
     */
    private function kept(SessionPurchase $stored, array $all, RegistrationAccountOutcome $outcome): AddressConfirmed
    {
        $stored->address_outcome = $outcome;
        $stored->save();

        return new AddressConfirmed(self::firstConfirmed($all), $outcome);
    }

    /**
     * When the address was first proven on any of the registrations; null where on none.
     *
     * @param  list<Registration>  $all  The registrations.
     */
    private static function firstConfirmed(array $all): ?\DateTimeInterface
    {
        $moments = array_values(array_filter(array_map(static fn (Registration $one): ?\DateTimeInterface => $one->address_confirmed_at, $all)));

        return $moments === [] ? null : min($moments);
    }
}
