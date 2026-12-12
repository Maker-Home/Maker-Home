<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\HookAnnouncer;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignIn\SignInSessionType;
use App\Http\Middleware\ChangesCredentials;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\Api\Caller;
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
     * @param  SignInSessionRepository  $sessions  Ends a token's session.
     * @param  CursorPager  $pager  Pages the list.
     * @param  PersonalTokenScopesColumn  $scopesColumn  Whether a token's record keeps its choice yet.
     * @param  HookAnnouncer  $hooks  Announces each token revoked.
     * @param  BatchVisibility  $visible  Whose sign-in the caller is shown, for the list of every token.
     * @param  RecordAuthorization  $authorization  Whether the caller is shown everyone's sign-in, for the list of every token.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private ClientService $clients,
        private SignInSessionRepository $sessions,
        private CursorPager $pager,
        private PersonalTokenScopesColumn $scopesColumn,
        private HookAnnouncer $hooks,
        private BatchVisibility $visible,
        private RecordAuthorization $authorization,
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
     * One page of a person's personal tokens that have not ended, the newest first, each with its person.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<SignInSession>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        return $this->pageOf($this->live()->where('person_id', $person->id), $page);
    }

    /**
     * One page of every personal token that has not ended, the newest first, each with its person, kept
     * to the people whose sign-in the caller is shown (SEC-10): the tokens of anyone else are left out
     * before the list is paged, so its pages and cursors count nobody else. A caller shown everyone's
     * sign-in, as the permission function answers once, is given the page with no list of people to keep
     * to, so what it costs does not grow with the people who hold a token. Any other caller's page costs a
     * fixed number of statements however many rows it holds: the people who hold a live token, what the
     * caller sees of them, the page, and its people.
     *
     * @param  ?string  $personId  Only this person's tokens, by their public id; null for everyone's. An id
     *                             that names nobody, or a person the caller is not shown, gives an empty page.
     * @param  PageRequest  $page  The page asked for.
     * @param  Caller  $caller  Who asks.
     * @return Page<SignInSession>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function pageOfEveryone(?string $personId, PageRequest $page, Caller $caller): Page|Refusal
    {
        if ($this->authorization->checkAllRecordsUnstamped($caller, VisibilityClass::Private->getVisibilityPermission()) === true) {
            $tokens = $this->live();
            if ($personId !== null) {
                $tokens->whereIn('person_id', Person::query()->select('id')->where('public_id', $personId));
            }

            return $this->pageOf($tokens, $page);
        }
        $holders = Person::query()->whereIn('id', $this->live()->select('person_id'));
        if ($personId !== null) {
            $holders->where('public_id', $personId);
        }
        $people = array_values($holders->get()->all());
        $seen = $people === [] ? [] : $this->visible->listVisibleClasses($caller, $people);
        $shown = array_values(array_map(
            static fn (Person $person): int => $person->id,
            array_filter($people, static fn (Person $person): bool => in_array(VisibilityClass::Private, $seen[$person->public_id] ?? [], true)),
        ));

        return $this->pageOf($this->live()->whereIn('person_id', $shown), $page);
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
     * The personal tokens that are live now: not ended, not revoked and not past their end. The one
     * condition both lists keep, so they never differ.
     *
     * @return Builder<SignInSession>
     */
    private function live(): Builder
    {
        return SignInSession::query()->where('type', SignInSessionType::PersonalToken->value)->whereNull('ended_at')
            ->where('expires_at', '>', $this->now()->format(SignInSessionService::MOMENT_FORMAT));
    }

    /**
     * One page of some live tokens, the newest first, each with its person read for the whole page at once.
     *
     * @param  Builder<SignInSession>  $tokens  The tokens.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<SignInSession>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    private function pageOf(Builder $tokens, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $tokens->with('person')->orderByDesc('id');

        /** @var Page<SignInSession>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
