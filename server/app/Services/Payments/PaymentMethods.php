<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Enums\Payments\PaymentsRemovalState;
use App\Jobs\Payments\CarryOutHandOver;
use App\Jobs\Payments\CarryOutMethodRemoval;
use App\Models\Integrations\PluginRecord;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\HandOverOrdered;
use App\Support\Payments\PaymentsQueue;
use App\Support\Payments\SavedMethodFollowUps;
use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The saved payment methods (PAY-3, PAY-9, PAY-46 to PAY-48, INT-13): the one method each
 * person's renewals are charged to, saved, replaced in one step, removed, and handed from one payment
 * company to another. A method is a payment company's token, kept encrypted under the keyring, with the hints the
 * payment company gave; it stays with the payment company that issued it, and several payment companies keep methods at once.
 *
 * Every write takes the person's lock for its transaction, so two saves at once leave one method. A
 * method that stops being the saved one has its removal at its payment company ordered in the same transaction,
 * and a worker carries it out on the queue of calls to a payment company ({@see MethodWorker}): no
 * transaction waits on a payment company. The transaction that makes a method the saved one tells
 * {@see SavedMethodFollowUps}, so what is overdue is retried at once. A method handed over between
 * companies is recorded first as waiting, and becomes the saved one only once the receiving company says
 * it holds the new token, which {@see MethodWorker} reads. The token is read only to be handed to its plugin, and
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
     * @param  ConnectionResolverInterface  $connections  The database the methods are in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Each person's lock.
     * @param  Keyring  $keyring  Keeps the tokens.
     * @param  PluginRegistry  $registry  The plugins.
     * @param  SavedMethodFollowUps  $followUps  Told of each method that becomes the saved one.
     * @param  Dispatcher  $jobs  Pushes the removals and the reads of handed-over methods.
     * @param  PaymentsQueue  $queue  The queue they go on.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private Keyring $keyring,
        private PluginRegistry $registry,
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
        return $this->savedForEach([$person])[$person->id] ?? null;
    }

    /**
     * The method each of some people's renewals are charged to now, read in one statement.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, PaymentMethod> By the person's row key; one with none is left out.
     */
    public function savedForEach(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $methods = [];
        foreach (PaymentMethod::query()->whereIn('person_id', array_values(array_unique(array_map(static fn (Person $person): int => $person->id, $people))))->whereNotNull('saved_at')->whereNull('ended_at')->get() as $method) {
            $methods[$method->person_id] = $method;
        }

        return $methods;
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
        return $key === null ? null : ($this->byKeys([$key])[$key] ?? null);
    }

    /**
     * Some methods by their row keys, as {@see byKey()} reads one, in one statement.
     *
     * @param  list<?int>  $keys  Their row keys; a null among them is passed over.
     * @return array<int, PaymentMethod> By row key; a key with no method is left out.
     */
    public function byKeys(array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys, static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        $methods = [];
        foreach (PaymentMethod::query()->whereKey($keys)->get() as $method) {
            $methods[$method->id] = $method;
        }

        return $methods;
    }

    /**
     * The plugin of the payment company that keeps a method, as installed; null for one not installed now.
     *
     * @param  PaymentMethod  $method  The method.
     */
    public function pluginOf(PaymentMethod $method): ?InstalledPlugin
    {
        return $this->installedPlugin($method->plugin_id);
    }

    /**
     * A plugin as installed, by its record's row key; null for one not installed now.
     *
     * @param  int  $pluginKey  The row key of its record.
     */
    public function installedPlugin(int $pluginKey): ?InstalledPlugin
    {
        return $this->installedPlugins([$pluginKey])[$pluginKey];
    }

    /**
     * Some plugins as installed, by their records' row keys, the records read in one statement.
     *
     * @param  list<int>  $pluginKeys  The row keys of their records.
     * @return array<int, ?InstalledPlugin> By each row key asked; null for one not installed now.
     */
    public function installedPlugins(array $pluginKeys): array
    {
        $publicIds = $this->pluginIdsOf($pluginKeys);
        $plugins = [];
        foreach (array_unique($pluginKeys) as $pluginKey) {
            $publicId = $publicIds[$pluginKey] ?? null;
            $plugins[$pluginKey] = $publicId === null ? null : $this->registry->find($publicId);
        }

        return $plugins;
    }

    /**
     * The public ids of some plugins, by their records' row keys, read in one statement.
     *
     * @param  list<int>  $pluginKeys  The row keys of their records.
     * @return array<int, string> By the record's row key; one not on file is left out.
     */
    public function pluginIdsOf(array $pluginKeys): array
    {
        if ($pluginKeys === []) {
            return [];
        }
        $ids = [];
        foreach (PluginRecord::query()->whereKey(array_values(array_unique($pluginKeys)))->get(['id', 'public_id']) as $record) {
            $ids[$record->id] = $record->public_id;
        }

        return $ids;
    }

    /**
     * The public id of a plugin, by its record's row key; null for none.
     *
     * @param  int  $pluginKey  The row key of its record.
     */
    public function pluginIdOf(int $pluginKey): ?string
    {
        return $this->pluginIdsOf([$pluginKey])[$pluginKey] ?? null;
    }

    /**
     * A plugin's record, by its row key, which a method or a charge always names.
     *
     * @param  int  $pluginKey  The row key of its record.
     *
     * @throws ModelNotFoundException When there is none, which a foreign key prevents.
     */
    public function pluginRecord(int $pluginKey): PluginRecord
    {
        return PluginRecord::query()->whereKey($pluginKey)->firstOrFail();
    }

    /**
     * The records of several plugins, read in one statement, by their row keys: for a page of methods,
     * each of which names one.
     *
     * @param  list<int>  $pluginKeys  The row keys of their records.
     * @return array<int, PluginRecord> Each record by its row key.
     */
    public function pluginRecords(array $pluginKeys): array
    {
        if ($pluginKeys === []) {
            return [];
        }
        $records = [];
        foreach (PluginRecord::query()->whereKey(array_values(array_unique($pluginKeys)))->get() as $record) {
            $records[$record->id] = $record;
        }

        return $records;
    }

    /**
     * The token of a method, as its plugin gave it, to hand back to that plugin and nothing else.
     *
     * @param  PaymentMethod  $method  The method.
     */
    public function tokenOf(PaymentMethod $method): string
    {
        return $this->keyring->decrypt(self::tokenPurpose(), $method->token);
    }

    /**
     * Save a method for a person who has none (PAY-9: saving where none is saved asks for no reauthentication). Its
     * plugin must be on and fit, since one that is off is handed nothing (INT-15); which plugin a customer or an
     * admin saves at is the payment settings' to say, and the caller asks them (PAY-4).
     *
     * @param  Person  $person  Whose it is.
     * @param  InstalledPlugin  $plugin  The plugin that gave it.
     * @param  SavedPaymentMethod  $saved  The token and its hints.
     * @return PaymentMethod|Refusal A refusal with code `methodAlreadySaved` for a person who has one,
     *                               which is replaced and never added to (PAY-46), or `pluginNotOffered`
     *                               for a plugin that is off or does not fit.
     */
    public function save(Person $person, InstalledPlugin $plugin, #[\SensitiveParameter] SavedPaymentMethod $saved): PaymentMethod|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $plugin, $saved): PaymentMethod|Refusal {
            $this->lock($person);
            $refusal = $this->refusalToSaveAt($plugin);
            if ($refusal !== null) {
                return $refusal;
            }
            if ($this->savedFor($person) !== null) {
                return new Refusal(RefusalCode::MethodAlreadySaved, 'A payment method is saved already. Replace it instead.', 'The person has a saved method; replace it, in one step (PAY-46).');
            }

            return $this->becomeSaved($this->write($person, $plugin, $saved, null, true));
        });
    }

    /**
     * Replace a person's saved method in one step (PAY-46, PAY-47): the new one is saved, the old one is
     * ended and its removal at its own payment company is ordered. With none saved it saves the new one.
     *
     * @param  Person  $person  Whose it is.
     * @param  InstalledPlugin  $plugin  The plugin that gave the new one, which may be another.
     * @param  SavedPaymentMethod  $saved  The new token and its hints.
     * @return PaymentMethod|Refusal A refusal with code `pluginNotOffered` for a plugin that is off or does not fit.
     */
    public function replace(Person $person, InstalledPlugin $plugin, #[\SensitiveParameter] SavedPaymentMethod $saved): PaymentMethod|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $plugin, $saved): PaymentMethod|Refusal {
            $this->lock($person);
            $refusal = $this->refusalToSaveAt($plugin);
            if ($refusal !== null) {
                return $refusal;
            }
            $old = $this->savedFor($person);
            if ($old !== null) {
                $this->end($old, PaymentsMethodEnd::Replaced);
                $this->orderRemoval($old);
            }

            return $this->becomeSaved($this->write($person, $plugin, $saved, null, true));
        });
    }

    /**
     * Remove a person's saved method: it is ended now and its removal at its payment company ordered (PAY-9). A
     * method that is not the saved one is left as it is.
     *
     * @param  PaymentMethod  $method  The method.
     */
    public function remove(PaymentMethod $method): void
    {
        $this->connections->connection()->transaction(function () use ($method): void {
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
     * Record methods another payment company handed over to this plugin's payment company (PAY-48): each pair names a
     * saved method by its old token and gives its new token here. Each method found is recorded as
     * waiting, and the read that proves the new token is at the payment company is pushed, which makes it the
     * saved one in place of the old. A pair is not recorded, and its place is answered as unmatched, where its
     * old token names no saved method at another payment company, where its old or its new token is given in
     * more than one pair of the call, or where its new token is kept at the receiving plugin already. A pair
     * already waiting with the same new token is not recorded twice; one waiting with another new token is
     * ended as corrected, and the pair given now waits in its place, so the answer never counts a pair that
     * is not recorded.
     *
     * @param  InstalledPlugin  $receiving  The plugin the methods were handed to.
     * @param  list<array{oldToken: string, newToken: string}>  $pairs  The old token and the new, by place.
     * @return HandOverOrdered|Refusal A refusal with code `pluginNotOffered` for a plugin that does
     *                                 not declare that it receives handed-over methods, or is off or
     *                                 does not fit.
     */
    public function orderHandOver(InstalledPlugin $receiving, #[\SensitiveParameter] array $pairs): HandOverOrdered|Refusal
    {
        if (! $receiving->can(PaymentAbility::ImportsSavedMethods)) {
            return new Refusal(RefusalCode::PluginNotOffered, "The {$receiving->name()} plugin cannot receive payment methods handed over from another payment company.", 'The plugin does not declare '.PaymentAbility::ImportsSavedMethods->value.' (PAY-48).');
        }
        $refusal = $this->refusalToSaveAt($receiving);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->connections->connection()->transaction(function () use ($receiving, $pairs): HandOverOrdered {
            $byToken = $this->liveElsewhereByToken($receiving);
            $keptHere = $this->keptByToken($receiving);
            $oldGiven = array_count_values(array_map(static fn (array $pair): string => $pair['oldToken'], $pairs));
            $newGiven = array_count_values(array_map(static fn (array $pair): string => $pair['newToken'], $pairs));
            $ordered = 0;
            $unmatched = [];
            foreach ($pairs as $place => $pair) {
                $old = $byToken[$pair['oldToken']] ?? null;
                if ($old === null || ! SavedPaymentMethod::isToken($pair['newToken']) || $oldGiven[$pair['oldToken']] > 1 || $newGiven[$pair['newToken']] > 1) {
                    $unmatched[] = $place;

                    continue;
                }
                $this->lockKey($old->person_id);
                $waiting = PaymentMethod::query()->where('handed_over_from_id', $old->id)->whereNull('saved_at')->whereNull('ended_at')->first();
                $kept = $keptHere[$pair['newToken']] ?? null;
                if ($kept !== null && $kept->id !== $waiting?->id) {
                    $unmatched[] = $place;

                    continue;
                }
                if ($kept === null) {
                    if ($waiting !== null) {
                        // Its token is not removed at the receiving company: a wrong token may be another person's card there.
                        $this->end($waiting, PaymentsMethodEnd::Corrected);
                    }
                    $person = Person::query()->whereKey($old->person_id)->firstOrFail();
                    $new = $this->write($person, $receiving, new SavedPaymentMethod($pair['newToken'], $old->type, $old->brand, $old->last_four, $old->expiry_month, $old->expiry_year), $old, false);
                    $this->jobs->dispatch((new CarryOutHandOver($new->public_id))->onQueue($this->queue->name));
                }
                $ordered++;
            }
            $this->log->info('Handed-over payment methods recorded', ['pluginId' => $receiving->id->value, 'ordered' => $ordered, 'unmatched' => count($unmatched)]);

            return new HandOverOrdered($ordered, $unmatched);
        });
    }

    /**
     * Make a waiting handed-over method the saved one in place of the one it was handed over from, with
     * the hints its new payment company gave; or give it up: where the old one has stopped being the saved one, its
     * removal at the receiving company is ordered too, if that company holds it, since its person saves it
     * no more (PAY-9); where the payment company does not hold it; and where what the payment company holds is another card,
     * by its type, last four digits or expiry, wherever both give one, whose token is then left at the
     * receiving company, being another person's card there. Called by the hand-over's worker, outside any
     * transaction.
     *
     * @param  PaymentMethod  $waiting  The method waiting.
     * @param  ?SavedPaymentMethod  $held  What the payment company holds under its token; null for nothing.
     */
    public function settleHandOver(PaymentMethod $waiting, #[\SensitiveParameter] ?SavedPaymentMethod $held): void
    {
        $this->connections->connection()->transaction(function () use ($waiting, $held): void {
            $this->lockKey($waiting->person_id);
            $fresh = PaymentMethod::query()->whereKey($waiting->id)->lockForUpdate()->firstOrFail();
            if ($fresh->saved_at !== null || $fresh->ended_at !== null) {
                return;
            }
            $old = $this->byKey($fresh->handed_over_from_id);
            if ($held === null || $old === null || ! $old->isLive()) {
                $this->end($fresh, PaymentsMethodEnd::NotHeld);
                if ($held !== null) {
                    $this->orderRemoval($fresh);
                }
                $this->log->warning('A handed-over payment method was given up', ['paymentMethodId' => $fresh->public_id, 'held' => $held !== null]);

                return;
            }
            if (! self::sameCard($old, $held)) {
                $this->end($fresh, PaymentsMethodEnd::NotMatched);
                $this->log->warning('A handed-over payment method was given up: the receiving company holds another card under its token', ['paymentMethodId' => $fresh->public_id, 'handedOverFrom' => $old->public_id]);

                return;
            }
            $this->end($old, PaymentsMethodEnd::HandedOver);
            $fresh->fill(['type' => $held->type, 'brand' => $held->brand, 'last_four' => $held->lastFour, 'expiry_month' => $held->expiryMonth, 'expiry_year' => $held->expiryYear]);
            $this->becomeSaved($fresh);
            $this->log->info('A handed-over payment method is the saved one', ['paymentMethodId' => $fresh->public_id, 'handedOverFrom' => $old->public_id]);
        });
    }

    /**
     * Take what a payment company reported it did to a method it keeps (PAY-20, INT-16): one it updated by
     * itself, such as an expired card it renewed, has the hints it gave now; one it removed is ended, and no
     * removal is ordered, since nothing is left there to remove. The token is matched among the methods the
     * plugin keeps, saved or waiting, and read for nothing else. A method ended already is left as it is.
     * Called in the incoming call's transaction.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose company reported it.
     * @param  string  $token  The method's token, as the report names it.
     * @param  ?SavedPaymentMethod  $now  The method as it now is, for one updated; null for one removed.
     * @return ?PaymentMethod The method as it now stands; null where the plugin keeps none with that token.
     */
    public function findChangedAtProvider(InstalledPlugin $plugin, #[\SensitiveParameter] string $token, #[\SensitiveParameter] ?SavedPaymentMethod $now): ?PaymentMethod
    {
        $method = $this->keptByToken($plugin)[$token] ?? null;
        if ($method === null) {
            return null;
        }

        return $this->connections->connection()->transaction(function () use ($method, $now): PaymentMethod {
            $this->lockKey($method->person_id);
            $fresh = PaymentMethod::query()->whereKey($method->id)->lockForUpdate()->firstOrFail();
            if ($fresh->ended_at !== null) {
                return $fresh;
            }
            if ($now === null) {
                $this->end($fresh, PaymentsMethodEnd::RemovedAtProvider);
                $this->log->info('A payment method was removed at its payment company', ['paymentMethodId' => $fresh->public_id]);

                return $fresh;
            }
            $fresh->fill(['type' => $now->type, 'brand' => $now->brand, 'last_four' => $now->lastFour, 'expiry_month' => $now->expiryMonth, 'expiry_year' => $now->expiryYear]);
            $fresh->save();
            $this->log->info('A payment method was updated at its payment company', ['paymentMethodId' => $fresh->public_id]);

            return $fresh;
        });
    }

    /**
     * How many saved methods a plugin's payment company keeps, for whether it may be switched off; a hand-over
     * still waiting there is counted by handOversWaitingAt() instead.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function keptAt(InstalledPlugin $plugin): int
    {
        return $plugin->recordId === null ? 0 : PaymentMethod::query()->where('plugin_id', $plugin->recordId)->whereNotNull('saved_at')->whereNull('ended_at')->count();
    }

    /**
     * How many methods handed over to a plugin's payment company wait there, neither saved nor ended: the
     * unsettled hand-overs, which the settling job pushes again, for whether it may be switched off.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function handOversWaitingAt(InstalledPlugin $plugin): int
    {
        return $plugin->recordId === null ? 0 : PaymentMethod::query()->where('plugin_id', $plugin->recordId)->whereNotNull('handed_over_from_id')->whereNull('saved_at')->whereNull('ended_at')->count();
    }

    /**
     * How many removals at a payment company still wait to be done.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function removalsWaitingAt(InstalledPlugin $plugin): int
    {
        if ($plugin->recordId === null) {
            return 0;
        }

        return MethodRemoval::query()->where('state', '!=', PaymentsRemovalState::Done->value)
            ->where(static fn (Builder $query): Builder => $query->where('plugin_id', $plugin->recordId)
                ->orWhereIn('payment_method_id', PaymentMethod::query()->where('plugin_id', $plugin->recordId)->select('id')))->count();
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
     * Order the removal of a method's token at its payment company, once, and push its worker. The caller is in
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
     * Order the removal at its payment company of a token it saved at a checkout that was refused here, so
     * never kept as a method (PAY-9): the removal names the plugin and the token, encrypted, and its worker
     * is pushed. The caller is in a transaction.
     *
     * @param  InstalledPlugin  $plugin  The plugin of the payment company that holds the token.
     * @param  SavedPaymentMethod  $saved  What the company saved, of which only the token is kept.
     *
     * @throws \LogicException When the plugin has no record, which one that saved a method always has.
     */
    public function orderRemovalOfToken(InstalledPlugin $plugin, #[\SensitiveParameter] SavedPaymentMethod $saved): void
    {
        if ($plugin->recordId === null) {
            throw new \LogicException('A token is removed through the plugin record that saved it.');
        }
        $removal = new MethodRemoval([
            'payment_method_id' => null,
            'plugin_id' => $plugin->recordId,
            'encrypted_token' => $this->keyring->encrypt(self::tokenPurpose(), $saved->token),
            'state' => PaymentsRemovalState::Ordered,
            'ordered_at' => $this->clock->now(),
        ]);
        $removal->save();
        $this->jobs->dispatch((new CarryOutMethodRemoval($removal->public_id))->onQueue($this->queue->name));
    }

    /**
     * The token a removal is to remove at its payment company: the saved method's, or the one it names.
     *
     * @param  MethodRemoval  $removal  The removal.
     *
     * @throws \LogicException When it names neither, which the database refuses.
     */
    public function tokenOfRemoval(MethodRemoval $removal): string
    {
        if ($removal->encrypted_token !== null) {
            return $this->keyring->decrypt(self::tokenPurpose(), $removal->encrypted_token);
        }
        $method = $this->byKey($removal->payment_method_id);
        if ($method === null) {
            throw new \LogicException('A removal names a saved method or a token.');
        }

        return $this->tokenOf($method);
    }

    /**
     * Write a method, saved or waiting, its token encrypted.
     *
     * @param  Person  $person  Whose it is.
     * @param  InstalledPlugin  $plugin  The plugin of the payment company that keeps it.
     * @param  SavedPaymentMethod  $saved  The token and its hints.
     * @param  ?PaymentMethod  $from  The method it was handed over from.
     * @param  bool  $savedNow  Whether it is the saved one at once.
     *
     * @throws \LogicException When the plugin has no record, which one in use always has.
     */
    private function write(Person $person, InstalledPlugin $plugin, #[\SensitiveParameter] SavedPaymentMethod $saved, ?PaymentMethod $from, bool $savedNow): PaymentMethod
    {
        if ($plugin->recordId === null) {
            throw new \LogicException('A plugin that keeps a method has a record.');
        }
        $method = new PaymentMethod([
            'person_id' => $person->id,
            'plugin_id' => $plugin->recordId,
            'token' => $this->keyring->encrypt(self::tokenPurpose(), $saved->token),
            'type' => $saved->type,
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
     * The refusal of saving at a plugin that is off or does not fit; null where it may.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function refusalToSaveAt(InstalledPlugin $plugin): ?Refusal
    {
        if ($plugin->fits() === true && $plugin->state === PluginState::InUse && $plugin->recordId !== null) {
            return null;
        }

        return new Refusal(RefusalCode::PluginNotOffered, "The {$plugin->name()} plugin saves no new payment method now.", "A plugin saves a new method only while it is on and fits; it is {$plugin->state->value} (INT-15).");
    }

    /**
     * Whether what a receiving company holds is the card a method was handed over from: the same type,
     * and the same last four digits, expiry month and expiry year wherever both give one.
     *
     * @param  PaymentMethod  $old  The method it was handed over from.
     * @param  SavedPaymentMethod  $held  What the receiving company holds.
     */
    private static function sameCard(PaymentMethod $old, #[\SensitiveParameter] SavedPaymentMethod $held): bool
    {
        $differs = static fn (string|int|null $was, string|int|null $is): bool => $was !== null && $is !== null && $was !== $is;

        return $old->type === $held->type
            && ! $differs($old->last_four, $held->lastFour)
            && ! $differs($old->expiry_month, $held->expiryMonth)
            && ! $differs($old->expiry_year, $held->expiryYear);
    }

    /**
     * The methods a plugin keeps, saved or waiting, by their token.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return array<string, PaymentMethod>
     */
    private function keptByToken(InstalledPlugin $plugin): array
    {
        $found = [];
        foreach (PaymentMethod::query()->whereNull('ended_at')->where('plugin_id', (int) $plugin->recordId)->orderBy('id')->lazyById() as $method) {
            $found[$this->tokenOf($method)] = $method;
        }

        return $found;
    }

    /**
     * The saved methods of plugins other than one, by their token.
     *
     * @param  InstalledPlugin  $receiving  The plugin they were handed to.
     * @return array<string, PaymentMethod>
     */
    private function liveElsewhereByToken(InstalledPlugin $receiving): array
    {
        $found = [];
        foreach (PaymentMethod::query()->whereNotNull('saved_at')->whereNull('ended_at')->where('plugin_id', '!=', (int) $receiving->recordId)->orderBy('id')->lazyById() as $method) {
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
        if (! $this->locks->acquireForTransaction(self::personLock($personKey), self::LOCK_WAIT_SECONDS)) {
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
