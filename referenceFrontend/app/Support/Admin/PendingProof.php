<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * A form or a page that waits while the person is on the server's sign-in pages (docs/design.md SEC-59,
 * SEC-21): for a fresh proof, or for the second factor again. It is kept in the frontend's session store
 * so it can be sent or opened again once they come back. It holds what the person typed and nothing the
 * API answered, and it is never written into a page: a typed secret stays on the frontend's own server.
 * It names the person who sent it, and is offered to nobody else (SEC-19). It carries the trips the same
 * form or page already made before this one, so a call refused again for one of them is shown refused and
 * never sent round again, while the other kind is still sent round once (R127).
 */
final readonly class PendingProof
{
    /**
     * @param  string  $operationId  The operation that was refused, as the contract names it.
     * @param  string  $method  The form's method (POST, PATCH, PUT or DELETE), or GET for a page.
     * @param  string  $path  The frontend's path the form was sent to, or the page's.
     * @param  array<array-key, mixed>  $input  The form's fields as sent, without the forgery secret and the
     *                                          method; a page's query.
     * @param  string  $proofAddress  The server's page where the person gives the proof or the second factor.
     * @param  ?int  $expiresAt  When it stops waiting, as a Unix time: when the API stops holding the
     *                           request for the proof open, or a while after the second factor was asked;
     *                           null when nothing named an end.
     * @param  ?string  $from  The frontend's page the form was sent from, its path and query, which a refusal
     *                         of the second sending goes back to; null when the browser did not say.
     * @param  array<string, string>  $pathParameters  The operation's path parameters, by name, which name
     *                                                 the record a fresh proof is for.
     * @param  ?string  $personId  Who sent it, as the API named the token's person; null when that was
     *                             not read, and then it is offered to nobody.
     * @param  ProofKind  $kind  What it waits for.
     * @param  list<ProofKind>  $madeBefore  The trips the same form or page already made before this one.
     */
    public function __construct(
        public string $operationId,
        public string $method,
        public string $path,
        public array $input,
        public string $proofAddress,
        public ?int $expiresAt = null,
        public ?string $from = null,
        public array $pathParameters = [],
        public ?string $personId = null,
        public ProofKind $kind = ProofKind::FreshProof,
        public array $madeBefore = [],
    ) {}

    /**
     * The trips it will have made once the person comes back: those before it, and its own.
     *
     * @return list<ProofKind>
     */
    public function tripsMade(): array
    {
        return in_array($this->kind, $this->madeBefore, true) ? $this->madeBefore : [...$this->madeBefore, $this->kind];
    }

    /**
     * The pending proof as the session store keeps it.
     *
     * @return array{operationId: string, method: string, path: string, input: array<array-key, mixed>, proofAddress: string, expiresAt: ?int, from: ?string, pathParameters: array<string, string>, personId: ?string, kind: string, madeBefore: list<string>}
     */
    public function toArray(): array
    {
        return [
            'operationId' => $this->operationId,
            'method' => $this->method,
            'path' => $this->path,
            'input' => $this->input,
            'proofAddress' => $this->proofAddress,
            'expiresAt' => $this->expiresAt,
            'from' => $this->from,
            'pathParameters' => $this->pathParameters,
            'personId' => $this->personId,
            'kind' => $this->kind->value,
            'madeBefore' => array_map(static fn (ProofKind $made): string => $made->value, $this->madeBefore),
        ];
    }

    /**
     * Whether it waits no more: the API has stopped holding the request for the proof open, or the time
     * a second factor is waited for has passed.
     *
     * @param  int  $now  The moment, as a Unix time.
     */
    public function hasRunOut(int $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }

    /**
     * Whether it may be offered to a person: only to the one who sent it.
     *
     * @param  ?string  $personId  The person signed in now; null when that is not known.
     */
    public function belongsTo(?string $personId): bool
    {
        return $personId !== null && $this->personId === $personId;
    }

    /**
     * Where a page that waited is opened again: its path with its query.
     */
    public function pageAddress(): string
    {
        return $this->input === [] ? $this->path : $this->path.'?'.http_build_query($this->input);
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
        $personId = $stored['personId'] ?? null;
        $kind = ProofKind::tryFrom(is_string($stored['kind'] ?? null) ? $stored['kind'] : ProofKind::FreshProof->value);
        if (! is_string($operationId) || ! is_string($method) || ! is_string($path) || ! is_array($input) || ! is_string($proofAddress)
            || ! ($expiresAt === null || is_int($expiresAt)) || ! self::isLocalPath($path) || ! ($from === null || (is_string($from) && self::isLocalPath($from)))
            || ! ($personId === null || is_string($personId)) || $kind === null) {
            return null;
        }
        $pathParameters = [];
        foreach (is_array($stored['pathParameters'] ?? null) ? $stored['pathParameters'] : [] as $name => $value) {
            if (is_string($value)) {
                $pathParameters[(string) $name] = $value;
            }
        }

        $madeBefore = [];
        foreach (is_array($stored['madeBefore'] ?? null) ? $stored['madeBefore'] : [] as $made) {
            $madeKind = is_string($made) ? ProofKind::tryFrom($made) : null;
            if ($madeKind !== null) {
                $madeBefore[] = $madeKind;
            }
        }

        return new self($operationId, $method, $path, $input, $proofAddress, $expiresAt, $from, $pathParameters, $personId, $kind, $madeBefore);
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
