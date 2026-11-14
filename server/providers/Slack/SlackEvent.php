<?php

declare(strict_types=1);

namespace Providers\Slack;

/**
 * What a call Slack posts to the app says, as Slack's Events API documents it, read without proving it:
 * the address check (`url_verification`, carrying the `challenge` to answer with), an event the app is
 * subscribed to (`event_callback`, carrying the `event` with its own `type`, and the call's `event_id`,
 * which Slack sends again unchanged when it retries the call),
 * or word that events were held back because the app was over its limit (`app_rate_limited`).
 *
 * The record a call is about is the account an event names (its `user`, as an id or as the user object
 * of `team_join` and `user_change`), else the event itself; the address check and the word of the limit
 * are each a record of their own.
 */
final readonly class SlackEvent
{
    /** The address check. */
    public const string URL_VERIFICATION = 'url_verification';

    /** An event the app is subscribed to. */
    public const string EVENT_CALLBACK = 'event_callback';

    /** Word that events were held back. */
    public const string APP_RATE_LIMITED = 'app_rate_limited';

    /** What an account's id looks like. */
    public const string ACCOUNT_ID = '/^[UW][A-Z0-9]{8,20}$/';

    /**
     * What an id taken as a record's key looks like: an account's id, which never begins Ev as an
     * event's does, or the name of a record of its own.
     */
    private const string RECORD_KEY = '/^[A-Za-z0-9_-]{1,100}$/';

    /**
     * @param  string  $type  The call's type: one of the three above.
     * @param  ?string  $eventType  The event's own type, for an event; null otherwise.
     * @param  ?string  $challenge  The value to answer the address check with; null for anything else.
     * @param  string  $recordKey  The record the call is about.
     * @param  ?string  $eventId  Slack's own id for the event, the same on each retry of it; null for the
     *                            address check and the word of the limit, which carry none.
     */
    private function __construct(
        public string $type,
        public ?string $eventType,
        public ?string $challenge,
        public string $recordKey,
        public ?string $eventId = null,
    ) {}

    /**
     * Read a call's body.
     *
     * @param  string  $body  The body as it arrived.
     * @return self|string The call; why it is not one of Slack's, in words that carry nothing of it.
     */
    public static function read(#[\SensitiveParameter] string $body): self|string
    {
        $data = json_decode($body, true, 32);
        if (! is_array($data) || ! is_string($data['type'] ?? null)) {
            return 'The body is not a call of Slack\'s Events API.';
        }
        if ($data['type'] === self::URL_VERIFICATION) {
            $challenge = $data['challenge'] ?? null;

            return is_string($challenge) && preg_match('/^[A-Za-z0-9_-]{1,200}$/', $challenge) === 1
                ? new self(self::URL_VERIFICATION, null, $challenge, 'urlVerification')
                : 'The address check carries no challenge of the form Slack gives.';
        }
        if ($data['type'] === self::APP_RATE_LIMITED) {
            return new self(self::APP_RATE_LIMITED, null, null, 'appRateLimited');
        }
        if ($data['type'] !== self::EVENT_CALLBACK) {
            return 'The call is of a type Slack\'s Events API does not post.';
        }
        $event = $data['event'] ?? null;
        $eventId = $data['event_id'] ?? null;
        if (! is_array($event) || ! is_string($event['type'] ?? null) || preg_match('/^[a-z_]{1,100}$/', $event['type']) !== 1 || ! is_string($eventId) || preg_match('/^Ev[A-Za-z0-9]{1,40}$/', $eventId) !== 1) {
            return 'The event is not of the form Slack gives.';
        }
        $user = $event['user'] ?? null;
        $account = is_array($user) ? ($user['id'] ?? null) : $user;

        return new self(self::EVENT_CALLBACK, $event['type'], null, is_string($account) && preg_match(self::RECORD_KEY, $account) === 1 ? $account : $eventId, $eventId);
    }
}
