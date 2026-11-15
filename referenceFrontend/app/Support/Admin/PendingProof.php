<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\Support\LocalPath;

/**
 * A form or a page that waits while the person answers the dialog that confirms it is them
 * (docs/design.md SEC-59, SEC-21): for a fresh proof, or for the second factor again. It is kept in the
 * frontend's session store, on its own server, so the form is sent, or the page opened again, in the
 * same request that gives the answer. It holds what the person typed and the proof's id, and it is never
 * written into a page; the session entry holds a form without its fields, which are kept apart for the
 * form's own life (App\Services\Admin\KeptFields). It never holds a sign-in secret: a form that takes one asks its proof on its own
 * page (App\Services\Admin\FreshProofs). It names the person who sent it, and is sent for nobody else
 * (SEC-19). It carries the dialogs the same form or page already went through before this one, so a call
 * refused again for one of them is shown refused and never asked again, while the other kind is still
 * asked once (R127).
 */
final readonly class PendingProof
{
    /**
     * @param  string  $operationId  The operation that was refused, as the contract names it.
     * @param  string  $method  The form's method (POST, PATCH, PUT or DELETE), or GET for a page.
     * @param  string  $path  The frontend's path the form was sent to, or the page's.
     * @param  array<array-key, mixed>  $input  The form's fields as sent, without the forgery secret and the
     *                                          method; a page's query.
     * @param  ?string  $proofId  The fresh proof's id, as `beginFreshProof` answered it; null while the second
     *                            factor is waited for.
     * @param  ?int  $expiresAt  When it stops waiting, as a Unix time: when the proof can no longer be given,
     *                           or a while after the second factor was asked; null when nothing named an end.
     * @param  ?string  $from  The frontend's page the form was sent from, its path and query, where the dialog
     *                         is drawn and a refusal of the sending goes back to; null when the browser did
     *                         not say.
     * @param  array<string, string>  $pathParameters  The operation's path parameters, by name, which name
     *                                                 the record a fresh proof is for.
     * @param  ?string  $personId  Who sent it, as the API named the token's person; null when that was
     *                             not read, and then it is sent for nobody.
     * @param  ProofKind  $kind  What it waits for.
     * @param  list<ProofKind>  $madeBefore  The dialogs the same form or page already went through before this one.
     * @param  bool  $forLink  Whether it is a page that asks its own proof and waits for that proof's emailed
     *                         link, kept apart from the one page that waits under a dialog.
     */
    public function __construct(
        public string $operationId,
        public string $method,
        public string $path,
        public array $input,
        public ?string $proofId = null,
        public ?int $expiresAt = null,
        public ?string $from = null,
        public array $pathParameters = [],
        public ?string $personId = null,
        public ProofKind $kind = ProofKind::FreshProof,
        public array $madeBefore = [],
        public bool $forLink = false,
    ) {}

    /**
     * The dialogs it will have gone through once it is answered: those before it, and its own.
     *
     * @return list<ProofKind>
     */
    public function tripsMade(): array
    {
        return in_array($this->kind, $this->madeBefore, true) ? $this->madeBefore : [...$this->madeBefore, $this->kind];
    }

    /**
     * The same form or page, waiting for another proof or the second factor.
     *
     * @param  ProofKind  $kind  What it now waits for.
     * @param  ?string  $proofId  The proof's id; null for the second factor.
     * @param  ?int  $expiresAt  When it stops waiting, as a Unix time.
     * @param  list<ProofKind>  $madeBefore  The dialogs it already went through.
     */
    public function waitingFor(ProofKind $kind, ?string $proofId, ?int $expiresAt, array $madeBefore): self
    {
        return new self($this->operationId, $this->method, $this->path, $this->input, $proofId, $expiresAt, $this->from, $this->pathParameters, $this->personId, $kind, $madeBefore, $this->forLink);
    }

    /**
     * The same form or page, holding other fields: what the session entry holds of a form, whose fields
     * are kept apart (App\Services\Admin\KeptFields), or the form with them put back.
     *
     * @param  array<array-key, mixed>  $input  The fields.
     */
    public function holding(array $input): self
    {
        return new self($this->operationId, $this->method, $this->path, $input, $this->proofId, $this->expiresAt, $this->from, $this->pathParameters, $this->personId, $this->kind, $this->madeBefore, $this->forLink);
    }

    /**
     * Whether it is a page that only reads, opened again once the dialog is answered, and not a form.
     */
    public function isPage(): bool
    {
        return $this->method === 'GET';
    }

    /**
     * The pending proof as the session store keeps it.
     *
     * @return array{operationId: string, method: string, path: string, input: array<array-key, mixed>, proofId: ?string, expiresAt: ?int, from: ?string, pathParameters: array<string, string>, personId: ?string, kind: string, madeBefore: list<string>, forLink: bool}
     */
    public function toArray(): array
    {
        return [
            'operationId' => $this->operationId,
            'method' => $this->method,
            'path' => $this->path,
            'input' => $this->input,
            'proofId' => $this->proofId,
            'expiresAt' => $this->expiresAt,
            'from' => $this->from,
            'pathParameters' => $this->pathParameters,
            'personId' => $this->personId,
            'kind' => $this->kind->value,
            'madeBefore' => array_map(static fn (ProofKind $made): string => $made->value, $this->madeBefore),
            'forLink' => $this->forLink,
        ];
    }

    /**
     * Whether it waits no more: the proof can no longer be given, or the time a second factor is waited
     * for has passed.
     *
     * @param  int  $now  The moment, as a Unix time.
     */
    public function hasRunOut(int $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }

    /**
     * Whether it may be sent for a person: only for the one who sent it.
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
        $proofId = $stored['proofId'] ?? null;
        $expiresAt = $stored['expiresAt'] ?? null;
        $from = $stored['from'] ?? null;
        $personId = $stored['personId'] ?? null;
        $kind = ProofKind::tryFrom(is_string($stored['kind'] ?? null) ? $stored['kind'] : ProofKind::FreshProof->value);
        if (! is_string($operationId) || ! is_string($method) || ! is_string($path) || ! is_array($input) || ! ($proofId === null || is_string($proofId))
            || ! ($expiresAt === null || is_int($expiresAt)) || ! LocalPath::is($path) || ! ($from === null || (is_string($from) && LocalPath::is($from)))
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

        return new self($operationId, $method, $path, $input, $proofId, $expiresAt, $from, $pathParameters, $personId, $kind, $madeBefore, ($stored['forLink'] ?? false) === true);
    }
}
