<?php

declare(strict_types=1);

namespace App\Support\ConfirmLink;

use App\ApiClient\OpenedReauthenticationLink;
use App\Support\Api\ShownRefusal;

/**
 * A reauthentication's emailed link as it landed (docs/design.md SEC-59, R91): what the landing page found,
 * kept in the browser's session for the page the browser is sent on to, whose address holds no secret.
 * It holds what the API answered and never the link's secret: for a link opened here, the reauthentication it gives,
 * what is about to be done in the server's own words, and who was signed in when it was opened; for a
 * link that could not be opened, why.
 */
final readonly class LinkLanding
{
    /**
     * @param  LandingOutcome  $outcome  What became of the link.
     * @param  ?string  $personId  Who was signed in when it was opened; null for any other outcome.
     * @param  ?string  $reauthenticationId  The reauthentication it gives; null unless it was opened.
     * @param  string  $action  What is about to be done, in the server's own words; empty unless it was opened.
     * @param  list<string>  $records  The records it is for, in the server's own words.
     * @param  ?ShownRefusal  $refusal  The API's refusal, for {@see LandingOutcome::Refused}.
     */
    public function __construct(
        public LandingOutcome $outcome,
        public ?string $personId = null,
        public ?string $reauthenticationId = null,
        public string $action = '',
        public array $records = [],
        public ?ShownRefusal $refusal = null,
    ) {}

    /**
     * A link opened in the browser signed in to the session that asked.
     *
     * @param  OpenedReauthenticationLink  $opened  The API's answer.
     * @param  string  $personId  Who is signed in.
     */
    public static function opened(OpenedReauthenticationLink $opened, string $personId): self
    {
        return new self(LandingOutcome::Opened, $personId, $opened->reauthenticationId, $opened->action, $opened->records);
    }

    /**
     * The landing as the session store keeps it.
     *
     * @return array{outcome: string, personId: ?string, reauthenticationId: ?string, action: string, records: list<string>, refusal: ?array{code: string, message: string, fields: array<string, string>, permission: ?string}}
     */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome->value,
            'personId' => $this->personId,
            'reauthenticationId' => $this->reauthenticationId,
            'action' => $this->action,
            'records' => $this->records,
            'refusal' => $this->refusal === null ? null : [
                'code' => $this->refusal->code,
                'message' => $this->refusal->message,
                'fields' => $this->refusal->fields,
                'permission' => $this->refusal->permission,
            ],
        ];
    }

    /**
     * Read one back from the session store.
     *
     * @param  array<array-key, mixed>  $stored  What the store held.
     * @return ?self Null for anything that is not one, an opened link with no reauthentication or no person among them.
     */
    public static function fromStored(array $stored): ?self
    {
        $outcome = LandingOutcome::tryFrom(is_string($stored['outcome'] ?? null) ? $stored['outcome'] : '');
        $personId = $stored['personId'] ?? null;
        $reauthenticationId = $stored['reauthenticationId'] ?? null;
        $action = $stored['action'] ?? '';
        if ($outcome === null || ! ($personId === null || is_string($personId)) || ! ($reauthenticationId === null || is_string($reauthenticationId)) || ! is_string($action)) {
            return null;
        }
        if ($outcome === LandingOutcome::Opened && ($personId === null || $reauthenticationId === null)) {
            return null;
        }
        $records = [];
        foreach (is_array($stored['records'] ?? null) ? $stored['records'] : [] as $record) {
            if (is_string($record)) {
                $records[] = $record;
            }
        }
        $refusal = is_array($stored['refusal'] ?? null) ? self::refusalFrom($stored['refusal']) : null;
        if ($outcome === LandingOutcome::Refused && $refusal === null) {
            return null;
        }

        return new self($outcome, $personId, $reauthenticationId, $action, $records, $refusal);
    }

    /**
     * A refusal read back from the session store.
     *
     * @param  array<array-key, mixed>  $stored  What the store held for it.
     * @return ?ShownRefusal Null when it is not one.
     */
    private static function refusalFrom(array $stored): ?ShownRefusal
    {
        $code = $stored['code'] ?? null;
        $message = $stored['message'] ?? null;
        $permission = $stored['permission'] ?? null;
        if (! is_string($code) || ! is_string($message) || ! ($permission === null || is_string($permission))) {
            return null;
        }
        $fields = [];
        foreach (is_array($stored['fields'] ?? null) ? $stored['fields'] : [] as $name => $fieldMessage) {
            if (is_string($fieldMessage)) {
                $fields[(string) $name] = $fieldMessage;
            }
        }

        return new ShownRefusal($code, $message, $fields, $permission);
    }
}
