<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\DoNotSend;
use App\Enums\People\NotWorkingReason;
use App\Models\Notifications\DoNotSendAddress;
use App\Models\Notifications\Message;
use Illuminate\Database\ConnectionInterface;

/**
 * The do-not-send list (docs/design.md MSG-6): one row an address, ignoring case, holding the first
 * reason it was listed for. Only a delivery report puts an address on it.
 */
final readonly class DoNotSendList implements DoNotSend
{
    /**
     * @param  ConnectionInterface  $database  The transaction a listing is written in.
     */
    public function __construct(private ConnectionInterface $database) {}

    /**
     * Why an address is on the list; null when it is not.
     *
     * @param  string  $address  The address.
     */
    #[\Override]
    public function reasonFor(string $address): ?NotWorkingReason
    {
        return DoNotSendAddress::query()->whereRaw('lower(address) = lower(?)', [$address])->first()?->reason;
    }

    /**
     * Put an address on the list, unless it is on it already. Inside the caller's transaction, with
     * somebody known to be acting.
     *
     * @param  string  $address  The address.
     * @param  NotWorkingReason  $reason  Why.
     * @param  ?Message  $message  The message the report was about.
     * @return bool Whether it was added now.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function add(string $address, NotWorkingReason $reason, ?Message $message): bool
    {
        if ($this->database->transactionLevel() < 1) {
            throw new \LogicException('An address is put on the do-not-send list inside the transaction of the report that put it there.');
        }
        if ($this->reasonFor($address) !== null) {
            return false;
        }
        (new DoNotSendAddress(['address' => $address, 'reason' => $reason, 'message_id' => $message?->id]))->save();

        return true;
    }
}
