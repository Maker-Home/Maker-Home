<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Relationship;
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
    /** The tests of the website directory's operations, skipped while it is switched off until its form is decided again (DIR-1 to DIR-5). */
    private const array SWITCHED_OFF = ['test_an_operation_built_in_alone_for_members_in_good_standing_answers_a_member_and_no_one_else'];

    #[\Override]
    protected function setUp(): void
    {
        if (in_array($this->name(), self::SWITCHED_OFF, true)) {
            $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
        }
        parent::setUp();
    }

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
        $this->assertTrue($person->mayCall('listRoles'));
        $this->assertFalse($person->mayCall('createRole'));
        $this->assertTrue($person->allows('listRoles'), 'An operation is allowed as mayCall() answers it.');
        $this->assertTrue($person->allows(PermissionKey::MembersPersonIdentify), 'A permission named as data is allowed where it is held.');
        $this->assertFalse($person->allows(PermissionKey::MessagesDocumentView));
        $this->assertSame(['/api/v1/tokens/current'], array_column($transport->calls, 'path'));
    }

    public function test_only_a_permission_beyond_what_standing_gives_counts_as_one_a_role_gives(): void
    {
        $member = $this->holding([PermissionKey::MembersReferralCodeMineEdit->value]);
        $admin = $this->holding([PermissionKey::MembersReferralCodeMineEdit->value, PermissionKey::SystemQueueView->value]);
        $nobody = $this->holding([]);

        $this->assertFalse($member->holdsRolePermission(), 'Changing one\'s own referral code is held by standing alone.');
        $this->assertTrue($admin->holdsRolePermission());
        $this->assertFalse($nobody->holdsRolePermission());
    }

    public function test_an_operation_the_client_does_not_have_is_refused_and_told_in_the_log(): void
    {
        $log = new MemoryLogger;
        $person = $this->holding([PermissionKey::SystemGlobalAdmin->value], log: $log);

        $this->assertFalse($person->mayCall('callNobodyMakes'), 'Its control is drawn disabled, whatever the person holds.');
        $this->assertFalse($person->mayCallOnOwn('callNobodyMakes'));
        $this->assertTrue($log->has('warning', 'A page asked about an operation the API does not have, so its control is drawn disabled'));
    }

    public function test_an_operation_built_in_alone_for_members_in_good_standing_answers_a_member_and_no_one_else(): void
    {
        $this->assertTrue($this->holding([], member: true)->mayCall('searchWebsiteDirectory'));
        $this->assertFalse($this->holding([], member: false)->mayCall('searchWebsiteDirectory'));
    }

    public function test_an_operation_built_in_for_members_in_good_standing_on_their_own_record_answers_them_alone_there(): void
    {
        $this->assertTrue($this->holding([], member: true)->mayCallOnOwn('listPersonReferrals'), 'Built in for a member in good standing on their own record.');
        $this->assertFalse($this->holding([], member: true)->mayCall('listPersonReferrals'), 'On another\'s record the key is asked.');
        $this->assertFalse($this->holding([], member: false)->mayCallOnOwn('listPersonReferrals'));
    }

    public function test_an_operation_built_in_for_a_relationship_answers_whoever_stands_in_it_to_the_record(): void
    {
        $nobody = $this->holding([]);
        $editor = $this->holding([PermissionKey::MembersPersonEdit->value]);

        $this->assertFalse($nobody->mayCall('changePerson'), 'A relationship is not known without the record.');
        $this->assertTrue($nobody->mayCallOnOwn('changePerson'));
        $this->assertTrue($nobody->mayCallAs('changePerson', [Relationship::Guardian]));
        $this->assertFalse($nobody->mayCallAs('changePerson', [Relationship::Payer]), 'Payer is not among those it is built in for.');
        $this->assertTrue($editor->mayCallAs('changePerson', []), 'The key answers for every record.');
        $this->assertFalse($nobody->mayCallAs('startClass', [Relationship::Instructor]), 'Built in by record: every relationship it names is needed.');
        $this->assertTrue($nobody->mayCallAs('startClass', [Relationship::Instructor, Relationship::Own]));
        $this->assertFalse($nobody->mayCall('registerForEvent'), 'Built in alone for relationships: no for anyone without the record.');
    }

    public function test_nobody_signed_in_stands_in_no_relationship(): void
    {
        $person = new CurrentPerson(new ApiClient(new FakeApiTransport), $this->session(signedIn: false), new MemoryLogger);

        $this->assertFalse($person->mayCallOnOwn('changePerson'));
        $this->assertTrue($person->mayCall('listProfileFields'), 'A public operation answers anyone.');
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
     * @param  bool  $member  Whether they are a member in good standing.
     * @param  ?MemoryLogger  $log  The log; one of its own when null.
     */
    private function holding(array $permissions, bool $member = false, ?MemoryLogger $log = null): CurrentPerson
    {
        $answer = ['member' => $member] + A::currentToken(A::id('signedIn'), A::id('session'), $permissions, 'Sample Member', 'sample.member@example.org');

        return new CurrentPerson(new ApiClient(new FakeApiTransport([[200, (string) json_encode($answer)]])), $this->session(signedIn: true), $log ?? new MemoryLogger);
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
