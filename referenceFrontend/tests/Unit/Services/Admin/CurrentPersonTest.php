<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\FakeApiTransport;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;

final class CurrentPersonTest extends TestCase
{
    public function test_nobody_signed_in_is_nobody_and_holds_nothing_and_the_api_is_not_asked(): void
    {
        $transport = new FakeApiTransport;
        $person = new CurrentPerson(new ApiClient($transport), $this->session(signedIn: false), new MemoryLogger);

        $this->assertNull($person->id());
        $this->assertSame([], $person->permissions());
        $this->assertSame([], $transport->calls);
    }

    public function test_the_person_and_their_permissions_are_what_the_read_of_who_is_calling_answers_once_a_request(): void
    {
        $personId = A::id('signedIn');
        $transport = new FakeApiTransport([
            [200, (string) json_encode(A::currentToken($personId, A::id('session'), ['system.role.view', 'members.person.identify', 'members.personList.view'], 'Sample Admin', 'sample.admin@example.org'))],
        ]);
        $person = new CurrentPerson(new ApiClient($transport), $this->session(signedIn: true), new MemoryLogger);

        $this->assertSame($personId, $person->id());
        $this->assertSame('Sample Admin', $person->name());
        $this->assertSame('sample.admin@example.org', $person->signInAddress());
        $this->assertSame(['system.role.view', 'members.person.identify', 'members.personList.view'], $person->permissions());
        $this->assertTrue($person->holds(PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView));
        $this->assertFalse($person->holds(PermissionKey::SystemGlobalAdmin));
        $this->assertSame(['/api/v1/tokens/current'], array_column($transport->calls, 'path'));
    }

    public function test_only_a_permission_beyond_what_standing_gives_counts_as_one_a_role_gives(): void
    {
        $member = $this->holding([PermissionKey::MembersWebsiteDirectoryView->value]);
        $admin = $this->holding([PermissionKey::MembersWebsiteDirectoryView->value, PermissionKey::SystemQueueWork->value]);
        $nobody = $this->holding([]);

        $this->assertFalse($member->holdsRolePermission(), 'Searching the website directory is held by standing alone.');
        $this->assertTrue($admin->holdsRolePermission());
        $this->assertFalse($nobody->holdsRolePermission());
    }

    public function test_the_picture_is_told_by_a_version_that_changes_with_it_and_with_the_person_and_none_where_there_is_none(): void
    {
        $later = CarbonImmutable::parse(A::MOMENT)->addHour()->format('Y-m-d\TH:i:s\Z');
        $versionOf = fn (string $personId, array $fields): ?string => new CurrentPerson(
            new ApiClient(new FakeApiTransport([[200, (string) json_encode($fields + A::currentToken($personId, A::id('session')))]])),
            $this->session(signedIn: true),
            new MemoryLogger,
        )->photoVersion();

        $first = $versionOf(A::id('signedIn'), ['hasPhoto' => true, 'photoKeptAt' => A::MOMENT]);

        $this->assertNotNull($first);
        $this->assertSame($first, $versionOf(A::id('signedIn'), ['hasPhoto' => true, 'photoKeptAt' => A::MOMENT]));
        $this->assertNotSame($first, $versionOf(A::id('signedIn'), ['hasPhoto' => true, 'photoKeptAt' => $later]));
        $this->assertNotSame($first, $versionOf(A::id('other'), ['hasPhoto' => true, 'photoKeptAt' => A::MOMENT]));
        $this->assertNull($versionOf(A::id('signedIn'), []));
    }

    public function test_a_refusal_or_an_answer_that_cannot_be_read_holds_nothing(): void
    {
        $refused = new CurrentPerson(new ApiClient(new FakeApiTransport([[401, (string) json_encode(A::refusal('noCredential'))]])), $this->session(signedIn: true), new MemoryLogger);
        $log = new MemoryLogger;
        $unreadable = new CurrentPerson(new ApiClient(new FakeApiTransport([[200, '{"personId":7}']])), $this->session(signedIn: true), $log);

        $this->assertNull($refused->id());
        $this->assertSame([], $refused->permissions());
        $this->assertSame([], $unreadable->permissions());
        $this->assertTrue($log->has('warning', 'The token in use could not be read'));
    }

    /**
     * A person signed in who holds these permissions, as the read of who is calling answers them.
     *
     * @param  list<string>  $permissions  The permission keys.
     */
    private function holding(array $permissions): CurrentPerson
    {
        $answer = A::currentToken(A::id('signedIn'), A::id('session'), $permissions, 'Sample Member', 'sample.member@example.org');

        return new CurrentPerson(new ApiClient(new FakeApiTransport([[200, (string) json_encode($answer)]])), $this->session(signedIn: true), new MemoryLogger);
    }

    /**
     * A browser's sign-in, with a token that is not due for renewal.
     *
     * @param  bool  $signedIn  Whether a person is signed in.
     */
    private function session(bool $signedIn): SignedInSession
    {
        $clock = new FixedClock(CarbonImmutable::parse('2030-01-15T09:30:00Z'));
        $store = new MemorySignInStore;
        if ($signedIn) {
            $store->signIn(new TokenGrant('access', 'refresh', $clock->now()->getTimestamp() + 600));
        }

        return new SignedInSession($store, new FakeAuthorizationServer, $clock);
    }
}
