<?php

declare(strict_types=1);

namespace App\Support\ConfirmLink;

use App\Support\LocalPath;

/**
 * A kept form that waits for a fresh proof to be given by an emailed link (docs/design.md SEC-59): the
 * proof the link gives, and where the press on the link's page sends the person's answer, which is the
 * kept form's own address with its method and the state it waits under. It holds nothing the person typed:
 * the form's fields stay where the dialog keeps them, on the frontend's own server, and are put back there
 * by the dialog's middleware once the proof is given. It names the person who asked for the link, and is
 * offered to nobody else.
 */
final readonly class LinkWaitingForm
{
    /** The methods a kept form may have been sent with; GET is a page that only read. */
    public const array METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * @param  string  $freshProofId  The proof the emailed link gives, as the API named it.
     * @param  string  $state  The state the kept form waits under.
     * @param  string  $method  The kept form's method, one of {@see METHODS}.
     * @param  string  $path  The frontend's path the kept form was sent to, or the page's.
     * @param  string  $personId  Who asked for the link.
     */
    public function __construct(
        public string $freshProofId,
        public string $state,
        public string $method,
        public string $path,
        public string $personId,
    ) {}

    /**
     * The form as the session store keeps it.
     *
     * @return array{freshProofId: string, state: string, method: string, path: string, personId: string}
     */
    public function toArray(): array
    {
        return [
            'freshProofId' => $this->freshProofId,
            'state' => $this->state,
            'method' => $this->method,
            'path' => $this->path,
            'personId' => $this->personId,
        ];
    }

    /**
     * Whether a press sends the answer to the kept form's own address, or, for a page that only read, to
     * the dialog's own address for a page.
     */
    public function isPage(): bool
    {
        return $this->method === 'GET';
    }

    /**
     * Read one back from the session store, or from what the dialog sent.
     *
     * @param  array<array-key, mixed>  $stored  What was held.
     * @return ?self Null for anything that is not one: a field missing or empty, a method not in
     *               {@see METHODS}, or a path that leads off the frontend.
     */
    public static function fromStored(array $stored): ?self
    {
        $fields = [];
        foreach (['freshProofId', 'state', 'method', 'path', 'personId'] as $name) {
            $value = $stored[$name] ?? null;
            if (! is_string($value) || $value === '') {
                return null;
            }
            $fields[$name] = $value;
        }
        if (! in_array($fields['method'], self::METHODS, true) || ! LocalPath::is($fields['path'])) {
            return null;
        }

        return new self($fields['freshProofId'], $fields['state'], $fields['method'], $fields['path'], $fields['personId']);
    }
}
