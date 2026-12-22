<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The parts of a person's page that come with the person's read (docs/design.md API-25, R577, ADM-2, VIO-7, EVT-21,
 * CERT-15): the admins' note, one object; the first page of their violations; what entering requires of them; and
 * the first page of their registration blocks. Each is given under its own list's or read's permission, as that
 * list or read answers it, and is left out of everything for a caller without it.
 */
final class PersonPageIncludesTest extends PeopleOperationsTestCase
{
    public function test_the_note_is_given_as_its_read_answers_it_and_left_out_without_its_permission(): void
    {
        $this->assertGivenAsAndLeftOut('note', '/note', Permission::MembersPersonNoteView, whole: true);
    }

    public function test_the_violations_are_their_lists_first_page_and_left_out_without_its_permission(): void
    {
        $this->assertGivenAsAndLeftOut('violations', '/violations?limit=25&returnTotalSize=true', Permission::MembersViolationView);
    }

    public function test_the_registration_blocks_are_their_lists_first_page_for_the_person_and_left_out_without_its_permission(): void
    {
        $this->assertGivenAsAndLeftOut('registrationBlocks', null, Permission::EventsRegistrationBlockView);
    }

    public function test_what_entering_requires_is_the_onboarding_tools_read_and_left_out_for_a_caller_it_does_not_open_for(): void
    {
        $person = $this->person();
        $admin = $this->signedIn($this->admin());
        $lists = $this->signedIn($this->staff([Permission::MembersPersonView, Permission::MembersPersonListView]));

        $read = $this->read($person, $admin, 'requirements')->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/requirements', headers: $admin)->assertStatus(200);
        $refused = $this->read($person, $lists, 'requirements')->assertStatus(200);

        $this->assertSame($list->json(), $read->json('included.requirements'), 'The include is the list as it answers naming no certification.');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/requirements', headers: $lists)->assertStatus(403);
        $this->assertSame([[], [], []], [$refused->json('includable'), (array) $refused->json('included'), $refused->json('includeWaiting')], 'A caller the tool does not open for is offered none, as its list refuses them.');
    }

    /**
     * Read a person with one include as an admin and as a role that reads the person alone, and hold the first to
     * what the include's own list or read answers and the second to nothing of it.
     *
     * @param  string  $include  The include.
     * @param  ?string  $path  The path of its list or read under the person's, with its query; null for the list of registration blocks, kept to the person.
     * @param  Permission  $permission  Its permission, which the role does not hold.
     * @param  bool  $whole  Whether it is one object, compared whole, its tag aside.
     */
    private function assertGivenAsAndLeftOut(string $include, ?string $path, Permission $permission, bool $whole = false): void
    {
        $person = $this->person();
        $admin = $this->signedIn($this->admin());
        $member = $this->signedIn($this->staff([Permission::MembersPersonView]));

        $read = $this->read($person, $admin, $include)->assertStatus(200);
        $own = $this->callOperation('GET', $path === null ? '/api/v1/registrationBlocks?personId='.$person->public_id.'&returnTotalSize=true' : '/api/v1/people/'.$person->public_id.$path, headers: $admin)->assertStatus(200);
        $without = $this->read($person, $member, $include)->assertStatus(200);

        $this->assertContains($include, (array) $read->json('includable'));
        if ($whole) {
            $this->assertSame($own->json(), $read->json('included.'.$include), "The {$include} is as its read answers it.");
        } else {
            $this->assertSame([$own->json('items'), $own->json('nextCursor'), $own->json('totalSize')], [$read->json('included.'.$include.'.items'), $read->json('included.'.$include.'.nextCursor'), $read->json('included.'.$include.'.totalSize')], "The {$include} are their list's first page, with its total.");
        }
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->assertSame([[], [], []], [$without->json('includable'), (array) $without->json('included'), $without->json('includeWaiting')], "A role without {$permission->value} is offered none.");
    }

    /**
     * Read a person, with `include`.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  Who calls.
     * @param  string  $include  What `include` sends.
     * @return TestResponse<Response>
     */
    private function read(Person $person, array $headers, string $include): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include='.$include, headers: $headers);
    }
}
