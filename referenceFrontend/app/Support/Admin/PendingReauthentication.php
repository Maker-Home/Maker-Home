<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\Support\LocalPath;

/**
 * A form or a page that waits while the person answers the dialog that confirms it is them
 * (docs/design.md SEC-59, SEC-21): for a reauthentication, or for the second factor again. It is kept in the
 * frontend's session store, on its own server, so the form is sent, or the page opened again, in the
 * same request that gives the answer. It holds what the person typed and the reauthentication's id, and it is never
 * written into a page; the session entry holds a form without its fields, which are kept apart for the
 * form's own life (App\Services\Admin\KeptFields). It never holds a sign-in secret: a form that takes one asks its reauthentication on its own
 * page (App\Services\Admin\Reauthentications). It names the person who sent it, and is sent for nobody else
 * (SEC-19). It carries the dialogs the same form or page already went through before this one, so a call
 * refused again for one of them is shown refused and never asked again, while the other type is still
 * asked once (R127).
 */
final readonly class PendingReauthentication
{
    /**
     * @param  string  $operationId  The operation that was refused, as the contract names it.
     * @param  string  $method  The form's method (POST, PATCH, PUT or DELETE), or GET for a page.
     * @param  string  $path  The frontend's path the form was sent to, or the page's.
     * @param  array<array-key, mixed>  $input  The form's fields as sent, without the forgery secret and the
     *                                          method; a page's query.
     * @param  ?string  $reauthenticationId  The reauthentication's id, as `beginReauthentication` answered it; null while the second
     *                                       factor is waited for.
     * @param  ?int  $expiresAt  When it stops waiting, as a Unix time: when the reauthentication can no longer be given,
     *                           or a while after the second factor was asked; null when nothing named an end.
     * @param  ?string  $from  The frontend's page the form was sent from, its path and query, where the dialog
     *                         is drawn and a refusal of the sending goes back to; null when the browser did
     *                         not say.
     * @param  array<string, string>  $pathParameters  The operation's path parameters, by name, which name
     *                                                 the record a reauthentication is for.
     * @param  ?string  $personId  Who sent it, as the API named the token's person; null when that was
     *                             not read, and then it is sent for nobody.
     * @param  ReauthenticationType  $type  What it waits for.
     * @param  list<ReauthenticationType>  $madeBefore  The dialogs the same form or page already went through before this one.
     * @param  bool  $forLink  Whether it is a page that asks its own reauthentication and waits for that reauthentication's emailed
     *                         link, kept apart from the one page that waits under a dialog.
     * @param  ?string  $form  The form's name on the page the dialog is drawn over, where a refusal of it comes
     *                         back to that page, so a Cancel of the dialog draws the form there again with what
     *                         was typed; null for a page, or a form whose refusal comes back elsewhere.
     */
    public function __construct(
        public string $operationId,
        public string $method,
        public string $path,
        public array $input,
        public ?string $reauthenticationId = null,
        public ?int $expiresAt = null,
        public ?string $from = null,
        public array $pathParameters = [],
        public ?string $personId = null,
        public ReauthenticationType $type = ReauthenticationType::Reauthentication,
        public array $madeBefore = [],
        public bool $forLink = false,
        public ?string $form = null,
    ) {}

    /**
     * The dialogs it will have gone through once it is answered: those before it, and its own.
     *
     * @return list<ReauthenticationType>
     */
    public function tripsMade(): array
    {
        return in_array($this->type, $this->madeBefore, true) ? $this->madeBefore : [...$this->madeBefore, $this->type];
    }

    /**
     * The same form or page, waiting for another reauthentication or the second factor.
     *
     * @param  ReauthenticationType  $type  What it now waits for.
     * @param  ?string  $reauthenticationId  The reauthentication's id; null for the second factor.
     * @param  ?int  $expiresAt  When it stops waiting, as a Unix time.
     * @param  list<ReauthenticationType>  $madeBefore  The dialogs it already went through.
     */
    public function waitingFor(ReauthenticationType $type, ?string $reauthenticationId, ?int $expiresAt, array $madeBefore): self
    {
        return new self($this->operationId, $this->method, $this->path, $this->input, $reauthenticationId, $expiresAt, $this->from, $this->pathParameters, $this->personId, $type, $madeBefore, $this->forLink, $this->form);
    }

    /**
     * The same form or page, holding other fields: what the session entry holds of a form, whose fields
     * are kept apart (App\Services\Admin\KeptFields), or the form with them put back.
     *
     * @param  array<array-key, mixed>  $input  The fields.
     */
    public function holding(array $input): self
    {
        return new self($this->operationId, $this->method, $this->path, $input, $this->reauthenticationId, $this->expiresAt, $this->from, $this->pathParameters, $this->personId, $this->type, $this->madeBefore, $this->forLink, $this->form);
    }

    /**
     * The same form, named as it is on the page the dialog is drawn over, which a refusal of it comes back to.
     *
     * @param  string  $form  The form's name on that page.
     */
    public function drawnAgainAs(string $form): self
    {
        return new self($this->operationId, $this->method, $this->path, $this->input, $this->reauthenticationId, $this->expiresAt, $this->from, $this->pathParameters, $this->personId, $this->type, $this->madeBefore, $this->forLink, $form);
    }

    /**
     * Whether it is a page that only reads, opened again once the dialog is answered, and not a form.
     */
    public function isPage(): bool
    {
        return $this->method === 'GET';
    }

    /**
     * The pending reauthentication as the session store keeps it.
     *
     * @return array{operationId: string, method: string, path: string, input: array<array-key, mixed>, reauthenticationId: ?string, expiresAt: ?int, from: ?string, pathParameters: array<string, string>, personId: ?string, type: string, madeBefore: list<string>, forLink: bool, form: ?string}
     */
    public function toArray(): array
    {
        return [
            'operationId' => $this->operationId,
            'method' => $this->method,
            'path' => $this->path,
            'input' => $this->input,
            'reauthenticationId' => $this->reauthenticationId,
            'expiresAt' => $this->expiresAt,
            'from' => $this->from,
            'pathParameters' => $this->pathParameters,
            'personId' => $this->personId,
            'type' => $this->type->value,
            'madeBefore' => array_map(static fn (ReauthenticationType $made): string => $made->value, $this->madeBefore),
            'forLink' => $this->forLink,
            'form' => $this->form,
        ];
    }

    /**
     * Whether it waits no more: the reauthentication can no longer be given, or the time a second factor is waited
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
        $reauthenticationId = $stored['reauthenticationId'] ?? null;
        $expiresAt = $stored['expiresAt'] ?? null;
        $from = $stored['from'] ?? null;
        $personId = $stored['personId'] ?? null;
        $type = ReauthenticationType::tryFrom(is_string($stored['type'] ?? null) ? $stored['type'] : ReauthenticationType::Reauthentication->value);
        if (! is_string($operationId) || ! is_string($method) || ! is_string($path) || ! is_array($input) || ! ($reauthenticationId === null || is_string($reauthenticationId))
            || ! ($expiresAt === null || is_int($expiresAt)) || ! LocalPath::is($path) || ! ($from === null || (is_string($from) && LocalPath::is($from)))
            || ! ($personId === null || is_string($personId)) || $type === null) {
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
            $madeType = is_string($made) ? ReauthenticationType::tryFrom($made) : null;
            if ($madeType !== null) {
                $madeBefore[] = $madeType;
            }
        }

        $form = $stored['form'] ?? null;

        return new self($operationId, $method, $path, $input, $reauthenticationId, $expiresAt, $from, $pathParameters, $personId, $type, $madeBefore, ($stored['forLink'] ?? false) === true, is_string($form) ? $form : null);
    }
}
