<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\RandomSource;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Enums\People\SignInAddressResult;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesAddresses;

/**
 * People who can sign in on the sign-in pages, and their links, for tests and for the browser stage
 * (docs/codingStandards.md, Tests): built through the sign-in pages' own services. A link is made as the
 * pages make one, and its address is handed back once, as a message would carry it, so a spec can open
 * what a person's mailbox would hold; a new link leaves any older one working, as on the pages.
 *
 * A link can also be handed back as it lands on a first-party frontend (SEC-20): the same secret, in the
 * same query field, at the frontend's path for a link ({@see SignInPagesAddresses::FRONTEND_LINK}), or for
 * a reauthentication's link at {@see SignInPagesAddresses::FRONTEND_REAUTHENTICATION_LINK}. Only the path and the query are
 * answered, so a spec opens it on the frontend it drives. A reauthentication's link is made for the reauthentication the
 * person's browser asked last and that still waits: the frontend keeps a reauthentication's id on its own server and
 * no page shows it, so the fixture reads which reauthentication that is from the stored reauthentications, and makes the link through
 * the pages' own service, as the operation that sends one does.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class SignInPagesFixture
{
    /**
     * @param  PersonFixture  $people  Makes the people.
     * @param  SignInAddressRepository  $signInAddresses  Their sign-in addresses.
     * @param  Passwords  $passwords  Sets a password.
     * @param  SignInLinks  $links  Makes a link.
     * @param  SignInAccounts  $accounts  Finds the person an address names.
     * @param  SystemAdmins  $systemAdmins  Gives the system admin role.
     * @param  ReauthenticationRepository  $reauthentications  The reauthentication a reauthentication's link is for.
     * @param  RandomSource  $random  The tail of a changed address.
     */
    public function __construct(
        private PersonFixture $people,
        private SignInAddressRepository $signInAddresses,
        private Passwords $passwords,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private SystemAdmins $systemAdmins,
        private ReauthenticationRepository $reauthentications,
        private RandomSource $random,
    ) {}

    /**
     * A person with a sign-in address and a password.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string}
     */
    public function withPassword(string $password): array
    {
        $person = $this->people->withSignIn();
        $this->passwords->set($person, $password);

        return ['person' => $person, 'address' => $this->addressOf($person)];
    }

    /**
     * A person with a sign-in address and no password yet, as the command line makes an admin.
     *
     * @return array{person: Person, address: string}
     */
    public function withoutPassword(): array
    {
        $person = $this->people->withSignIn();

        return ['person' => $person, 'address' => $this->addressOf($person)];
    }

    /**
     * A system admin who signs in with a password and has no second factor yet, as a role holder is
     * before their first set-up: their role's powers are not live until they set one up (SEC-2).
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string}
     */
    public function systemAdminWithoutSecondFactor(string $password): array
    {
        $made = $this->withPassword($password);
        $this->systemAdmins->grant($made['person']);

        return $made;
    }

    /**
     * A person with a password who has just changed their own sign-in address, so the undo of that
     * change can still be pressed from the address it replaced and a further change of their own is
     * refused until then (MEM-21, R95).
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, earlierAddress: string}
     *
     * @throws \LogicException When the new address is somehow not given.
     */
    public function withOwnAddressChanged(string $password): array
    {
        $made = $this->withPassword($password);
        $address = 'changed-'.bin2hex($this->random->bytes(4)).'@example.org';
        if ($this->signInAddresses->changeOwnAddress($made['person'], $address) !== SignInAddressResult::Changed) {
            throw new \LogicException('The sample person\'s own change of address was not made.');
        }

        return ['person' => $made['person'], 'address' => $address, 'earlierAddress' => $made['address']];
    }

    /**
     * The path of a new link for the person who signs in with an address, with the query that carries its
     * secret, as its message would carry it.
     *
     * @param  string  $address  The person's sign-in address.
     * @param  string  $type  `signIn`, `setUp` or `reset`.
     * @param  bool  $onFrontend  Whether it is the path where the link lands on a first-party frontend,
     *                            as one asked through that frontend does; the server's own otherwise.
     *
     * @throws \InvalidArgumentException For an address nobody signs in with, or another type.
     */
    public function link(string $address, string $type = 'signIn', bool $onFrontend = false): string
    {
        $person = $this->accounts->byAddress($address);
        $linkType = LinkType::tryFrom($type);
        if ($person === null || ! in_array($linkType, [LinkType::SignIn, LinkType::SetUp, LinkType::Reset], true)) {
            throw new \InvalidArgumentException('A link is made for an address a person signs in with, of a type that goes to it alone.');
        }

        $link = $this->links->issue($person, $linkType)->address;

        return ($onFrontend ? SignInPagesAddresses::FRONTEND_LINK : (string) parse_url($link, PHP_URL_PATH)).'?'.(string) parse_url($link, PHP_URL_QUERY);
    }

    /**
     * The path where a new link for a reauthentication lands on a first-party frontend, with the query that
     * carries its secret: for the newest reauthentication that a browser of the person who signs in with an address
     * asked and that still waits, as the dialog's "Email me a link" sends one.
     *
     * @param  string  $address  The person's sign-in address.
     *
     * @throws \InvalidArgumentException For an address nobody signs in with, or a person with no reauthentication waiting.
     */
    public function reauthenticationLink(string $address): string
    {
        $person = $this->accounts->byAddress($address);
        $reauthenticationId = $person === null ? null : (new Reauthentication)->newQuery()
            ->whereIn('sign_in_session_id', (new SignInSession)->newQuery()->where('person_id', $person->id)->select('id'))
            ->whereNull('given_at')->orderByDesc('id')->value('public_id');
        $reauthentication = is_string($reauthenticationId) ? $this->reauthentications->findPending($reauthenticationId) : null;
        if ($person === null || $reauthentication === null) {
            throw new \InvalidArgumentException('A reauthentication\'s link is made for a person who signs in, for a reauthentication their browser asked that still waits.');
        }

        $link = $this->links->issue($person, LinkType::Reauthentication, $reauthentication)->address;

        return SignInPagesAddresses::FRONTEND_REAUTHENTICATION_LINK.'?'.(string) parse_url($link, PHP_URL_QUERY);
    }

    /**
     * The person's sign-in address.
     *
     * @param  Person  $person  The person.
     *
     * @throws \LogicException When they have none.
     */
    private function addressOf(Person $person): string
    {
        $address = $this->signInAddresses->findForPerson($person)?->value;
        if ($address === null) {
            throw new \LogicException('The sample person has a sign-in address.');
        }

        return $address;
    }
}
