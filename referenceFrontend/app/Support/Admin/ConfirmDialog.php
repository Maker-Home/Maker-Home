<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AuthenticationWay;
use App\ApiClient\BegunReauthentication;
use App\ApiClient\SecondFactorAgain;
use App\ApiClient\SecondFactorAgainState;
use App\Support\Api\ShownRefusal;
use App\Support\LocalPath;

/**
 * The one dialog that asks a person to confirm it is them, as a page draws it over itself (docs/design.md
 * SEC-59, SEC-21, D200): what is about to be done in the server's own words, the ways the API offered,
 * and where the answer is sent. It is made from what `beginReauthentication` or `beginSecondFactorAgain`
 * answered and kept in the session for the page it is drawn on, as long as what it asks for waits there
 * (App\Services\Admin\Reauthentications). It
 * holds nothing the person typed: the passkey's options are a challenge for this browser, not a secret.
 *
 * The answer goes to `sendTo` with `method`: the kept form's own address, so the reauthentication is given and the
 * form sent in one request, or `/confirm` for a page that only reads.
 */
final readonly class ConfirmDialog
{
    /** How the dialog names the person's own record, which the server names by its id. */
    public const string OWN_RECORD = 'Your own account';

    /**
     * @param  string  $state  The state the kept form or page waits under, which every answer carries.
     * @param  ReauthenticationType  $type  What is asked.
     * @param  string  $shownAt  The path of the page the dialog is drawn on, without its query.
     * @param  string  $sendTo  The frontend's path the answer is sent to.
     * @param  string  $method  The method it is sent with.
     * @param  ?string  $action  What is about to be done, in the server's words; null for the second factor again.
     * @param  list<string>  $records  The records it is for, in the server's words.
     * @param  list<string>  $ways  The ways offered, as the API named them, in its order.
     * @param  bool  $passwordInUse  Whether each way also asks the password in use.
     * @param  ?string  $passkeyOptions  The passkey challenge for the browser, as JSON; null when a passkey is not a way.
     * @param  bool  $elsewhere  Whether the person's passkeys all belong to another address.
     * @param  bool  $setUpDue  Whether the person holds a role and has no second factor to give.
     * @param  ?string  $error  The server's words for the answer refused just now; null for none.
     * @param  list<string>  $errorFields  What the server said of each field it named.
     */
    public function __construct(
        public string $state,
        public ReauthenticationType $type,
        public string $shownAt,
        public string $sendTo,
        public string $method,
        public ?string $action = null,
        public array $records = [],
        public array $ways = [],
        public bool $passwordInUse = false,
        public ?string $passkeyOptions = null,
        public bool $elsewhere = false,
        public bool $setUpDue = false,
        public ?string $error = null,
        public array $errorFields = [],
    ) {}

    /**
     * The dialog for a reauthentication the API began, or for the second factor again.
     *
     * @param  string  $state  The state the form or page waits under.
     * @param  PendingReauthentication  $pending  The form or page.
     * @param  string  $shownAt  The path of the page it is drawn on.
     * @param  string  $sendTo  Where the answer is sent.
     * @param  BegunReauthentication|SecondFactorAgain  $begun  What the API answered.
     * @param  ?ShownRefusal  $error  The answer refused just now.
     */
    public static function begun(string $state, PendingReauthentication $pending, string $shownAt, string $sendTo, BegunReauthentication|SecondFactorAgain $begun, ?ShownRefusal $error = null): self
    {
        $ways = [];
        foreach ($begun->ways as $way) {
            $known = $way instanceof AuthenticationWay ? $way : AuthenticationWay::tryFrom($way);
            if ($known !== null && ($begun instanceof BegunReauthentication || $known !== AuthenticationWay::EmailedLink)) {
                $ways[] = $known->value;
            }
        }
        $options = in_array(AuthenticationWay::PasskeyOrSecurityKey->value, $ways, true) && $begun->passkeyOptions !== null
            ? json_encode($begun->passkeyOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
            : null;
        if ($options === null) {
            $ways = array_values(array_diff($ways, [AuthenticationWay::PasskeyOrSecurityKey->value]));
        }

        return new self(
            $state,
            $pending->type,
            $shownAt,
            $sendTo,
            $pending->isPage() ? 'POST' : $pending->method,
            $begun instanceof BegunReauthentication ? $begun->action : null,
            $begun instanceof BegunReauthentication ? self::recordsFor($begun->records, $pending->personId) : [],
            $ways,
            $begun instanceof BegunReauthentication && $begun->passwordInUse,
            $options,
            $begun->elsewhere,
            $begun instanceof SecondFactorAgain && $begun->state === SecondFactorAgainState::SetUpDue,
            $error?->message,
            array_values($error === null ? [] : $error->fields),
        );
    }

    /**
     * The records a reauthentication is for, as the dialog names them: the person's own record as the pages name it,
     * never by its id, and every other one in the server's words.
     *
     * @param  list<string>  $records  The records, in the server's words, which name a record it gives no
     *                                 words for by its id.
     * @param  ?string  $personId  The person who confirms it is them.
     * @return list<string>
     */
    public static function recordsFor(array $records, ?string $personId): array
    {
        return array_map(static fn (string $record): string => $personId !== null && $record === $personId ? self::OWN_RECORD : $record, $records);
    }

    /**
     * Whether a way is offered.
     *
     * @param  AuthenticationWay  $way  The way.
     */
    public function offers(AuthenticationWay $way): bool
    {
        return in_array($way->value, $this->ways, true);
    }

    /**
     * The dialog as the session keeps it.
     *
     * @return array{state: string, type: string, shownAt: string, sendTo: string, method: string, action: ?string, records: list<string>, ways: list<string>, passwordInUse: bool, passkeyOptions: ?string, elsewhere: bool, setUpDue: bool, error: ?string, errorFields: list<string>}
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'type' => $this->type->value,
            'shownAt' => $this->shownAt,
            'sendTo' => $this->sendTo,
            'method' => $this->method,
            'action' => $this->action,
            'records' => $this->records,
            'ways' => $this->ways,
            'passwordInUse' => $this->passwordInUse,
            'passkeyOptions' => $this->passkeyOptions,
            'elsewhere' => $this->elsewhere,
            'setUpDue' => $this->setUpDue,
            'error' => $this->error,
            'errorFields' => $this->errorFields,
        ];
    }

    /**
     * Read one back from the session.
     *
     * @param  array<array-key, mixed>  $stored  What the session held.
     * @return ?self Null for anything that is not one, or one that would send the answer off the frontend.
     */
    public static function fromStored(array $stored): ?self
    {
        $type = ReauthenticationType::tryFrom(is_string($stored['type'] ?? null) ? $stored['type'] : '');
        $strings = ['state', 'shownAt', 'sendTo', 'method'];
        foreach ($strings as $name) {
            if (! is_string($stored[$name] ?? null)) {
                return null;
            }
        }
        if ($type === null || ! LocalPath::is($stored['sendTo']) || ! LocalPath::is($stored['shownAt'])) {
            return null;
        }
        $action = $stored['action'] ?? null;
        $options = $stored['passkeyOptions'] ?? null;
        $error = $stored['error'] ?? null;

        return new self(
            $stored['state'],
            $type,
            $stored['shownAt'],
            $stored['sendTo'],
            $stored['method'],
            is_string($action) ? $action : null,
            self::strings($stored['records'] ?? null),
            self::strings($stored['ways'] ?? null),
            ($stored['passwordInUse'] ?? false) === true,
            is_string($options) ? $options : null,
            ($stored['elsewhere'] ?? false) === true,
            ($stored['setUpDue'] ?? false) === true,
            is_string($error) ? $error : null,
            self::strings($stored['errorFields'] ?? null),
        );
    }

    /**
     * The strings of a stored list.
     *
     * @param  array<array-key, mixed>|scalar|null  $stored  What was stored.
     * @return list<string>
     */
    private static function strings(mixed $stored): array
    {
        return is_array($stored) ? array_values(array_filter($stored, is_string(...))) : [];
    }
}
