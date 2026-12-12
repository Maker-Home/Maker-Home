<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\SuppressionList;
use App\Enums\People\SuppressionReason;
use App\Models\Notifications\Message;
use App\Models\Notifications\SuppressedAddress;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Expression;

/**
 * The do-not-send list (docs/design.md MSG-6, R79): one row an address, ignoring case, holding the first
 * reason it was listed for. Only a delivery report puts an address on it, and only a used link of the
 * sign-in pages, or a code typed back that was texted to a number, takes it off; both write through the
 * audit path.
 */
final readonly class SuppressionListService implements SuppressionList
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a listing is written in. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Why an address is on the list; null when it is not.
     *
     * @param  string  $address  The address.
     */
    #[\Override]
    public function getReason(string $address): ?SuppressionReason
    {
        return SuppressedAddress::query()->whereRaw('lower(address) = lower(?)', [$address])->first()?->reason;
    }

    /**
     * Why each of some addresses is on the list, by the address in lower case.
     *
     * @param  list<string>  $addresses  The addresses.
     * @return array<string, SuppressionReason>
     */
    #[\Override]
    public function getReasons(array $addresses): array
    {
        $lower = array_values(array_unique(array_map(mb_strtolower(...), $addresses)));
        if ($lower === []) {
            return [];
        }
        $reasons = [];
        foreach (SuppressedAddress::query()->whereIn(new Expression('lower(address)'), $lower)->orderBy('id')->get() as $listed) {
            $reasons[mb_strtolower($listed->address)] ??= $listed->reason;
        }

        return $reasons;
    }

    /**
     * Which of some addresses are on the list, in lower case.
     *
     * @param  list<string>  $addresses  The addresses.
     * @return list<string>
     */
    #[\Override]
    public function listSuppressed(array $addresses): array
    {
        $lower = array_values(array_unique(array_map(mb_strtolower(...), $addresses)));
        if ($lower === []) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (mixed $address): string => mb_strtolower((string) $address),
            SuppressedAddress::query()->whereIn(new Expression('lower(address)'), $lower)->pluck('address')->all(),
        )));
    }

    /**
     * Put an address on the list, unless it is on it already. Inside the caller's transaction, with
     * somebody known to be acting.
     *
     * @param  string  $address  The address.
     * @param  SuppressionReason  $reason  Why.
     * @param  ?Message  $message  The message the report was about.
     * @return bool Whether it was added now.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function add(string $address, SuppressionReason $reason, ?Message $message): bool
    {
        if ($this->connections->connection()->transactionLevel() < 1) {
            throw new \LogicException('An address is put on the do-not-send list inside the transaction of the report that put it there.');
        }
        if ($this->getReason($address) !== null) {
            return false;
        }
        (new SuppressedAddress(['address' => $address, 'reason' => $reason, 'message_id' => $message?->id]))->save();

        return true;
    }

    /**
     * Take an address off the list, because a link the sign-in pages sent to it was used.
     *
     * @param  string  $address  The address.
     *
     * @throws \LogicException When no transaction is open.
     */
    #[\Override]
    public function clearForUsedLink(string $address): bool
    {
        if ($this->connections->connection()->transactionLevel() < 1) {
            throw new \LogicException('An address is taken off the do-not-send list inside the transaction that uses the link.');
        }

        return $this->lift($address);
    }

    /**
     * Take a phone number off the list, because the code texted to it was typed back.
     *
     * @param  string  $number  The number, in full form.
     *
     * @throws \LogicException When no transaction is open.
     */
    #[\Override]
    public function clearForConfirmedNumber(string $number): bool
    {
        if ($this->connections->connection()->transactionLevel() < 1) {
            throw new \LogicException('A number is taken off the do-not-send list inside the transaction that confirms it.');
        }

        return $this->lift($number);
    }

    /**
     * Remove the row of an address, ignoring case, under a lock.
     *
     * @param  string  $address  The address.
     * @return bool Whether it was on the list.
     */
    private function lift(string $address): bool
    {
        $listed = SuppressedAddress::query()->whereRaw('lower(address) = lower(?)', [$address])->lockForUpdate()->first();
        $listed?->delete();

        return $listed !== null;
    }
}
