<?php

declare(strict_types=1);

namespace App\Support\Integrations;

/**
 * How a service of the system's own answered a call (docs/design.md SEC-65): the status and the body of a
 * whole answer, or why there was none.
 */
final readonly class OwnServiceResponse
{
    /**
     * @param  ?int  $status  The HTTP status; null when there was no answer.
     * @param  ?string  $failure  Why there was no whole answer, for the log: `noAnswer`, `tooLarge`; null
     *                            when the service answered whole.
     * @param  string  $body  The body of a whole answer; empty when there was none.
     *
     * @throws \InvalidArgumentException When it has neither a status nor a failure.
     */
    public function __construct(
        public ?int $status,
        public ?string $failure = null,
        public string $body = '',
    ) {
        if ($status === null && $failure === null) {
            throw new \InvalidArgumentException('An answer has a status, or says why it has none.');
        }
    }

    /**
     * Whether the service answered whole with a status in the 200s.
     */
    public function succeeded(): bool
    {
        return $this->failure === null && $this->status !== null && $this->status >= 200 && $this->status < 300;
    }
}
