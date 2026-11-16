<?php

declare(strict_types=1);

namespace App\Services\Links;

use App\ApiClient\ExchangedLinkToken;
use Illuminate\Contracts\Session\Session;

/**
 * Where the frontend keeps the tokens single-purpose links were exchanged for (docs/design.md SEC-32,
 * SEC-19, decision 57 of the phase 2 plan): in the session store, on the frontend's own server and
 * encrypted, under a key of their own and apart from a signed-in person's token, each by the record its
 * link is for. The browser holds only the cookie that names the entry. A token is kept until it ends,
 * until its one thing is done, or until the browser's session ends, whichever comes first.
 */
final readonly class LinkTokens
{
    /** The session key the tokens are kept under. */
    public const string SESSION = 'links.tokens';

    /** The most tokens one browser keeps at once; the oldest goes first. */
    public const int MOST = 5;

    /**
     * @param  Session  $session  The session store.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep a token, in place of one kept before for the same record.
     *
     * @param  ExchangedLinkToken  $exchanged  The exchange's answer.
     */
    public function keep(#[\SensitiveParameter] ExchangedLinkToken $exchanged): void
    {
        $kept = $this->all();
        unset($kept[$exchanged->recordId]);
        $kept[$exchanged->recordId] = [
            'token' => $exchanged->token,
            'type' => is_string($exchanged->type) ? $exchanged->type : $exchanged->type->value,
            'expiresAt' => $exchanged->expiresAt->getTimestamp(),
        ];
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * The token kept for a record, of a link of the type given.
     *
     * @param  string  $recordId  The record the link is for.
     * @param  string  $type  The link's type, a value of the catalogue of single-purpose links.
     * @param  int  $now  Now, in seconds since the Unix epoch: a token past its end is not given.
     * @return ?string Null when none is kept for the record and type, or it has ended.
     */
    public function tokenFor(string $recordId, string $type, int $now): ?string
    {
        $kept = $this->all()[$recordId] ?? null;
        if ($kept === null || $kept['type'] !== $type || $kept['expiresAt'] <= $now) {
            return null;
        }

        return $kept['token'];
    }

    /**
     * Forget the token kept for a record.
     *
     * @param  string  $recordId  The record.
     */
    public function forget(string $recordId): void
    {
        $kept = $this->all();
        unset($kept[$recordId]);
        $this->session->put(self::SESSION, $kept);
    }

    /**
     * Every token kept, by record, each in the form it is kept in; what is not of that form is left out.
     *
     * @return array<string, array{token: string, type: string, expiresAt: int}>
     */
    private function all(): array
    {
        $stored = $this->session->get(self::SESSION);
        $kept = [];
        foreach (is_array($stored) ? $stored : [] as $recordId => $entry) {
            if (is_string($recordId) && is_array($entry) && is_string($entry['token'] ?? null) && is_string($entry['type'] ?? null) && is_int($entry['expiresAt'] ?? null)) {
                $kept[$recordId] = ['token' => $entry['token'], 'type' => $entry['type'], 'expiresAt' => $entry['expiresAt']];
            }
        }

        return $kept;
    }
}
