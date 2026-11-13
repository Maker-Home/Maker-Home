<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Capabilities\OutgoingMessage;

/**
 * What every {@see RecordingTransport} of one test carried, and the addresses the test makes them
 * refuse (docs/design.md INT-5): one per test, bound in the container, since the registry makes a
 * provider afresh for each hand-out.
 */
final class TransportOutbox
{
    /** @var list<array{provider: string, message: OutgoingMessage}> Every message carried, in order. */
    public array $carried = [];

    /** How many times a transport was handed a message, a repeat of one it carried included. */
    public int $attempts = 0;

    /** @var list<string> The addresses every transport refuses. */
    public array $refused = [];

    /**
     * The messages carried to an address or a place.
     *
     * @param  string  $where  The address or the place.
     * @return list<OutgoingMessage>
     */
    public function to(string $where): array
    {
        $found = [];
        foreach ($this->carried as $carried) {
            if (($carried['message']->to->address ?? $carried['message']->to->place) === $where) {
                $found[] = $carried['message'];
            }
        }

        return $found;
    }
}
