<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What an operation's controller returned, on its way to becoming a response. Laravel turns a
 * controller's return value into a response right after the controller runs, inside every step of the
 * layer; this hands that moment to the {@see ResponseWriter}.
 */
final readonly class OperationResult implements Responsable
{
    /**
     * @param  object|array<mixed>|scalar|null  $result  What the controller returned: a resource, null, a refusal, or a response it made itself; anything else is a mistake.
     * @param  ResponseWriter  $writer  Writes it.
     */
    public function __construct(
        private mixed $result,
        private ResponseWriter $writer,
    ) {}

    /**
     * The response.
     *
     * @param  Request  $request  The request.
     */
    #[\Override]
    public function toResponse(mixed $request): Response
    {
        return $this->writer->write($this->result, $request);
    }
}
