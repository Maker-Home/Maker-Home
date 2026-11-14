<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Controllers\Api\Memberships\EndMembership;
use App\Http\Controllers\Api\People\ReadPerson;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;
use Tests\Support\Api\Operations\ReadSample;

/**
 * An operation's declarations read back from its route, and every way a route can fail to declare
 * itself whole.
 */
final class OperationDeclarationsTest extends TestCase
{
    public function test_a_whole_declaration_reads_back(): void
    {
        $declaration = (new OperationDeclarations)->read($this->route([
            CheckPermission::using(Permission::MembersSignInAddressChangeForAnother),
            RateLimit::using(RateLimitClass::Admin),
            CheckFreshProof::using(FreshProof::Each),
            CheckScope::using(TokenScope::Everything),
            KeepIdempotency::class,
            DeclareRefusals::using(RefusalCode::RoleHolder),
            AnswerStatus::using(202),
        ]));

        $this->assertSame('readSample', $declaration->operationId);
        $this->assertSame('POST', $declaration->method);
        $this->assertSame(Permission::MembersSignInAddressChangeForAnother, $declaration->permission);
        $this->assertSame(RateLimitClass::Admin, $declaration->rateLimitClass);
        $this->assertSame(FreshProof::Each, $declaration->freshProof);
        $this->assertSame([TokenScope::Everything], $declaration->scopes);
        $this->assertTrue($declaration->takesIdempotencyKey);
        $this->assertSame([RefusalCode::RoleHolder], $declaration->refusals);
        $this->assertSame(202, $declaration->answerStatus);
        $this->assertContains(RefusalCode::FreshProofNeeded, $declaration->answerableRefusals());
        $this->assertContains(RefusalCode::RoleHolder, $declaration->answerableRefusals());
    }

    public function test_a_public_operation_declares_no_scope_and_answers_no_permission_refusal(): void
    {
        $declaration = (new OperationDeclarations)->read($this->route([CheckPermission::public(), RateLimit::using(RateLimitClass::PublicReading), CheckFreshProof::using(FreshProof::None), CheckScope::none()]));

        $this->assertTrue($declaration->isPublic());
        $this->assertSame([], $declaration->scopes);
        $this->assertNotContains(RefusalCode::PermissionMissing, $declaration->answerableRefusals());
        $this->assertFalse($declaration->takesIdempotencyKey);
        $this->assertNull($declaration->answerStatus);
    }

    public function test_a_path_that_names_no_record_asks_for_every_record_unless_the_operation_acts_on_own_records_alone(): void
    {
        $rest = [RateLimit::using(RateLimitClass::SignedInMember), CheckFreshProof::using(FreshProof::None), CheckScope::using(TokenScope::Everything)];
        $operations = new OperationDeclarations;

        $byRelationship = $operations->read($this->route([CheckPermission::using(Permission::SystemRoleView), ...$rest]));
        $own = $operations->read($this->route([CheckPermission::ownRecords(Permission::MembersSignInOwn), ...$rest]));
        $byRoleAlone = $operations->read($this->route([CheckPermission::using(Permission::SystemJobView), ...$rest]));

        $this->assertTrue($byRelationship->asksForEveryRecord(), 'The relationship own could give system.role.view.');
        $this->assertSame([Permission::MembersSignInOwn, true, false], [$own->permission, $own->ownRecordsOnly, $own->asksForEveryRecord()]);
        $this->assertFalse($byRoleAlone->asksForEveryRecord(), 'No relationship gives it, so the step for the operation has asked already.');
        $this->assertSame([], array_values(array_filter($this->problems([CheckPermission::ownRecords(Permission::MembersSignInOwn), ...$rest]), static fn (string $problem): bool => str_contains($problem, 'permission') || str_contains($problem, 'own'))));
        $this->assertContains('declares system.job.view for own records alone, which the relationship own does not give', $this->problems([CheckPermission::ownRecords(Permission::SystemJobView), ...$rest]));
        $this->assertContains('declares permission with 2 values, where it takes one', $this->problems([CheckPermission::class.':system.job.view,everyone', ...$rest]));
    }

    public function test_each_of_the_four_left_out_is_a_problem(): void
    {
        $four = [CheckPermission::using(Permission::MembersPersonView), RateLimit::using(RateLimitClass::Admin), CheckFreshProof::using(FreshProof::None), CheckScope::using(TokenScope::Everything)];
        $what = ['permission', 'rate limit class', 'fresh proof', 'scopes'];
        foreach ($four as $index => $declaration) {
            $without = array_values(array_diff($four, [$declaration]));

            $this->assertContains("declares no {$what[$index]}", $this->problems($without));
        }
    }

    public function test_a_declaration_made_twice_or_outside_the_catalogue_is_a_problem(): void
    {
        $problems = $this->problems([
            CheckPermission::class.':members.nothing', RateLimit::using(RateLimitClass::Admin), RateLimit::using(RateLimitClass::Admin),
            CheckFreshProof::class.':sometimes', CheckScope::using(TokenScope::Everything), DeclareRefusals::class.':noSuchCode', AnswerStatus::using(200),
        ]);

        $this->assertContains("names the permission 'members.nothing', which is not in the catalogue", $problems);
        $this->assertContains('declares RateLimit twice', $problems);
        $this->assertContains("names the fresh proof 'sometimes', which is not in the catalogue", $problems);
        $this->assertContains("names the refusal code 'noSuchCode', which is not in the catalogue", $problems);
        $this->assertContains('declares an answer status that is not 201, 202 or 204', $problems);
    }

