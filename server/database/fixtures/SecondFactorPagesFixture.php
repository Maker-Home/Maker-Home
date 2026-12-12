<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInSessionType;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Support\Api\Caller;
use App\Support\Refusal;
use PragmaRX\Google2FA\Google2FA;

/**
 * People with a second factor, for tests and for the browser stage (docs/design.md SEC-2, SEC-21, OPS-31):
 * built through the second factor part's own services. An authenticator app's secret and its recovery
 * codes are handed back once, as the pages show them, so a spec can make the codes the person's app would.
 *
 * The caller sets who is acting, as with {@see SignInPagesFixture}.
 */
final readonly class SecondFactorPagesFixture
{
    /**
     * @param  SignInPagesFixture  $signInPages  Makes a person with a password.
     * @param  SecondFactorService  $factors  Sets a factor up.
     * @param  SystemAdmins  $systemAdmins  Makes a system admin.
     * @param  SignInLinks  $links  Makes a set-up link.
     * @param  SignInAccounts  $accounts  Finds the person an address names.
     * @param  SignInSessionRepository  $sessions  Which of the person's sessions are live.
     * @param  RolePowers  $rolePowers  Whether a role's powers are live, the one decider.
     */
    public function __construct(
        private SignInPagesFixture $signInPages,
        private SecondFactorService $factors,
        private SystemAdmins $systemAdmins,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private SignInSessionRepository $sessions,
        private RolePowers $rolePowers,
    ) {}

    /**
     * A person with a password and an authenticator app set up.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, secret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the app cannot be set up.
     */
    public function withAuthenticator(string $password): array
    {
        $made = $this->signInPages->withPassword($password);
        $app = $this->authenticatorFor($made['person']);

        return [...$made, 'secret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }

    /**
     * An authenticator app set up for a person who has a password, with its secret and the person's
     * recovery codes, as the pages show them once. The app's code of the time step now is used up by the
     * set-up, so a spec types the next one, or a recovery code.
     *
     * @param  Person  $person  The person.
     * @return array{secret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the app cannot be set up.
     */
    public function authenticatorFor(Person $person): array
    {
        $secret = $this->factors->newAuthenticator($person)->secret;
        $setUp = $this->factors->setUpAuthenticator($person, 'Sample phone', $secret, (new Google2FA)->getCurrentOtp($secret));
        if ($setUp instanceof Refusal) {
            throw new \LogicException('The sample authenticator app is set up: '.$setUp->devMessage);
        }

        return ['secret' => $secret, 'recoveryCodes' => $setUp->recoveryCodes];
    }

    /**
     * A new system admin with no password and no second factor, and the path of their set-up link with its query, which carries its secret, as
     * the command line makes one.
     *
     * @return array{person: Person, address: string, link: string}
     */
    public function systemAdminWithSetUpLink(): array
    {
        $made = $this->signInPages->withoutPassword();
        $this->systemAdmins->grant($made['person']);
        $link = $this->links->issue($made['person'], LinkType::SetUp)->address;

        return [...$made, 'link' => (string) parse_url($link, PHP_URL_PATH).'?'.(string) parse_url($link, PHP_URL_QUERY)];
    }

    /**
     * Whether the roles of the person who signs in with an address are live in their newest browser's
     * sign-in session that is live, asked of the one decider ({@see RolePowers}) for a caller who came
     * with that session's token, as an operation would ask it.
     *
     * @param  string  $address  Their sign-in address.
     */
    public function rolePowersLive(string $address): bool
    {
        $person = $this->accounts->byAddress($address);
        if ($person === null) {
            return false;
        }
        foreach ((new SignInSession)->newQuery()->where('person_id', $person->id)->where('type', SignInSessionType::Browser->value)->whereNull('ended_at')->orderByDesc('id')->get() as $session) {
            if ($this->sessions->isLive($session)) {
                return $this->rolePowers->isLive(new Caller(CredentialType::Token, $person->publicId(), $session->publicId(), [TokenScope::Everything]));
            }
        }

        return false;
    }

    /**
     * Lapse the role powers of the person who signs in with an address, now, in every live browser's
     * session of theirs, as `mh dev lapse-role-powers` does and through the same service, so a spec can
     * walk the second factor given again without waiting out the timers.
     *
     * @param  string  $address  Their sign-in address.
     * @return int How many sessions; 0 for an address nobody signs in with.
     */
    public function lapseRolePowers(string $address): int
    {
        $person = $this->accounts->byAddress($address);

        return $person === null ? 0 : $this->sessions->expireRolePowers($person);
    }
}
