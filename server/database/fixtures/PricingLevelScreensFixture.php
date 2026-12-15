<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Sessions\ProgramType;
use App\Models\Items\Item;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Items\Items;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Programs\Programs;
use App\Support\ActedBy;
use App\Support\Items\ItemPriceInput;
use App\Support\Items\NewItem;
use App\Support\Permissions\RoleDefinition;
use App\Support\Programs\NewProgram;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelInput;
use Psr\Clock\ClockInterface;

/**
 * What the browser spec of pricing levels builds on (docs/codingStandards.md, Browser tests; docs/design.md
 * EVT-43, EVT-44, EVT-45): an admin who signs in with a password and an authenticator app and holds a role
 * of their own that manages events, and so programs, and items, so the program's Edit offers every item; a
 * program of one pricing level, with a member's price of 20 and a nonmember's of 35, and a session of it three
 * days from now; an item sold once that the Store does not show; and members in good standing, each with a
 * saved card where the development payment plugin is on the machine ({@see MemberRegisterScreensFixture})
 * and a personal token, with which the spec reads back what was stored as the member themself would.
 *
 * Everything is made through the parts' services and named with the caller's word, so what one run makes
 * never meets what another made. The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class PricingLevelScreensFixture
{
    /** How many days from now the session is held. */
    private const int DAYS_AHEAD = 3;

    /**
     * @param  SignInPagesFixture  $signIns  Makes the admin, who signs in with a password.
     * @param  SecondFactorPagesFixture  $secondFactors  Sets the admin's authenticator app up.
     * @param  RoleService  $roles  Makes the admin's role.
     * @param  RoleGrantService  $grants  Gives it.
     * @param  AreaFixture  $areas  The session's area.
     * @param  CategoryFixture  $categories  Its category.
     * @param  ProgramFixture  $programs  Makes the program.
     * @param  Programs  $programsPart  Answers the program's facts.
     * @param  SessionFixture  $sessions  Makes the class and the amounts.
     * @param  Items  $items  Makes the item.
     * @param  MemberRegisterScreensFixture  $members  Makes a member with a saved card.
     * @param  CallerFixture  $callers  Gives a member a personal token.
     * @param  ClockInterface  $clock  Now, from which the class is placed.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private SecondFactorPagesFixture $secondFactors,
        private RoleService $roles,
        private RoleGrantService $grants,
        private AreaFixture $areas,
        private CategoryFixture $categories,
        private ProgramFixture $programs,
        private Programs $programsPart,
        private SessionFixture $sessions,
        private Items $items,
        private MemberRegisterScreensFixture $members,
        private CallerFixture $callers,
        private ClockInterface $clock,
    ) {}

    /**
     * An admin who manages sessions, programs among them, and items, and nothing else. The app's secret and
     * the recovery codes are answered so a spec can give the second factor.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, role: Role, authenticatorSecret: string, recoveryCodes: list<string>}
     *
     * @throws \LogicException When the role cannot be given, which only a broken install can cause.
     */
    public function admin(string $password): array
    {
        $signIn = $this->signIns->withPassword($password);
        $permissions = [...AreaPermissions::every(Area::Events), Permission::MembersItemCreate, Permission::MembersItemEdit];
        $role = $this->roles->create(new RoleDefinition('Pricing level screens '.$signIn['person']->public_id, $permissions));
        if ($this->grants->grantRole($signIn['person'], $role, null, ActedBy::system()) instanceof Refusal) {
            throw new \LogicException('A new role is given to a new person.');
        }
        $app = $this->secondFactors->authenticatorFor($signIn['person']);

        return ['person' => $signIn['person'], 'address' => $signIn['address'], 'role' => $role, 'authenticatorSecret' => $app['secret'], 'recoveryCodes' => $app['recoveryCodes']];
    }

    /**
     * A program of one pricing level, unnamed, at a member's price of 20 and a nonmember's of 35, with no
     * materials fee, eight seats and no change of option allowed, named "{word} program"; a session of it,
     * which takes the program's name, three days from now at 18:00, in an area and a category of its own, asking no
     * agreement; and an item sold once at 15 to members in good standing, "{word} kit", which the Store
     * does not show.
     *
     * @param  string  $word  The caller's own word, which names everything made.
     * @return array{program: Program, event: Session, item: Item}
     *
     * @throws \LogicException When a part refuses what is made.
     */
    public function classWithItem(string $word): array
    {
        $program = $this->programs->program(new NewProgram("{$word} program", 'A sample class.', [new PricingLevelInput(null, null, null, $this->sessions->money(2000), $this->sessions->money(3500), null, null)], 7200, 8, [], ProgramType::ClassProgram));
        $details = $this->programsPart->find($program->public_id) ?? throw new \LogicException('The program is not on record.');
        $start = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->setTime(18, 0)->modify('+'.self::DAYS_AHEAD.' days');
        $session = $this->sessions->event("{$word} class", [$this->categories->category("{$word} classes")], SessionFixture::area($this->areas->area("{$word} area")), $start, ['programId' => $details->id]);
        $item = $this->items->create(new NewItem("{$word} kit", [new ItemPriceInput(ItemPriceTerm::Once, 1500)], false, ItemTakenBy::MembersInGoodStanding, 0, true, 30, shownInStore: false));
        if ($item instanceof Refusal) {
            throw new \LogicException("The item was refused: {$item->code->value}, {$item->devMessage}");
        }

        return ['program' => $program, 'event' => $session, 'item' => $item];
    }

    /**
     * A member who signs in with a password and holds a membership in good standing today, with a saved
     * card where the development payment plugin is on this machine, and a personal token that may do
     * everything they may.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, membership: Membership, card: bool, token: string}
     */
    public function member(string $password): array
    {
        $member = $this->members->member($password);

        return [...$member, 'token' => $this->callers->withPersonalToken($member['person'])['token']];
    }
}
