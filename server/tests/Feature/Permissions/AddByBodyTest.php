<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * Two of the four adds that name what they add in the body: a guardian put on a person's record and an instructor put
 * on a program's list (docs/design.md section 3, the ruling that each is a POST to its collection with the id in the
 * body, and takes an `Idempotency-Key`). A repeat with the same key answers the first and does the thing once; adding
 * what is already there changes nothing and answers as it stands; and the person named in the body is asked of the
 * caller as the path's person was, so one the caller may not see is answered as nobody.
 */
final class AddByBodyTest extends RegistrationsTestCase
{
    public function test_a_guardian_added_twice_with_one_key_is_added_once_and_added_again_changes_nothing(): void
    {
        [, $as] = $this->holding([Permission::MembersPersonView, Permission::MembersGuardianCreate]);
        $minor = $this->people->person(12);
        $guardian = $this->people->person(40);
        $path = '/api/v1/people/'.$minor->public_id.'/guardians';
        $key = ['Idempotency-Key' => 'guardian-'.bin2hex(random_bytes(6))];
        $entries = $this->entries('addGuardian');

        $this->callOperation('POST', $path, ['guardianPersonId' => $guardian->public_id], [...$as, ...$key])->assertStatus(204);
        $this->callOperation('POST', $path, ['guardianPersonId' => $guardian->public_id], [...$as, ...$key])->assertStatus(204);
        $this->callOperation('POST', $path, ['guardianPersonId' => $this->people->person(41)->public_id], [...$as, ...$key])->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');
        $this->callOperation('POST', $path, ['guardianPersonId' => $guardian->public_id], [...$as, 'Idempotency-Key' => 'guardian-'.bin2hex(random_bytes(6))])->assertStatus(204);

        $this->assertSame([$guardian->id], array_map(static fn (Person $one): int => $one->id, $this->app->make(GuardianshipRepository::class)->getGuardians($minor)));
        $this->assertSame(1, $this->entries('addGuardian') - $entries, 'Written once: the repeat and the second add write nothing.');
    }

    public function test_an_instructor_added_twice_with_one_key_is_added_once_and_added_again_answers_the_list_as_it_stands(): void
    {
        [, $as] = $this->holding([Permission::MembersPersonView, Permission::EventsProgramView, Permission::EventsProgramInstructorCreate, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationHoldingCreate]);
        $program = $this->program();
        $person = $this->people->person();
        $path = '/api/v1/programs/'.$program->public_id.'/instructors';
        $key = ['Idempotency-Key' => 'instructor-'.bin2hex(random_bytes(6))];

        $first = $this->callOperationFromRead('POST', $path, ['personId' => $person->public_id], [...$as, ...$key])->assertStatus(200);
        $again = $this->callOperationFromRead('POST', $path, ['personId' => $person->public_id], [...$as, ...$key])->assertStatus(200);
        $later = $this->callOperationFromRead('POST', $path, ['personId' => $person->public_id], [...$as, 'Idempotency-Key' => 'instructor-'.bin2hex(random_bytes(6))])->assertStatus(200);

        $this->assertSame($first->json(), $again->json());
        $this->assertSame(self::withoutTags((array) $first->json()), self::withoutTags((array) $later->json()));
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    public function test_an_instructor_the_caller_may_not_see_is_answered_as_nobody_and_is_not_added(): void
    {
        [, $as] = $this->holding([Permission::EventsProgramView, Permission::EventsProgramInstructorCreate, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationHoldingCreate]);
        $program = $this->program();
        $unseen = $this->people->person();
        $path = '/api/v1/programs/'.$program->public_id.'/instructors';

        $refused = $this->callOperationFromRead('POST', $path, ['personId' => $unseen->public_id], [...$as, 'Idempotency-Key' => 'unseen-'.bin2hex(random_bytes(6))])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $nobody = $this->callOperationFromRead('POST', $path, ['personId' => $this->unknownId()->value], [...$as, 'Idempotency-Key' => 'nobody-'.bin2hex(random_bytes(6))])->assertStatus(422);

        $this->assertSame($nobody->json('error'), $refused->json('error'));
        $this->assertFalse($this->stored(CertificationHolding::class)->where('person_id', $unseen->id)->exists());
    }

    /**
     * A person signed in with a second factor just proven, who holds a role of exactly some permissions.
     *
     * @param  list<Permission>  $permissions  What the role holds.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    private function holding(array $permissions): array
    {
        $this->reauthentications->given = true;
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $this->grantRoleWithPermissions($made['person'], $permissions);

        return [$made['person'], $made['headers']];
    }

    /**
     * A program in use, with no certification for its instructors.
     */
    private function program(): Program
    {
        $program = $this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(0));

        return $this->stored(Program::class)->whereKey($program->key)->sole();
    }

    /**
     * How many audit entries an operation has written so far.
     *
     * @param  string  $operationId  The operation.
     */
    private function entries(string $operationId): int
    {
        return DB::table('audit_entries')->where('operation_id', $operationId)->count();
    }
}
