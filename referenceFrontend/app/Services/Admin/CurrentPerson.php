<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\SignIn\SignedInSession;
use Psr\Log\LoggerInterface;

/**
 * Who is signed in, and what the API says they may do (docs/design.md R580, PRM-8, PRM-11): the one read
 * of who is calling, `readCurrentToken`, gives the person's id, name, sign-in address and whether they
 * have a picture, and the permission keys they hold, so a page's frame asks nothing else about the caller. The admin menu offers
 * a screen by these answers, and nothing here decides what a person may do: a screen still asks the API,
 * which refuses what the person may not.
 *
 * One instance serves one request, so the token is asked for once in a request and never kept past it
 * (SEC-62): a change of role shows on the next page. Nobody signed in, a refusal or an answer the client
 * cannot read is no person and no permissions; a refusal is told in the log.
 */
final class CurrentPerson
{
    /** Whether the token in use has been read in this request. */
    private bool $tokenRead = false;

    /** The token in use as the API answered it, once read; null for nobody signed in or an answer that cannot be read. */
    private CurrentToken|Refusal|null $token = null;

    /** Whether a refusal of the token has been told in the log in this request. */
    private bool $refusalTold = false;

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
     * The signed-in person's name, as the read of who is calling answers it.
     *
     * @return ?string Null when nobody is signed in or the API did not answer who.
     */
    public function name(): ?string
    {
        $token = $this->token();

        return $token instanceof CurrentToken ? $token->personName : null;
    }

    /**
     * The address the signed-in person signs in with, as the read of who is calling answers it.
     *
     * @return ?string Null when nobody is signed in, the API did not answer who, or they have none.
     */
    public function signInAddress(): ?string
    {
        $token = $this->token();

        return $token instanceof CurrentToken ? $token->signInAddress : null;
    }

    /**
     * What tells one picture of the signed-in person from another, for the address the account mark draws
     * it from: a short hash of who they are and when the picture on file was kept, as the read of who is
     * calling answers them, so a changed picture, or another person's, is a new address.
     *
     * @return ?string Null when nobody is signed in, the API did not answer who, or they have no picture.
     */
    public function photoVersion(): ?string
    {
        $token = $this->token();
        if (! $token instanceof CurrentToken || ! $token->hasPhoto || $token->photoKeptAt === null) {
            return null;
        }

        return substr(hash('sha256', $token->personId.'|'.$token->photoKeptAt->format('Y-m-d\TH:i:s.uP')), 0, 16);
    }

    /**
     * The permission keys the person holds now, as the read of who is calling answers them.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        $token = $this->token();
        if ($token instanceof Refusal && ! $this->refusalTold) {
            $this->refusalTold = true;
            $this->log->info('The person\'s permissions could not be read, so no admin screen that needs one is offered', ['operation' => 'readCurrentToken', 'why' => $token->error->code]);
        }

        return $token instanceof CurrentToken ? $token->permissionsHeld : [];
    }

    /**
     * Whether the person holds a permission beyond what their standing gives: one the catalogue does not
     * mark as held in good standing, so one only a role gives (docs/design.md PRM-11, DIR-2). A member in
     * good standing who holds no role holds the website directory's search, and nothing that leads to the admin
     * pages.
     */
    public function holdsRolePermission(): bool
    {
        foreach ($this->permissions() as $held) {
            $permission = PermissionKey::tryFrom($held);
            if ($permission === null || ! $permission->heldInGoodStanding()) {
                return true;
            }
        }

        return false;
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
