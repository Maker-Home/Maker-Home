<?php

declare(strict_types=1);

namespace Tests\Feature\Violations;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Permission;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Requests\Violations\AddViolationFileRequest;
use App\Models\People\Person;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use App\Services\Violations\Violations;
use App\Services\Violations\ViolationTypes;
use App\Support\ActedBy;
use App\Support\Violations\ViolationPlace;
use App\Support\Violations\ViolationText;
use App\Support\Violations\ViolationTypeFields;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\People\PersonProfileTestCase;
use Tests\Support\FakeActorContext;

/**
 * The files kept as evidence of a violation (docs/design.md VIO-2, VIO-8, SEC-17): a picture or a PDF added with
 * the violation's edit, read with its view as a download nothing may keep, removed with its edit, and none added
 * to or removed from a withdrawn one.
 */
final class ViolationFilesTest extends PersonProfileTestCase
{
    public function test_a_file_is_added_read_and_removed_and_a_withdrawn_violation_takes_no_change(): void
    {
        [, $editor] = $this->signedIn([Permission::MembersPersonView, Permission::MembersViolationView, Permission::MembersViolationEdit]);
        [, $reader] = $this->signedIn([Permission::MembersPersonView, Permission::MembersViolationView]);
        $violation = $this->violation();
        $path = '/api/v1/violations/'.$violation->public_id.'/files';

        $this->add($path, $reader)->assertStatus(403)->assertJsonPath('error.permission', 'members.violation.edit');
        $added = $this->add($path, $editor)->assertStatus(201)->assertJsonPath('type', 'png');
        $file = $path.'/'.$added->json('id');
        $read = $this->callOperation('GET', $file, headers: $reader)->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $read->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $read->headers->get('Content-Disposition'));
        $this->callOperation('GET', '/api/v1/violations/'.$violation->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('files.0.id', $added->json('id'));
        $this->callOperation('DELETE', $file, headers: $reader)->assertStatus(403);

        $this->callOperation('DELETE', $file, headers: $editor)->assertStatus(204);
        $second = $this->add($path, $editor)->assertStatus(201);
        $this->asSomeone(fn (): mixed => $this->app->make(Violations::class)->withdraw($violation, 'Mistaken.', ActedBy::system()));
        $this->add($path, $editor)->assertStatus(409)->assertJsonPath('error.code', 'violationWithdrawn');
        $this->callOperation('DELETE', $path.'/'.$second->json('id'), headers: $editor)->assertStatus(409)->assertJsonPath('error.code', 'violationWithdrawn');
    }

    public function test_nobody_changes_withdraws_reviews_or_touches_the_files_of_a_violation_of_their_own(): void
    {
        [$admin, $headers] = $this->signedIn([Permission::MembersPersonView, Permission::MembersViolationView, Permission::MembersViolationEdit, Permission::MembersViolationWithdraw, Permission::MembersViolationReview]);
        [, $other] = $this->signedIn([Permission::MembersPersonView, Permission::MembersViolationView, Permission::MembersViolationEdit]);
        $violation = $this->violation($admin);
        $path = '/api/v1/violations/'.$violation->public_id;
        $file = $this->add($path.'/files', $other)->assertStatus(201)->json('id');

        $this->callOperationFromRead('PATCH', $path, ['happened' => 'Nothing happened.'], $headers)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->callOperationFromRead('POST', $path.'/withdraw', ['reason' => 'Mine.'], $headers)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->callOperationFromRead('POST', $path.'/review', ['words' => 'Fine.'], $headers)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->add($path.'/files', $headers)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->callOperation('DELETE', $path.'/files/'.$file, headers: $headers)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $stored = $this->stored(Violation::class)->whereKey($violation->id)->sole();
        $this->assertSame(['Left a mess.', null, null], [$stored->happened, $stored->withdrawn_at, $stored->reviewed_at]);
    }

    /**
     * A violation recorded through the part's service.
     *
     * @param  ?Person  $person  Whose; null for someone new.
     */
    private function violation(?Person $person = null): Violation
    {
        $person ??= $this->people->person();
        $type = $this->asSomeone(fn (): mixed => $this->app->make(ViolationTypes::class)->create('Type '.bin2hex(random_bytes(6)), 1, 365, new ViolationTypeFields));
        $this->assertInstanceOf(ViolationType::class, $type);

        return $this->asSomeone(fn (): Violation => $this->app->make(Violations::class)->record($person, $type, CarbonImmutable::now()->subDay(), new ViolationText('Left a mess.'), new ViolationPlace, ActedBy::system()));
    }

    /**
     * Do some work with someone known to be acting.
     *
     * @template T
     *
     * @param  \Closure(): T  $work  The work.
     * @return T
     */
    private function asSomeone(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), $work);
    }

    /**
     * Add a small picture through the operation.
     *
     * @param  string  $path  The violation's files.
     * @param  array<string, string>  $headers  Who adds it.
     * @return TestResponse<Response>
     */
    private function add(string $path, array $headers): TestResponse
    {
        $response = $this->callOperationWithBody('POST', $path, self::png(2, 2), 'image/png', [...$headers, KeepIdempotency::HEADER => 'file-'.bin2hex(random_bytes(8))]);
        $this->app->forgetInstance(AddViolationFileRequest::class);

        return $response;
    }
}
