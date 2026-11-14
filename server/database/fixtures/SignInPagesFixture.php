<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\People\SignInAddresses;
use App\Enums\SignInPages\LinkKind;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInLinks;

/**
 * People who can sign in on the sign-in pages, and their links, for tests and for the browser stage
 * (docs/codingStandards.md, Tests): built through the sign-in pages' own services. A link is made as the
 * pages make one, and its address is handed back once, as a message would carry it, so a spec can open
 * what a person's mailbox would hold; a new link leaves any older one working, as on the pages.
 *
 * The caller sets who is acting, as with {@see PersonFixture}.
 */
final readonly class SignInPagesFixture
{
    /**
     * @param  PersonFixture  $people  Makes the people.
     * @param  SignInAddresses  $signInAddresses  Their sign-in addresses.
     * @param  Passwords  $passwords  Sets a password.
     * @param  SignInLinks  $links  Makes a link.
     * @param  SignInAccounts  $accounts  Finds the person an address names.
     */
    public function __construct(
        private PersonFixture $people,
        private SignInAddresses $signInAddresses,
        private Passwords $passwords,
        private SignInLinks $links,
        private SignInAccounts $accounts,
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
     * The path of a new link for the person who signs in with an address, with the query that carries its
     * secret, as its message would carry it.
     *
     * @param  string  $address  The person's sign-in address.
     * @param  string  $kind  `signIn`, `setUp` or `reset`.
     *
     * @throws \InvalidArgumentException For an address nobody signs in with, or another kind.
     */
    public function link(string $address, string $kind = 'signIn'): string
    {
        $person = $this->accounts->byAddress($address);
        $linkKind = LinkKind::tryFrom($kind);
        if ($person === null || ! in_array($linkKind, [LinkKind::SignIn, LinkKind::SetUp, LinkKind::Reset], true)) {
            throw new \InvalidArgumentException('A link is made for an address a person signs in with, of a kind that goes to it alone.');
        }

        $link = $this->links->issue($person, $linkKind)->address;

        return (string) parse_url($link, PHP_URL_PATH).'?'.(string) parse_url($link, PHP_URL_QUERY);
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
        $address = $this->signInAddresses->of($person)?->value;
        if ($address === null) {
            throw new \LogicException('The sample person has a sign-in address.');
        }

        return $address;
    }
}
