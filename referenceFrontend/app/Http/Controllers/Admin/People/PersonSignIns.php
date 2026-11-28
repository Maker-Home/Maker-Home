<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonalToken;
use App\ApiClient\PersonalTokenList;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SignInSessionList;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\TokenChoices;
use App\Support\Api\ShownRefusal;
use App\Support\SignIn\TokenChoiceWords;

/**
 * What the Sign-ins and tokens card of a person's page draws (docs/design.md SEC-21, API-18): a page of
 * where the person is signed in (listSignInSessions) and a page of their personal tokens
 * (listPersonalTokens), each by its own cursor, with what each token can do in the words of the server's
 * list of the choices, read for the admin reading and only where a token on the page is limited. Each read
 * is its refusal, as the card shows it, where it was refused, so that the rest of the card is still drawn.
 * The API refuses the reads at the records where the admin is not shown the person's sign-in, and then
 * nothing of the person's sign-ins is drawn.
 *
 * A page that reads several things at once asks for the page of sessions with its other reads
 * ({@see self::ask()}) and draws the card from that call ({@see self::drawn()}). The tokens are read once
 * the sessions are answered, and only where those are shown, since a caller who holds the permissions may
 * still not be shown the person's sign-in; the words of the choices are read after the tokens.
 */
final readonly class PersonSignIns
{
    /** The query's name of the sign-in sessions' cursor. */
    public const string SESSIONS_CURSOR = 'signInsCursor';

    /** The query's name of the personal tokens' cursor. */
    public const string TOKENS_CURSOR = 'tokensCursor';

    /** The name, on the person's page, of the card's presses, whose refusal the card draws. */
    public const string FORM = 'personSignIns';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  TokenChoices  $choices  What each token can do, in words.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private TokenChoices $choices,
    ) {}

    /**
     * Whether the caller may end a person's sign-ins and revoke their tokens from the person's page: they
     * may end them (endAllSignInSessions) and read the person, and the record is not their own,
     * whose card leads to their own sign-ins instead. The recovery confirms point to the card only then.
     *
     * @param  CurrentPerson  $caller  What the caller may do.
     * @param  string  $personId  The person the page is about.
     */
    public static function revocableBy(CurrentPerson $caller, string $personId): bool
    {
        return $caller->mayCall('endAllSignInSessions') && $caller->mayCall('readPerson') && $caller->id() !== $personId;
    }

    /**
     * Ask, in the request's pool, for the page of the person's sign-in sessions. It sends nothing.
     *
     * @param  string  $personId  The person.
     * @param  ?string  $sessionsCursor  The cursor of the page of sessions asked for; null for the first.
     * @param  ?string  $tokensCursor  The cursor of the page of tokens to read once the sessions are shown; null for the first.
     */
    public function ask(string $personId, ?string $sessionsCursor, ?string $tokensCursor): AskedSignIns
    {
        return new AskedSignIns($personId, $tokensCursor, $this->pool->listSignInSessions($personId, $sessionsCursor, returnTotalSize: true));
    }

    /**
     * Add the read of the page of tokens to the request's pool, once the sessions are answered and shown,
     * so that it goes out with the page's next round; the tokens are not read where the sessions are not
     * shown, as {@see drawn()} draws no card then.
     *
     * @param  AskedSignIns  $asked  The reads asked, the sessions answered.
     */
    public function askTokens(AskedSignIns $asked): AskedSignIns
    {
        if ($asked->tokens !== null || self::notShown($asked->sessions->answer())) {
            return $asked;
        }

        return new AskedSignIns($asked->personId, $asked->tokensCursor, $asked->sessions, $this->pool->listPersonalTokens($asked->personId, $asked->tokensCursor, returnTotalSize: true));
    }

    /**
     * The person's sign-in sessions and personal tokens, from what {@see self::ask()} asked; the tokens are
     * read here where the sessions are shown, and the words of the choices where a token is limited.
     *
     * @param  AskedSignIns  $asked  What was asked.
     * @param  ?string  $readerId  The admin reading, whose list of the choices gives a token's words; null where it cannot be read.
     * @return array{sessions: SignInSessionList|ShownRefusal, tokens: PersonalTokenList|ShownRefusal, choices: TokenChoiceWords}|null Null where the API answers that the admin is not shown the person's sign-in.
     */
    public function drawn(AskedSignIns $asked, ?string $readerId): ?array
    {
        $sessions = $asked->sessions->answer();
        if (self::notShown($sessions)) {
            return null;
        }
        $tokens = ($asked->tokens ?? $this->pool->listPersonalTokens($asked->personId, $asked->tokensCursor, returnTotalSize: true))->answer();
        if (self::notShown($tokens)) {
            return null;
        }
        $choices = $tokens instanceof PersonalTokenList && $readerId !== null
            ? $this->choices->wordsFor($readerId, array_map(static fn (PersonalToken $token): array => $token->scopes, $tokens->items))
            : new TokenChoiceWords([]);

        return [
            'sessions' => $sessions instanceof Refusal ? $this->refusals->forPerson($sessions, 'listSignInSessions') : $sessions,
            'tokens' => $tokens instanceof Refusal ? $this->refusals->forPerson($tokens, 'listPersonalTokens') : $tokens,
            'choices' => $choices,
        ];
    }

    /**
     * Whether a read was answered not found or refused at the records: the admin is not shown the person's sign-in.
     *
     * @param  object  $answer  The API's answer.
     */
    private static function notShown(object $answer): bool
    {
        return $answer instanceof Refusal && in_array($answer->error->code, [RefusalCode::NotFound->value, RefusalCode::PermissionMissing->value], true);
    }
}
