<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * An action that waits for a fresh proof (docs/design.md SEC-59): the form a person sent, kept in the
 * frontend's session store while they give the proof on the server's sign-in pages, so it can be sent
 * again once they come back. It holds what the person typed and nothing the API answered, and it is
 * never written into a page: a typed secret stays on the frontend's own server.
 */
final readonly class PendingProof
{
    /**
     * @param  string  $operationId  The operation the proof was asked for.
     * @param  string  $method  The form's method: POST, PATCH or DELETE.
     * @param  string  $path  The frontend's path the form was sent to.
     * @param  array<array-key, mixed>  $input  The form's fields as sent, without the forgery secret and the method.
     * @param  string  $proofAddress  The server's proof page the API named, where the person gives the proof.
     * @param  ?int  $expiresAt  When the API stops holding the request for the proof open, as a Unix time;
     *                           null when it named no end.
     * @param  ?string  $from  The frontend's page the form was sent from, its path and query, which a refusal
     *                         of the second sending goes back to; null when the browser did not say.
     */
    public function __construct(
        public string $operationId,
        public string $method,
        public string $path,
        public array $input,
        public string $proofAddress,
        public ?int $expiresAt = null,
        public ?string $from = null,
    ) {}

    /**
     * The pending proof as the session store keeps it.
     *
     * @return array{operationId: string, method: string, path: string, input: array<array-key, mixed>, proofAddress: string, expiresAt: ?int, from: ?string}
     */
    public function toArray(): array
    {
        return ['operationId' => $this->operationId, 'method' => $this->method, 'path' => $this->path, 'input' => $this->input, 'proofAddress' => $this->proofAddress, 'expiresAt' => $this->expiresAt, 'from' => $this->from];
    }

    /**
     * Whether the API has stopped holding the request for the proof open.
     *
     * @param  int  $now  The moment, as a Unix time.
     */
    public function hasRunOut(int $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }

    /**
     * Read one back from the session store.
     *
     * @param  array<array-key, mixed>  $stored  What the store held.
     * @return ?self Null for anything that is not one.
     */
    public static function fromStored(array $stored): ?self
    {
        $operationId = $stored['operationId'] ?? null;
        $method = $stored['method'] ?? null;
        $path = $stored['path'] ?? null;
        $input = $stored['input'] ?? null;
        $proofAddress = $stored['proofAddress'] ?? null;
        $expiresAt = $stored['expiresAt'] ?? null;
        $from = $stored['from'] ?? null;
        if (! is_string($operationId) || ! is_string($method) || ! is_string($path) || ! is_array($input) || ! is_string($proofAddress)
            || ! ($expiresAt === null || is_int($expiresAt)) || ! self::isLocalPath($path) || ! ($from === null || (is_string($from) && self::isLocalPath($from)))) {
            return null;
        }

        return new self($operationId, $method, $path, $input, $proofAddress, $expiresAt, $from);
    }

    /**
     * Whether an address is a path on the frontend's own host, and not one that leads to another.
     *
     * @param  string  $address  The address.
     */
    private static function isLocalPath(string $address): bool
    {
        return str_starts_with($address, '/') && ! str_starts_with($address, '//');
    }
}
