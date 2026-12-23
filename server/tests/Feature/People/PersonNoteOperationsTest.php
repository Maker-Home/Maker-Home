<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Http\Requests\People\SetPersonNoteRequest;
use App\Models\People\Person;
use App\Models\People\PersonNote;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\PersonNotes;
use App\Support\Api\Caller;
use Illuminate\Support\Facades\DB;

/**
 * An admin's note on a person (ADM-2, SEC-10, AUD-9): read and set only with the note's own
 * permissions, given by a role and by no relationship, so the person never reads their own note, while an admin
 * who holds the permission reads theirs; the person's own read carries none of it. A change is audited, its text
 * kept apart and read in the trail only with the note's class. A merge joins the two notes under the person kept.
 */
final class PersonNoteOperationsTest extends PeopleOperationsTestCase
{
    /** What an admin who keeps notes holds. */
    private const array KEEPER = [Permission::MembersPersonView, Permission::MembersPersonNoteView, Permission::MembersPersonNoteEdit];

    public function test_an_admin_who_holds_the_permissions_sets_the_note_whole_and_reads_it(): void
    {
        $person = $this->person();
        $keeper = $this->signedIn($this->staff(self::KEEPER));

        $this->callOperation('GET', $this->noteOf($person), headers: $keeper)->assertStatus(200)
            ->assertJsonPath('personId', $person->public_id)->assertJsonPath('text', null)->assertJsonPath('updatedAt', null);
        $this->callOperationFromRead('PUT', $this->noteOf($person), ['text' => "Prefers texts.\nAsked about storage."], $keeper)->assertStatus(200)
            ->assertJsonPath('text', "Prefers texts.\nAsked about storage.");
        $this->callOperationFromRead('PUT', $this->noteOf($person), ['text' => null], $keeper)->assertStatus(200)->assertJsonPath('text', null);

        $this->assertSame(0, $this->stored(PersonNote::class)->where('person_id', $person->id)->count());
    }

    public function test_the_person_never_reads_their_own_note_and_an_admin_who_holds_the_permission_reads_theirs(): void
    {
        $person = $this->person();
        $admin = $this->staff(self::KEEPER);
        $this->asSomeone(function () use ($person, $admin): void {
            $this->app->make(PersonNotes::class)->set($person, 'Owes a tool back.');
            $this->app->make(PersonNotes::class)->set($admin, 'Runs the woodshop.');
        });

        foreach ([$this->signedIn($person), $this->signedInWithPersonalToken($person)] as $own) {
            $this->callOperation('GET', $this->noteOf($person), headers: $own)->assertStatus(403)->assertJsonPath('error.permission', 'members.personNote.view');
            $this->callOperation('PUT', $this->noteOf($person), ['text' => 'Mine.'], [...$own, 'If-Match' => '"any"'])->assertStatus(403);
            $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $own)->assertStatus(200);
            $this->assertStringNotContainsString('Owes a tool back.', (string) $read->getContent());
        }
        $this->callOperation('GET', $this->noteOf($admin), headers: $this->signedIn($admin))->assertStatus(200)->assertJsonPath('text', 'Runs the woodshop.');
        $this->callOperation('GET', $this->noteOf($admin), headers: $this->signedInWithPersonalToken($admin))->assertStatus(200)->assertJsonPath('text', 'Runs the woodshop.');
        $this->callOperation('GET', $this->noteOf($person), headers: $this->key(self::KEEPER))->assertStatus(200)->assertJsonPath('text', 'Owes a tool back.');
    }

    public function test_a_merge_adds_the_merged_persons_note_under_the_kept_persons(): void
    {
        $kept = $this->person();
        $merged = $this->person();
        $alone = $this->person();
        $notes = $this->app->make(PersonNotes::class);
        $this->asSomeone(function () use ($notes, $kept, $merged, $alone): void {
            $notes->set($kept, 'First.');
            $notes->set($merged, 'Second.');
            DB::transaction(static function () use ($notes, $kept, $merged, $alone): void {
                $notes->moveForMerge($merged, $kept);
                $notes->moveForMerge($kept, $alone);
            });
        });

        $this->assertSame(["First.\n\nSecond."], $this->stored(PersonNote::class)->where('person_id', $alone->id)->pluck('text')->all());
        $this->assertSame(0, $this->stored(PersonNote::class)->whereIn('person_id', [$kept->id, $merged->id])->count());
    }

    public function test_a_merge_holds_the_joined_note_to_the_limit_cutting_the_older_note(): void
    {
        $kept = $this->person();
        $merged = $this->person();
        $notes = $this->app->make(PersonNotes::class);
        $older = str_repeat('a', 6000);
        $newer = str_repeat('b', 6000);
        $this->asSomeone(function () use ($notes, $kept, $merged, $older, $newer): void {
            $notes->set($kept, $older);
            $notes->set($merged, $newer);
            DB::transaction(static function () use ($notes, $kept, $merged): void {
                $notes->moveForMerge($merged, $kept);
            });
        });

        $text = (string) $this->stored(PersonNote::class)->where('person_id', $kept->id)->sole()->text;
        $this->assertSame(SetPersonNoteRequest::MOST_CHARACTERS, mb_strlen($text));
        $this->assertSame(str_repeat('a', 3997).'…'."\n\n".$newer, $text, 'The older note is cut at its end, the newer stays whole.');
    }

    /**
     * An integration key given some permissions, made by a system admin.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function key(array $permissions): array
    {
        $maker = $this->admin();
        $made = $this->asSomeone(fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, $permissions, null, null, $maker->publicId())));
        $token = $this->ids->next()->value;
        $this->callers->accept($token, new Caller(CredentialType::IntegrationKey, integrationKeyId: $made->key->publicId()));

        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * The path of a person's note.
     *
     * @param  Person  $person  The person.
     */
    private function noteOf(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/note';
    }
}
