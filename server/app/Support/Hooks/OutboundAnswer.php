<?php

declare(strict_types=1);

namespace App\Support\Hooks;

/**
 * How an address answered a call out (docs/design.md SEC-65): the status it gave, or why there was none.
 */
final readonly class OutboundAnswer
{
    /**
     * @param  ?int  $status  The HTTP status; null when there was no answer.
     * @param  ?string  $failure  Why there was no answer, or why it was cut off, for the log: `noAnswer`, `error`,
     *                            `tooLarge`; null when the address answered whole.
     *
     * @throws \InvalidArgumentException When it has neither a status nor a failure.
     */
    public function __construct(
        public ?int $status,
        public ?string $failure = null,
    ) {
        if ($status === null && $failure === null) {
            throw new \InvalidArgumentException('An answer has a status, or says why it has none.');
        }
    }

    /**
     * Whether the address took it: a whole answer with a status in the 200s.
     */
    public function succeeded(): bool
    {
        return $this->failure === null && $this->status !== null && $this->status >= 200 && $this->status < 300;
    }
}
