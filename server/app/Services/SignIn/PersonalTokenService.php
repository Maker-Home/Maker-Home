<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignIn\SignInSessionType;
use App\Http\Middleware\ChangesCredentials;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignIn\MadePersonalToken;
use App\Support\SignIn\SignInSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * Personal tokens (docs/design.md API-18, D128, R52, D177): the one place a member's token for their
 * own scripts is made, found, listed and revoked.
 *
 * Each is Passport's personal access token, issued on a sign-in session of its own type, whose public id
 * is the token's id. It carries the scope everything, as a browser's token does, since it is an extension
 * of its person's own sign-in (API-18), or the entries its person chose for it as it was made, which its record
 * keeps and no operation changes after: it does what its person may do at each call, within that choice, and
 * stands for a reauthentication, and only the operations that change how its person signs in or make a credential shut it
 * out ({@see ChangesCredentials}). It has an end read from the setting when it is
 * made; the token's own end and its session's are the same moment. It works while its session is live, so
 * not while the person is suspended. The member's signing out everywhere, or a change of password, leaves
 * it; revoking it, a suspension, a merge away and the command that signs everyone out end it.
 */
final readonly class PersonalTokenService
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How long a token lasts.
     * @param  ClientService  $clients  The client personal tokens are issued through.
     * @param  SignInSessions  $sessions  Ends a token's session.
     * @param  CursorPager  $pager  Pages the list.
     * @param  PersonalTokenScopesColumn  $scopesColumn  Whether a token's record keeps its choice yet.
     * @param  HookAnnouncer  $hooks  Announces each token revoked.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private ClientService $clients,
        private SignInSessions $sessions,
        private CursorPager $pager,
        private PersonalTokenScopesColumn $scopesColumn,
        private HookAnnouncer $hooks,
    ) {}

    /**
     * Make a personal token for a person, inside the caller's transaction when one is open.
     *
     * @param  Person  $person  The member, who stands.
     * @param  string  $name  What the member calls it.
     * @param  string  $address  The caller's address.
     * @param  list<TokenScope>  $scopes  What it may do: everything, or the entries of the choice as they are
     *                                    kept ({@see PersonalTokenScopes::chosen()}).
     *
     * @throws \LogicException When a narrowed token is asked for while its record cannot keep the choice.
     */
    public function make(Person $person, string $name, string $address, array $scopes = [TokenScope::Everything]): MadePersonalToken
    {
        $kept = $this->scopesColumn->isThere();
        if (! $kept && $scopes !== [TokenScope::Everything]) {
            throw new \LogicException('A narrowed personal token is refused while sign_in_sessions.scopes is pending.');
        }
        $values = array_map(static fn (TokenScope $scope): string => $scope->value, $scopes);

        return $this->connections->connection()->transaction(function () use ($person, $name, $address, $kept, $values): MadePersonalToken {
            $this->clients->personalAccessClient();
            $session = new SignInSession([
                'person_id' => $person->id,
                'type' => SignInSessionType::PersonalToken,
                'name' => $name,
                'device' => SignInSessionService::PERSONAL_TOKEN_DEVICE,
                'made_from_address' => $address,
                'password_proven_at' => null,
                'emailed_link_proven_at' => null,
                'authenticator_code_proven_at' => null,
                'passkey_proven_at' => null,
                'development_sign_in_proven_at' => null,
                'expires_at' => $this->now()->addSeconds($this->settings->integer(SignInSettings::PERSONAL_TOKEN_SECONDS)),
                'ended_at' => null,
                'end_reason' => null,
                'address' => null,
                ...($kept ? ['scopes' => $values] : []),
            ]);
            $session->save();
            $session->setRelation('person', $person);

            return new MadePersonalToken($session, $session->createToken($name, $values)->accessToken);
        });
    }

    /**
     * A person's personal token that is live, by its id.
     *
     * @param  Person  $person  The person whose token it must be.
     * @param  string  $publicId  The token's id as it arrived.
     */
    public function find(Person $person, string $publicId): ?SignInSession
    {
        if (! PublicId::fromText($publicId) instanceof PublicId) {
            return null;
        }
        $session = $this->ofPerson($person)->where('public_id', $publicId)->first();

        return $session !== null && $this->sessions->isLive($session) ? $session : null;
    }

    /**
     * The names of personal tokens by their ids, in one statement however many: a token revoked or ended
     * is named still, so the audit trail can say which token did what after it was revoked (API-18). An
     * id that names no personal token is left out.
     *
     * @param  list<string>  $publicIds  The tokens' ids.
     * @return array<string, string> Each token's name, by its id.
     */
    public function names(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $names = [];
        $rows = SignInSession::query()->where('type', SignInSessionType::PersonalToken->value)
            ->whereIn('public_id', array_values(array_unique($publicIds)))->toBase()->get(['public_id', 'name']);
        foreach ($rows as $row) {
            /** @var object{public_id: string, name: ?string} $row */
            if ($row->name !== null) {
                $names[$row->public_id] = $row->name;
            }
        }

        return $names;
    }

    /**
     * One page of a person's personal tokens that have not ended, the newest first.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<SignInSession>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->ofPerson($person)->where('expires_at', '>', $this->now()->format(SignInSessionService::MOMENT_FORMAT))
            ->orderByDesc('id');

        /** @var Page<SignInSession>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Revoke a personal token: it stops working at once, and the revoking is announced in the same
     * transaction, so its person is told when someone else revoked it, and whether a person or an
     * integration key did (API-18).
     *
     * @param  Person  $person  The token's person.
     * @param  SignInSession  $token  The token's session.
     * @param  ?PublicId  $byPersonId  The person who revoked it, through any token of theirs; null for an
     *                                 integration key alone.
     */
    public function revoke(Person $person, SignInSession $token, ?PublicId $byPersonId): void
    {
        $this->connections->connection()->transaction(function () use ($person, $token, $byPersonId): void {
            $this->sessions->end($token, SignInSessionEnd::Revoked);
            $this->hooks->announce(HookName::PersonalTokenRevoked, [
                'personId' => $person->public_id,
                'personalTokenId' => $token->public_id,
                'byAnother' => $byPersonId?->value !== $person->public_id,
                'byIntegrationKey' => $byPersonId === null,
            ]);
        });
    }

    /**
     * A person's personal tokens that have not ended.
     *
     * @param  Person  $person  The person.
     * @return Builder<SignInSession>
     */
    private function ofPerson(Person $person): Builder
    {
        return SignInSession::query()->where('person_id', $person->id)
            ->where('type', SignInSessionType::PersonalToken->value)->whereNull('ended_at');
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
