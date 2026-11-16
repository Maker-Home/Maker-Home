<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\SignIn\Reauthentication;
use App\Services\Contract\DeclaredTypes;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * What a reauthentication is about to allow, in the server's own words (docs/design.md SEC-59): the summary
 * the operation's controller declares, which is also the operation's summary in the contract, and the
 * records it was asked for. The client that asked has no say in the words.
 *
 * A record is named by its id, unless the part that owns its type of path record gives words for it, so
 * the reauthentication's page can say what it is about: the amount and the person of a payout of credit. A part
 * gives them from its service provider's `boot()`, by the name of the path parameter, read from the record
 * as stored and never from what the client sent. It gives them once the registry is first built, never by
 * building it at boot, since the registry reads sign-in sessions and the server must boot before it can
 * reach them:
 *
 *     $this->app->afterResolving(ReauthenticationWords::class, fn (ReauthenticationWords $words) => $words->describe('creditPayoutOrderId', fn (string $id, Caller $caller): ?string => ...));
 *
 * Anyone signed in can ask for a reauthentication naming any id, so a describer is handed the person the reauthentication is
 * for, as a caller on the sign-in session that asked, and every describer keeps one rule: it gives words
 * only where the permission function says that caller may do the operation on that record and may be given
 * every person and every amount the words name. Otherwise it answers null, exactly as it does for an id
 * that names nothing, so the page names the record by its id for both and tells nobody whether the id is
 * a record's (SEC-10, R129). Where the reauthentication's session or person is gone, no describer is asked.
 *
 * One per process, so what the parts gave is kept.
 */
#[Singleton]
final class ReauthenticationWords
{
    /** @var array<string, Closure(string, Caller): ?string> The words of a record, by its path parameter. */
    private array $describers = [];

    /**
     * @param  Router  $router  The operations.
     * @param  OperationDeclarations  $operations  Tells an operation by its id.
     * @param  DeclaredTypes  $docs  Reads a controller's summary.
     * @param  SignInSessions  $sessions  The session that asked for a reauthentication.
     * @param  SignInAccounts  $accounts  The person a reauthentication is for, while they may sign in.
     */
    public function __construct(
        private readonly Router $router,
        private readonly OperationDeclarations $operations,
        private readonly DeclaredTypes $docs,
        private readonly SignInSessions $sessions,
        private readonly SignInAccounts $accounts,
    ) {}

    /**
     * Give the words of the records one path parameter names.
     *
     * @param  string  $parameter  The path parameter, as the path writes it: `creditPayoutOrderId`.
     * @param  Closure(string, Caller): ?string  $words  The words of the record with that public id for the person
     *                                                   the reauthentication is for; null to name it by its id, as for an
     *                                                   id that names nothing.
     *
     * @throws \LogicException When the parameter has words already.
     */
    public function describe(string $parameter, Closure $words): void
    {
        if (isset($this->describers[$parameter])) {
            throw new \LogicException("The records of {$parameter} have words already: one part owns a path record.");
        }
        $this->describers[$parameter] = $words;
    }

    /**
     * The action a reauthentication is for, as one sentence.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     */
    public function action(Reauthentication $reauthentication): string
    {
        $route = $this->routeOf($reauthentication);
        $controller = $route?->getControllerClass();
        if ($controller !== null && class_exists($controller)) {
            $summary = $this->docs->summary(new \ReflectionClass($controller));
            if ($summary !== null) {
                return $summary.'.';
            }
        }

        return 'An action that asks you to prove who you are again.';
    }

    /**
     * The records it is for, each in its part's words or by its id; empty for an action on no one record.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     * @return list<string>
     */
    public function records(Reauthentication $reauthentication): array
    {
        $parameters = $this->routeOf($reauthentication)?->parameterNames() ?? [];
        $caller = $this->callerOf($reauthentication);
        $records = [];
        foreach ($reauthentication->record_ids as $index => $id) {
            $describer = $this->describers[$parameters[$index] ?? ''] ?? null;
            $records[] = ($describer === null || $caller === null ? null : $describer($id, $caller)) ?? $id;
        }

        return $records;
    }

    /**
     * The person a reauthentication is for, as a caller on the sign-in session that asked for it, with the scope that
     * session's type gives its tokens; null where the session or a person who may sign in is not there, or
     * the session is neither a browser's nor a personal token's, since no other type asks for a reauthentication.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     */
    private function callerOf(Reauthentication $reauthentication): ?Caller
    {
        $session = $this->sessions->findByRowKey($reauthentication->sign_in_session_id);
        $person = $session === null ? null : $this->accounts->ofReauthentication($reauthentication);
        if ($session === null || $person === null) {
            return null;
        }
        $personal = $session->isPersonalToken();
        if (! $personal && ! $session->isBrowser()) {
            return null;
        }

        return new Caller(
            $personal ? CredentialType::PersonalToken : CredentialType::Token,
            $person->publicId(),
            $session->publicId(),
            [$personal ? TokenScope::PersonalToken : TokenScope::Everything],
        );
    }

    /**
     * The route of the operation a reauthentication is for; null where no operation has its id.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     */
    private function routeOf(Reauthentication $reauthentication): ?Route
    {
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $controller = $route->getControllerClass();
            if ($controller !== null && class_exists($controller) && $this->operations->isOperation($route) && $this->operations->operationId($route) === $reauthentication->operation) {
                return $route;
            }
        }

        return null;
    }
}
