<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentProviderAbility;
use App\Enums\Integrations\ProviderWork;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Enums\Payments\PaymentsRemovalState;
use App\Jobs\Payments\CarryOutHandOver;
use App\Jobs\Payments\CarryOutMethodRemoval;
use App\Models\Integrations\ProviderRecord;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Integrations\InstalledProvider;
use App\Support\Payments\HandOverOrdered;
use App\Support\Payments\PaymentsQueue;
use App\Support\Payments\SavedMethodFollowUps;
use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The saved payment methods (docs/design.md PAY-3, PAY-9, PAY-46 to PAY-48, INT-13): the one method each
 * person's renewals are charged to, saved, replaced in one step, removed, and handed from one payment
 * company to another. A method is a provider's token, kept encrypted under the keyring, with the hints the
 * provider gave; it stays with the provider that gave it, and several providers keep methods at once.
 *
 * Every write takes the person's lock for its transaction, so two saves at once leave one method. A
 * method that stops being the saved one has its removal at its provider ordered in the same transaction,
 * and a worker carries it out on the queue of calls to a payment company ({@see MethodWorker}): no
 * transaction waits on a payment company. The transaction that makes a method the saved one tells
 * {@see SavedMethodFollowUps}, so what is overdue is retried at once. A method handed over between
 * companies is recorded first as waiting, and becomes the saved one only once the receiving company says
 * it holds the new token, which {@see MethodWorker} reads. The token is read only to be handed to its provider, and
 * never reaches a log line or a job's payload.
 */