    public function test_a_public_operation_with_a_scope_and_one_that_is_not_without_are_problems(): void
    {
        $this->assertContains('a public operation lists no scope, and every other lists at least one',
            $this->problems([CheckPermission::public(), RateLimit::using(RateLimitClass::PublicReading), CheckFreshProof::using(FreshProof::None), CheckScope::using(TokenScope::Everything)]));
        $this->assertContains('a public operation lists no scope, and every other lists at least one',
            $this->problems([CheckPermission::using(Permission::MembersPersonView), RateLimit::using(RateLimitClass::Admin), CheckFreshProof::using(FreshProof::None), CheckScope::none()]));
    }

    public function test_a_controller_outside_the_operations_namespace_is_a_problem(): void
    {
        $problems = $this->problems([CheckPermission::public(), RateLimit::using(RateLimitClass::PublicReading), CheckFreshProof::using(FreshProof::None), CheckScope::none()]);

        $this->assertSame(['names the controller '.ReadSample::class.', which is not App\\Http\\Controllers\\Api\\<Tag>\\<OperationId>'], $problems);
    }

    public function test_an_operation_about_the_person_its_path_names_says_so_and_only_where_the_path_names_one(): void
    {
        $rest = [RateLimit::using(RateLimitClass::Admin), CheckFreshProof::using(FreshProof::None), CheckScope::using(TokenScope::Everything)];
        $about = new Route(['GET'], 'api/v1/people/{personId}/samples', ['uses' => ReadSample::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::namingPerson(Permission::SystemRoleView), ...$rest]]);

        $declared = (new OperationDeclarations)->read($about);

        $this->assertSame([Permission::SystemRoleView, true, false], [$declared->permission, $declared->namesPathPerson, $declared->ownRecordsOnly]);
        $this->assertFalse((new OperationDeclarations)->read($this->route([CheckPermission::using(Permission::SystemRoleView), ...$rest]))->namesPathPerson);
        $this->assertContains('declares that it names the person its path names, and its path names no personId', $this->problems([CheckPermission::namingPerson(Permission::SystemRoleView), ...$rest]));
    }

    public function test_an_operation_whose_answer_is_one_persons_record_is_about_the_person_its_path_names_by_its_type(): void
    {
        $rest = [RateLimit::using(RateLimitClass::Admin), CheckFreshProof::using(FreshProof::None), CheckScope::using(TokenScope::Everything)];
        $person = new Route(['GET'], 'api/v1/people/{personId}', ['uses' => ReadPerson::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::using(Permission::MembersPersonView), ...$rest]]);
        $membership = new Route(['PUT'], 'api/v1/memberships/{membershipId}/end', ['uses' => EndMembership::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::using(Permission::MembersMembershipAssign), ...$rest]]);
        $marked = new Route(['GET'], 'api/v1/people/{personId}', ['uses' => ReadPerson::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::namingPerson(Permission::MembersPersonView), ...$rest]]);

        $readPerson = (new OperationDeclarations)->read($person);
        $endMembership = (new OperationDeclarations)->read($membership);

        $this->assertTrue($readPerson->namesPathPerson);
        $this->assertSame([VisibilityClass::Name], $readPerson->pathPersonClasses, 'A person is answered by their id and name, which are always there.');
        $this->assertTrue($endMembership->namesPathPerson, 'A record of one person names that person by its answer, whatever its path calls it.');
        $this->assertSame([VisibilityClass::Account, VisibilityClass::Name], $endMembership->pathPersonClasses, 'A membership is its account fields with its holder named whole.');
        $this->assertFalse((new OperationDeclarations)->read($this->route([CheckPermission::using(Permission::SystemRoleView), ...$rest]))->namesPathPerson, 'A person record given to every caller names nobody by its type.');
        $this->assertContains('declares that it names the person its path names, which its answer, one person\'s record, says already', (new OperationDeclarations)->problems($marked));
    }

    public function test_a_route_that_takes_a_step_off_is_a_problem_and_is_not_read(): void
    {
        $route = $this->route([CheckPermission::using(Permission::MembersPersonView), RateLimit::using(RateLimitClass::Admin), CheckFreshProof::using(FreshProof::None), CheckScope::using(TokenScope::Everything)])
            ->withoutMiddleware([CheckPermission::class, CheckScope::class]);

        $this->assertContains('takes the step '.CheckPermission::class.' off its route, where no operation leaves out a step of the layer', (new OperationDeclarations)->problems($route));
        $this->assertContains('takes the step '.CheckScope::class.' off its route, where no operation leaves out a step of the layer', (new OperationDeclarations)->problems($route));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('takes the step '.CheckPermission::class.' off its route');

        (new OperationDeclarations)->read($route);
    }

    /**
     * The problems of a route with these declarations.
     *
     * @param  list<string>  $middleware  The declarations.
     * @return list<string>
     */
    private function problems(array $middleware): array
    {
        return (new OperationDeclarations)->problems($this->route($middleware));
    }

    /**
     * A route to a sample operation in the `api` group.
     *
     * @param  list<string>  $middleware  Its declarations.
     */
    private function route(array $middleware): Route
    {
        return new Route(['POST'], 'api/v1/samples', ['uses' => ReadSample::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, ...$middleware]]);
    }
}
