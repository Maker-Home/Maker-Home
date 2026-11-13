<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\PermissionKey;
use App\ApiClient\PersonPermission;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\SignIn\SignedInSession;
use Psr\Log\LoggerInterface;

/**
 * Who is signed in, and what the API says they may do (docs/design.md PRM-8, PRM-11): the person's id
 * from the token in use, and their permissions as `listPersonPermissions` answers them. The admin menu
 * offers a screen by these answers, and nothing here decides what a person may do: a screen still asks
 * the API, which refuses what the person may not.
 *
 * One instance serves one request, so each answer is asked for once in a request and never kept past
 * it: a change of role shows on the next page. Nobody signed in, a refusal or an answer the client
 * cannot read is no person and no permissions; a refusal is told in the log.
 */
final class CurrentPerson
{
    /** The most pages of permissions read; the catalogue has far fewer than this many times a page. */
    private const int MOST_PAGES = 10;

    /** The page asked for, as large as a list gives (SEC-48). */
    private const int PAGE_SIZE = 200;

    /** Whether the token in use has been read in this request. */
    private bool $tokenRead = false;

    /** The token in use as the API answered it, once read; null for nobody signed in or an answer that cannot be read. */
    private CurrentToken|Refusal|null $token = null;

    /** @var ?list<string> The person's permission keys, once asked for. */
    private ?array $held = null;

    /**
     * @param  ApiClient  $api  The API.
     * @param  SignedInSession  $session  Whether anyone is signed in.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly SignedInSession $session,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * What the API holds about the token in use (`readCurrentToken`): whose it is and its sign-in session.
     *
     * @return CurrentToken|Refusal|null Null when nobody is signed in or the answer cannot be read.
     */
    public function token(): CurrentToken|Refusal|null
    {
        if ($this->tokenRead) {
            return $this->token;
        }
        $this->tokenRead = true;
        if (! $this->session->isSignedIn()) {
            return null;
        }
        try {
            $this->token = $this->api->readCurrentToken();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The token in use could not be read', ['reason' => $failure->getMessage()]);
        }

        return $this->token;
    }

    /**
     * The signed-in person's id.
     *
     * @return ?string Null when nobody is signed in or the API did not answer who.
     */
    public function id(): ?string
    {
        $token = $this->token();

        return $token instanceof CurrentToken ? $token->personId : null;
    }

    /**
     * The permission keys the person holds now, as the API answers them.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        if ($this->held !== null) {
            return $this->held;
        }
        $this->held = [];
        $token = $this->token();
        if ($token instanceof Refusal) {
            return $this->nothing('readCurrentToken', $token->error->code);
        }
        if ($token === null) {
            return $this->held;
        }
        $cursor = null;
        try {
            for ($page = 0; $page < self::MOST_PAGES; $page++) {
                $list = $this->api->listPersonPermissions($token->personId, $cursor, self::PAGE_SIZE);
                if ($list instanceof Refusal) {
                    return $this->nothing('listPersonPermissions', $list->error->code);
                }
                $this->held = [...$this->held, ...array_map(static fn (PersonPermission $held): string => $held->permission, $list->items)];
                $cursor = $list->nextCursor;
                if ($cursor === null) {
                    break;
                }
            }
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The person\'s permissions could not be read', ['reason' => $failure->getMessage()]);
        }

        return $this->held;
    }

    /**
     * Nothing held, with why in the log.
     *
     * @param  string  $operation  The operation that did not answer with the permissions.
     * @param  string  $why  Its refusal's code.
     * @return list<string>
     */
    private function nothing(string $operation, string $why): array
    {
        $this->log->info('The person\'s permissions could not be read, so no admin screen that needs one is offered', ['operation' => $operation, 'why' => $why]);
        $this->held = [];

        return $this->held;
    }

    /**
     * Whether the API says the person holds a permission.
     *
     * @param  PermissionKey  $permission  The permission.
     */
    public function holds(PermissionKey $permission): bool
    {
        return in_array($permission->value, $this->permissions(), true);
    }
}
