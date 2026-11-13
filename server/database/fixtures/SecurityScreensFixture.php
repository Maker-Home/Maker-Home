<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\RateLimits\BlockedAddress;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\RateLimits\BlockedAddresses;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\RateLimits\IpRange;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use PragmaRX\Google2FA\Google2FA;

/**
 * What the browser specs of the admin screens for roles, keys, clients, sign-in sessions and rate
 * limits build on (docs/codingStandards.md, Browser tests): a system admin who signs in with a password
 * and an authenticator app, a member who signs in with a password alone, a role, a role held, a key and
 * a blocked address, each made through the services an operation calls. A client is the sign-in part's
 * own fixture's ({@see CallerFixture::client()}).
 *
 * The admin's app secret is answered so the spec can type the code the app would show, as the person's
 * phone works it out; it is a fixture's sample secret and never one a person holds. Every name and range
 * carries a random tail, so what one spec makes never meets what another made. The caller sets who is
 * acting, as with {@see PersonFixture}.
 */
final readonly class SecurityScreensFixture
{
    /** What the admin's authenticator app is called. */
    public const string AUTHENTICATOR_NAME = 'Sample phone';

    /**
     * @param  SignInPagesFixture  $signIns  People who sign in with a password.
     * @param  PersonFixture  $people  People who do not sign in.
     * @param  SystemAdmins  $systemAdmins  Gives the system admin role.
     * @param  SecondFactorService  $factors  Sets an authenticator app up.
     * @param  Google2FA  $codes  The code an app shows now.
     * @param  RoleService  $roles  Makes a role.
     * @param  RoleGrantService  $grants  Gives one.
     * @param  IntegrationKeyService  $keys  Makes a key.
     * @param  BlockedAddresses  $blocked  Blocks an address.
     * @param  RandomSource  $random  Each name's tail.
     * @param  ConnectionInterface  $database  The transaction a block is made in, as the operation's.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private PersonFixture $people,
        private SystemAdmins $systemAdmins,
        private SecondFactorService $factors,
        private Google2FA $codes,
        private RoleService $roles,
        private RoleGrantService $grants,
        private IntegrationKeyService $keys,
        private BlockedAddresses $blocked,
        private RandomSource $random,
        private ConnectionInterface $database,
    ) {}

    /**
     * A system admin who signs in with a password and proves a second factor with an authenticator app.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, authenticatorSecret: string}
     *
     * @throws \LogicException When the app is refused.
     */
    public function systemAdmin(string $password): array
    {
        $made = $this->signIns->withPassword($password);
        $this->systemAdmins->make($made['person']);
        $secret = $this->factors->newAuthenticator($made['person'])->secret;
        $setUp = $this->factors->setUpAuthenticator($made['person'], self::AUTHENTICATOR_NAME, $secret, $this->codes->oathTotp($secret, (int) $this->codes->getTimestamp()));
        if ($setUp instanceof Refusal) {
            throw new \LogicException('The fixture\'s authenticator app was refused: '.$setUp->devMessage);
        }

        return ['person' => $made['person'], 'address' => $made['address'], 'authenticatorSecret' => $secret];
    }

    /**
     * A member who signs in with a password and holds no role.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string}
     */
    public function member(string $password): array
    {
        return $this->signIns->withPassword($password);
    }

    /**
     * A role nobody holds: the view level in members and reports, none elsewhere.
     */
    public function role(): Role
    {
        return $this->roles->create($this->definition());
    }

    /**
     * A role held by a person, until it is ended.
     *
     * @return array{role: Role, person: Person, givenRole: RoleGrant}
     *
     * @throws \LogicException When the role is not given.
     */
    public function heldRole(): array
    {
        $role = $this->role();
        $person = $this->people->person();
        $given = $this->grants->give($person, $role, null, null);
        if ($given instanceof Refusal) {
            throw new \LogicException('The fixture\'s role was not given: '.$given->devMessage);
        }

        return ['role' => $role, 'person' => $person, 'givenRole' => $given];
    }

    /**
     * A general key that may view the roles, made by a new system admin: a general key holds only what
     * its maker still holds.
     */
    public function integrationKey(): IntegrationKey
    {
        $maker = $this->people->person();
        $this->systemAdmins->make($maker);

        return $this->keys->make('Sample key '.$this->tail(), [Permission::SystemRoleView], null, null, $maker->publicId())->key;
    }

    /**
     * A blocked address of the documentation range, until it is lifted.
     *
     * @throws \LogicException When the range is not one.
     */
    public function blockedAddress(): BlockedAddress
    {
        $range = IpRange::parse('198.51.100.'.$this->random->integer(1, 254).'/32') ?? throw new \LogicException('The fixture\'s range is not one.');

        $blockedBy = $this->people->person()->publicId();

        return $this->database->transaction(fn (): BlockedAddress => $this->blocked->block($range, 'Sample block '.$this->tail(), null, $blockedBy));
    }

    /**
     * The role the fixture makes, under a name of its own.
     */
    private function definition(): RoleDefinition
    {
        $levels = [];
        foreach (AreaLevels::everywhere(Level::None)->all() as $area => $level) {
            $levels[$area] = in_array($area, ['members', 'reports'], true) ? Level::View : $level;
        }

        return new RoleDefinition('Sample role '.$this->tail(), new AreaLevels($levels), []);
    }

    /**
     * A random tail for a name.
     */
    private function tail(): string
    {
        return bin2hex($this->random->bytes(4));
    }
}
