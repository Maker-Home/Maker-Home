<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\PersonalToken;
use App\ApiClient\PersonalTokenList;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SignInSessionList;
use App\Services\Admin\CurrentPerson;
use App\Services\SignIn\TokenChoices;
use App\Support\Api\ShownRefusal;
use App\Support\SignIn\TokenChoiceWords;

/**
 * What the Sign-ins and tokens card of a person's page draws (docs/design.md SEC-21, API-18): a page of
 * where the person is signed in and a page of their personal tokens, each by its own cursor, with what each
 * token can do in the words of the server's list of the choices, read for the admin reading and only where
 * a token on the page is limited. The first page of each comes with the person, as the includes
 * `signInSessions` and `personalTokens` ({@see PersonPageRecord}), and a later page, where the address asks
 * for one, from its list (listSignInSessions, listPersonalTokens), asked with the page's other reads
 * ({@see self::ask()}) and only where the read offers the include. Each is its refusal, as the card shows
 * it, where it was refused, so that the rest of the card is still drawn. The read offers neither where the
 * admin is not shown the person's sign-in, and then nothing of the person's sign-ins is drawn.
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
     * @param  TokenChoices  $choices  What each token can do, in words.
     */
    public function __construct(
        private ApiPool $pool,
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
     * Ask, in the request's pool, for each later page the address asks for, where the person's read offers
     * its include. It sends nothing.
     *
     * @param  PersonPageRecord  $record  The person, read with the first pages.
     * @param  string  $personId  The person.
     * @param  ?string  $sessionsCursor  The cursor of the page of sessions asked for; null for the first.
     * @param  ?string  $tokensCursor  The cursor of the page of tokens asked for; null for the first.
     */
    public function ask(PersonPageRecord $record, string $personId, ?string $sessionsCursor, ?string $tokensCursor): AskedSignIns
    {
        return new AskedSignIns(
            $sessionsCursor !== null && $record->offers(PersonInclude::SignInSessions) ? $this->pool->listSignInSessions($personId, $sessionsCursor, returnTotalSize: true) : null,
            $tokensCursor !== null && $record->offers(PersonInclude::PersonalTokens) ? $this->pool->listPersonalTokens($personId, $tokensCursor, returnTotalSize: true) : null,
        );
    }

    /**
     * The person's sign-in sessions and personal tokens, from their read and what {@see self::ask()} asked;
     * the words of the choices are read here where a token is limited.
     *
     * @param  PersonPageRecord  $record  The person, read with the first pages.
     * @param  AskedSignIns  $asked  The later pages asked.
     * @param  ?string  $readerId  The admin reading, whose list of the choices gives a token's words; null where it cannot be read.
     * @return array{sessions: SignInSessionList|ShownRefusal, tokens: PersonalTokenList|ShownRefusal, choices: TokenChoiceWords}|null Null where the admin is not shown the person's sign-in.
     */
    public function drawn(PersonPageRecord $record, AskedSignIns $asked, ?string $readerId): ?array
    {
        $person = $record->person();
        if (! $person instanceof Person || self::notShown($asked->sessions?->answer()) || self::notShown($asked->tokens?->answer())) {
            return null;
        }
        $sessions = $record->listed(PersonInclude::SignInSessions, $person->included?->signInSessions, $asked->sessions, 'listSignInSessions');
        $tokens = $record->listed(PersonInclude::PersonalTokens, $person->included?->personalTokens, $asked->tokens, 'listPersonalTokens');
        if ($sessions === null || $tokens === null) {
            return null;
        }
        $choices = $tokens instanceof PersonalTokenList && $readerId !== null
            ? $this->choices->wordsFor($readerId, array_map(static fn (PersonalToken $token): array => $token->scopes, $tokens->items))
            : new TokenChoiceWords([]);

        return ['sessions' => $sessions, 'tokens' => $tokens, 'choices' => $choices];
    }

    /**
     * Whether a read was answered not found or refused at the records: the admin is not shown the person's sign-in.
     *
     * @param  ?object  $answer  The API's answer; null where nothing was asked.
     */
    private static function notShown(?object $answer): bool
    {
        return $answer instanceof Refusal && in_array($answer->error->code, [RefusalCode::NotFound->value, RefusalCode::PermissionMissing->value], true);
    }
}