final readonly class PaymentMethods
{
    /** The keyring's purpose for the tokens. */
    public const string TOKEN_PURPOSE = 'paymentMethodTokens';

    /** How long a write waits for another write of the same person's methods, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** The most pairs one hand-over records. */
    public const int MOST_HANDED_OVER = 500;

    /**
     * @param  ConnectionInterface  $database  The database the methods are in.
     * @param  NamedLock  $locks  Each person's lock.
     * @param  Keyring  $keyring  Keeps the tokens.
     * @param  ProviderRegistry  $registry  The providers.
     * @param  SavedMethodFollowUps  $followUps  Told of each method that becomes the saved one.
     * @param  Dispatcher  $jobs  Pushes the removals and the reads of handed-over methods.
     * @param  PaymentsQueue  $queue  The queue they go on.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private Keyring $keyring,
        private ProviderRegistry $registry,
        private SavedMethodFollowUps $followUps,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The keyring's purpose for the tokens.
     */
    public static function tokenPurpose(): KeyPurpose
    {
        return new KeyPurpose(self::TOKEN_PURPOSE, 1);
    }

    /**
     * The method a person's renewals are charged to now; null for none.
     *
     * @param  Person  $person  The person.
     */
    public function savedFor(Person $person): ?PaymentMethod
    {
        return PaymentMethod::query()->where('person_id', $person->id)->whereNotNull('saved_at')->whereNull('ended_at')->first();
    }

    /**
     * A method, by its public id; null for one not on file.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?PaymentMethod
    {
        return PaymentMethod::query()->where('public_id', $publicId)->first();
    }

    /**
     * A method by its row key; null for none.
     *
     * @param  ?int  $key  Its row key.
     */
    public function byKey(?int $key): ?PaymentMethod
    {
        return $key === null ? null : PaymentMethod::query()->whereKey($key)->first();
    }

    /**
     * The provider that keeps a method, as installed; null for one no longer installed.
     *
     * @param  PaymentMethod  $method  The method.
     */
    public function providerOf(PaymentMethod $method): ?InstalledProvider
    {
        return $this->installedProvider($method->provider_id);
    }

    /**
     * A provider as installed, by its record's row key; null for one no longer installed.
     *
     * @param  int  $providerKey  The row key of its record.
     */
    public function installedProvider(int $providerKey): ?InstalledProvider
    {
        $publicId = $this->providerIdOf($providerKey);

        return $publicId === null ? null : $this->registry->find($publicId);
    }

    /**
     * The public id of a provider, by its record's row key; null for none.
     *
     * @param  int  $providerKey  The row key of its record.
     */
    public function providerIdOf(int $providerKey): ?string
    {
        return ProviderRecord::query()->whereKey($providerKey)->first()?->public_id;
    }

    /**
     * A provider's record, by its row key, which a method or a charge always names.
     *
     * @param  int  $providerKey  The row key of its record.
     *
     * @throws ModelNotFoundException When there is none, which a foreign key prevents.
     */
    public function providerRecord(int $providerKey): ProviderRecord
    {
        return ProviderRecord::query()->whereKey($providerKey)->firstOrFail();
    }

    /**
     * The token of a method, as its provider gave it, to hand back to that provider and nothing else.
     *
     * @param  PaymentMethod  $method  The method.
     */
    public function tokenOf(PaymentMethod $method): string
    {
        return $this->keyring->decrypt(self::tokenPurpose(), $method->token);
    }

    /**
     * Save a method for a person who has none (PAY-9: saving where none is saved asks for no proof). Its
     * provider must take on new work, since a closing provider saves nothing new (INT-15).
     *
     * @param  Person  $person  Whose it is.
     * @param  InstalledProvider  $provider  The provider that gave it.
     * @param  PaymentSavedMethod  $saved  The token and its hints.
     * @return PaymentMethod|Refusal A refusal with code `methodAlreadySaved` for a person who has one,
     *                               which is replaced and never added to (PAY-46), or `providerNotOffered`
     *                               for a provider that takes on nothing new.
     */
    public function save(Person $person, InstalledProvider $provider, #[\SensitiveParameter] PaymentSavedMethod $saved): PaymentMethod|Refusal
    {
        return $this->database->transaction(function () use ($person, $provider, $saved): PaymentMethod|Refusal {
            $this->lock($person);
            $refusal = $this->refusalToSaveAt($provider);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($this->savedFor($person) !== null) {
                return new Refusal(RefusalCode::MethodAlreadySaved, 'A payment method is saved already. Replace it instead.', 'The person has a saved method; replace it, in one step (PAY-46).');
            }

            return $this->becomeSaved($this->write($person, $provider, $saved, null, true));
        });
    }

    /**
     * Replace a person's saved method in one step (PAY-46, PAY-47): the new one is saved, the old one is
     * ended and its removal at its own provider is ordered. With none saved it saves the new one.
     *
     * @param  Person  $person  Whose it is.
     * @param  InstalledProvider  $provider  The provider that gave the new one, which may be another.
     * @param  PaymentSavedMethod  $saved  The new token and its hints.
     * @return PaymentMethod|Refusal A refusal with code `providerNotOffered` for a provider that takes on nothing new.
     */
    public function replace(Person $person, InstalledProvider $provider, #[\SensitiveParameter] PaymentSavedMethod $saved): PaymentMethod|Refusal
    {
        return $this->database->transaction(function () use ($person, $provider, $saved): PaymentMethod|Refusal {
            $this->lock($person);
            $refusal = $this->refusalToSaveAt($provider);
            if ($refusal !== null) {
                return $refusal;
            }
            $old = $this->savedFor($person);
            if ($old !== null) {
                $this->end($old, PaymentsMethodEnd::Replaced);
                $this->orderRemoval($old);
            }

            return $this->becomeSaved($this->write($person, $provider, $saved, null, true));
        });
    }

    /**
     * Remove a person's saved method: it is ended now and its removal at its provider ordered (PAY-9). A
     * method no longer saved is left as it is.
     *
     * @param  PaymentMethod  $method  The method.
     */
    public function remove(PaymentMethod $method): void
    {
        $this->database->transaction(function () use ($method): void {
            $this->lockKey($method->person_id);
            $fresh = PaymentMethod::query()->whereKey($method->id)->lockForUpdate()->firstOrFail();
            if (! $fresh->isLive()) {
                return;
            }
            $this->end($fresh, PaymentsMethodEnd::Removed);
            $this->orderRemoval($fresh);
            $this->log->info('Saved payment method removed', ['paymentMethodId' => $fresh->public_id]);
        });
    }

    /**
     * Record methods another payment company handed over to this provider (PAY-48): each pair names a
     * saved method by its old token and gives its new token here. Each method found is recorded as
     * waiting, and the read that proves the new token is at the provider is pushed, which makes it the
     * saved one in place of the old. A pair whose old token names no saved method at another provider is
     * not recorded, and a pair already waiting is not recorded twice.
     *
     * @param  InstalledProvider  $receiving  The provider the methods were handed to.
     * @param  list<array{oldToken: string, newToken: string}>  $pairs  The old token and the new, by place.
     * @return HandOverOrdered|Refusal A refusal with code `providerNotOffered` for a provider that does
     *                                 not declare that it receives handed-over methods, or takes on
     *                                 nothing new.
     */
    public function orderHandOver(InstalledProvider $receiving, #[\SensitiveParameter] array $pairs): HandOverOrdered|Refusal
    {
        if (! $receiving->can(PaymentProviderAbility::ReceivesHandedOverMethods)) {
            return new Refusal(RefusalCode::ProviderNotOffered, "The {$receiving->name()} provider does not take methods handed over from another company.", 'The provider does not declare '.PaymentProviderAbility::ReceivesHandedOverMethods->value.' (PAY-48).');
        }
        $refusal = $this->refusalToSaveAt($receiving);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($receiving, $pairs): HandOverOrdered {
            $byToken = $this->liveElsewhereByToken($receiving);
            $ordered = 0;
            $unmatched = [];
            foreach ($pairs as $place => $pair) {
                $old = $byToken[$pair['oldToken']] ?? null;
                if ($old === null || ! PaymentSavedMethod::isToken($pair['newToken'])) {
                    $unmatched[] = $place;

                    continue;
                }
                $this->lockKey($old->person_id);
                $waiting = PaymentMethod::query()->where('handed_over_from_id', $old->id)->whereNull('saved_at')->whereNull('ended_at')->exists();
                if (! $waiting) {
                    $person = Person::query()->whereKey($old->person_id)->firstOrFail();
                    $new = $this->write($person, $receiving, new PaymentSavedMethod($pair['newToken'], $old->kind, $old->brand, $old->last_four, $old->expiry_month, $old->expiry_year), $old, false);
                    $this->jobs->dispatch((new CarryOutHandOver($new->public_id))->onQueue($this->queue->name));
                }
                $ordered++;
            }
            $this->log->info('Handed-over payment methods recorded', ['providerId' => $receiving->id->value, 'ordered' => $ordered, 'unmatched' => count($unmatched)]);

            return new HandOverOrdered($ordered, $unmatched);
        });
    }

    /**
     * Make a waiting handed-over method the saved one in place of the one it was handed over from, with
     * the hints its new provider gave; or give it up, where the old one is no longer the saved one or the
     * provider does not hold it. Called by the hand-over's worker, outside any transaction.
     *
     * @param  PaymentMethod  $waiting  The method waiting.
     * @param  ?PaymentSavedMethod  $held  What the provider holds under its token; null for nothing.
     */
    public function settleHandOver(PaymentMethod $waiting, #[\SensitiveParameter] ?PaymentSavedMethod $held): void
    {
        $this->database->transaction(function () use ($waiting, $held): void {
            $this->lockKey($waiting->person_id);
            $fresh = PaymentMethod::query()->whereKey($waiting->id)->lockForUpdate()->firstOrFail();
            if ($fresh->saved_at !== null || $fresh->ended_at !== null) {
                return;
            }
            $old = $this->byKey($fresh->handed_over_from_id);
            if ($held === null || $old === null || ! $old->isLive()) {
                $this->end($fresh, PaymentsMethodEnd::NotHeld);
                $this->log->warning('A handed-over payment method was given up', ['paymentMethodId' => $fresh->public_id, 'held' => $held !== null]);

                return;
            }
            $this->end($old, PaymentsMethodEnd::HandedOver);
            $fresh->fill(['kind' => $held->kind, 'brand' => $held->brand, 'last_four' => $held->lastFour, 'expiry_month' => $held->expiryMonth, 'expiry_year' => $held->expiryYear]);
            $this->becomeSaved($fresh);
            $this->log->info('A handed-over payment method is the saved one', ['paymentMethodId' => $fresh->public_id, 'handedOverFrom' => $old->public_id]);
        });
    }

    /**
     * How many methods a provider keeps that are saved or waiting, for whether it may be switched off.
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    public function keptAt(InstalledProvider $provider): int
    {
        return $provider->recordId === null ? 0 : PaymentMethod::query()->where('provider_id', $provider->recordId)->whereNull('ended_at')->count();
    }

    /**
     * How many removals at a provider are not yet done.
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    public function removalsWaitingAt(InstalledProvider $provider): int
    {
        if ($provider->recordId === null) {
            return 0;
        }

        return MethodRemoval::query()->where('state', '!=', PaymentsRemovalState::Done->value)
            ->whereIn('payment_method_id', PaymentMethod::query()->where('provider_id', $provider->recordId)->select('id'))->count();
    }

    /**
     * End a method for good, through the audit path; the caller holds the person's lock.
     *
     * @param  PaymentMethod  $method  The method.
     * @param  PaymentsMethodEnd  $why  Why.
     */
    public function end(PaymentMethod $method, PaymentsMethodEnd $why): void
    {
        $method->fill(['ended_at' => $this->clock->now(), 'end_reason' => $why]);
        $method->save();
    }

    /**
     * Order the removal of a method's token at its provider, once, and push its worker. The caller is in
     * the transaction that ended the method.
     *
     * @param  PaymentMethod  $method  The method, ended.
     */
    public function orderRemoval(PaymentMethod $method): void
    {
        if (MethodRemoval::query()->where('payment_method_id', $method->id)->exists()) {
            return;
        }
        $removal = new MethodRemoval(['payment_method_id' => $method->id, 'state' => PaymentsRemovalState::Ordered, 'ordered_at' => $this->clock->now()]);
        $removal->save();
        $this->jobs->dispatch((new CarryOutMethodRemoval($removal->public_id))->onQueue($this->queue->name));
    }

    /**
     * Write a method, saved or waiting, its token encrypted.
     *
     * @param  Person  $person  Whose it is.
     * @param  InstalledProvider  $provider  The provider that keeps it.
     * @param  PaymentSavedMethod  $saved  The token and its hints.
     * @param  ?PaymentMethod  $from  The method it was handed over from.
     * @param  bool  $savedNow  Whether it is the saved one at once.
     *
     * @throws \LogicException When the provider has no record, which one in use always has.
     */
    private function write(Person $person, InstalledProvider $provider, #[\SensitiveParameter] PaymentSavedMethod $saved, ?PaymentMethod $from, bool $savedNow): PaymentMethod
    {
        if ($provider->recordId === null) {
            throw new \LogicException('A provider that keeps a method has a record.');
        }
        $method = new PaymentMethod([
            'person_id' => $person->id,
            'provider_id' => $provider->recordId,
            'token' => $this->keyring->encrypt(self::tokenPurpose(), $saved->token),
            'kind' => $saved->kind,
            'brand' => $saved->brand,
            'last_four' => $saved->lastFour,
            'expiry_month' => $saved->expiryMonth,
            'expiry_year' => $saved->expiryYear,
            'handed_over_from_id' => $from?->id,
            'saved_at' => null,
            'ended_at' => null,
            'end_reason' => null,
        ]);
        if (! $savedNow) {
            $method->save();
        }

        return $method;
    }

    /**
     * Make a method the saved one, and tell the follow-ups.
     *
     * @param  PaymentMethod  $method  The method.
     */
    private function becomeSaved(PaymentMethod $method): PaymentMethod
    {
        $method->fill(['saved_at' => $this->clock->now()]);
        $method->save();
        $this->followUps->tell($method);
        $this->log->info('Payment method saved', ['paymentMethodId' => $method->public_id]);

        return $method;
    }

    /**
     * The refusal of saving at a provider that takes on nothing new; null where it may.
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    private function refusalToSaveAt(InstalledProvider $provider): ?Refusal
    {
        if ($provider->fits() === true && ProviderWork::New->allowedIn($provider->state) && $provider->recordId !== null) {
            return null;
        }

        return new Refusal(RefusalCode::ProviderNotOffered, "The {$provider->name()} provider saves no new payment method now.", "A provider saves a new method only while it fits and takes on new work; it is {$provider->state->value} (INT-15).");
    }

    /**
     * The saved methods at providers other than one, by their token.
     *
     * @param  InstalledProvider  $receiving  The provider they were handed to.
     * @return array<string, PaymentMethod>
     */
    private function liveElsewhereByToken(InstalledProvider $receiving): array
    {
        $found = [];
        foreach (PaymentMethod::query()->whereNotNull('saved_at')->whereNull('ended_at')->where('provider_id', '!=', (int) $receiving->recordId)->orderBy('id')->lazyById() as $method) {
            $found[$this->tokenOf($method)] = $method;
        }

        return $found;
    }

    /**
     * Take a person's lock for the transaction.
     *
     * @param  Person  $person  The person.
     */
    private function lock(Person $person): void
    {
        $this->lockKey($person->id);
    }

    /**
     * Take the lock of a person by row key for the transaction.
     *
     * @param  int  $personKey  The person's row key.
     *
     * @throws \RuntimeException When another write holds it too long.
     */
    private function lockKey(int $personKey): void
    {
        if (! $this->locks->takeForTransaction(self::personLock($personKey), self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of this person\'s payment methods took too long.');
        }
    }

    /**
     * The name of a person's lock over their methods and charges.
     *
     * @param  int  $personKey  The person's row key.
     */
    public static function personLock(int $personKey): string
    {
        return 'payments.person.'.$personKey;
    }
}
