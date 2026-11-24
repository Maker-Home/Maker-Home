<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Controllers\Api\Memberships\EndMembership;
use App\Http\Controllers\Api\Memberships\ReadMembershipNeighbors;
use App\Http\Controllers\Api\People\ReadPerson;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractFrame;
use App\Support\Permissions\RoutePermission;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;
use Tests\Support\Api\DeclarationSamples\AimTargets;
use Tests\Support\Api\Operations\AimSample;
use Tests\Support\Api\Operations\ChangeSample;
use Tests\Support\Api\Operations\ReadSample;
use Tests\Unit\Contract\Samples\Sketches\PutSketchPicture;
use Tests\Unit\Contract\Samples\Sketches\UnsubscribeSketch;

/**
 * An operation's declarations read back from its route, and every way a route can fail to declare
 * itself whole.
 */
final class OperationDeclarationsTest extends TestCase
{
    public function test_a_whole_declaration_reads_back(): void
    {
        $declaration = (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($this->route([
            CheckPermission::using(Permission::MembersPersonChangeSignInAddress),
            RateLimit::using(RateLimitClass::Admin),
            CheckReauthentication::using(Reauthentication::Each),
            CheckScope::using(TokenScope::Everything),
            KeepIdempotency::class,
            DeclareRefusals::using(RefusalCode::RoleHolder),
            AnswerStatus::using(202),
        ]));

        $this->assertSame('readSample', $declaration->operationId);
        $this->assertSame('POST', $declaration->method);
        $this->assertSame(Permission::MembersPersonChangeSignInAddress, $declaration->permission);
        $this->assertSame(RateLimitClass::Admin, $declaration->rateLimitClass);
        $this->assertSame(Reauthentication::Each, $declaration->reauthentication);
        $this->assertSame([TokenScope::Everything], $declaration->scopes);
        $this->assertTrue($declaration->takesIdempotencyKey);
        $this->assertSame([RefusalCode::RoleHolder], $declaration->refusals);
        $this->assertSame(202, $declaration->answerStatus);
        $this->assertContains(RefusalCode::ReauthenticationNeeded, $declaration->answerableRefusals());
        $this->assertContains(RefusalCode::RoleHolder, $declaration->answerableRefusals());
    }

    public function test_the_closure_of_delegated_credentials_reads_back_defaults_to_none_and_is_a_problem_twice_outside_its_catalogue_or_on_a_public_operation(): void
    {
        $rest = [CheckPermission::using(Permission::MembersSignInOwn), RateLimit::using(RateLimitClass::SignedInMember), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $public = [CheckPermission::public(), RateLimit::using(RateLimitClass::PublicReading), CheckReauthentication::using(Reauthentication::None), CheckScope::none()];

        $this->assertSame(CredentialChange::Password, (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($this->route([...$rest, ChangesCredentials::using(CredentialChange::Password)]))->credentialChange);
        $this->assertNull((new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($this->route($rest))->credentialChange);
        $this->assertContains('declares ChangesCredentials twice', $this->problems([...$rest, ChangesCredentials::using(CredentialChange::Password), ChangesCredentials::using(CredentialChange::SecondFactor)]));
        $this->assertNotSame([], $this->problems([...$rest, ChangesCredentials::class.':nothing']));
        $this->assertContains('declares ChangesCredentials, and is public, which no credential is needed for', $this->problems([...$public, ChangesCredentials::using(CredentialChange::TokenOrKey)]));
    }

    public function test_a_public_operation_declares_no_scope_and_answers_no_permission_refusal(): void
    {
        $declaration = (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($this->route([CheckPermission::public(), RateLimit::using(RateLimitClass::PublicReading), CheckReauthentication::using(Reauthentication::None), CheckScope::none()]));

        $this->assertTrue($declaration->isPublic());
        $this->assertSame([], $declaration->scopes);
        $this->assertNotContains(RefusalCode::PermissionMissing, $declaration->answerableRefusals());
        $this->assertFalse($declaration->takesIdempotencyKey);
        $this->assertNull($declaration->answerStatus);
    }

    public function test_a_path_that_names_no_record_asks_for_every_record_unless_the_operation_acts_on_own_records_alone(): void
    {
        $rest = [RateLimit::using(RateLimitClass::SignedInMember), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $operations = new OperationDeclarations(new RoutePermission(new ContractFrame));

        $byRelationship = $operations->read($this->route([CheckPermission::using(Permission::SystemRoleView, Permission::SystemRoleMineView), ...$rest]));
        $own = $operations->read($this->route([CheckPermission::ownRecords(Permission::MembersSignInOwn), ...$rest]));
        $byRoleAlone = $operations->read($this->route([CheckPermission::using(Permission::SystemJobView), ...$rest]));

        $this->assertTrue($byRelationship->asksForEveryRecord(), 'The relationship own could give system.role.view.');
        $this->assertSame([Permission::MembersSignInOwn, true, false], [$own->permission, $own->ownRecordsOnly, $own->asksForEveryRecord()]);
        $this->assertFalse($byRoleAlone->asksForEveryRecord(), 'No relationship gives it, so the step for the operation has asked already.');
        $this->assertSame([], array_values(array_filter($this->problems([CheckPermission::ownRecords(Permission::MembersSignInOwn), ...$rest]), static fn (string $problem): bool => str_contains($problem, 'permission') || str_contains($problem, 'own'))));
        $this->assertContains('declares system.job.view for own records alone, which none of the relationships own, queueRole, audience, scopeSubject and student gives', $this->problems([CheckPermission::ownRecords(Permission::SystemJobView), ...$rest]));
        $this->assertContains('declares permission with 2 values, where it takes one', $this->problems([CheckPermission::class.':system.job.view,everyone', ...$rest]));
    }

    public function test_a_permission_a_holding_may_be_limited_for_asks_for_every_record_unless_the_operation_asks_each_record(): void
    {
        $rest = [RateLimit::using(RateLimitClass::SignedInMember), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $operations = new OperationDeclarations(new RoutePermission(new ContractFrame));

        $plain = $operations->read($this->route([CheckPermission::using(Permission::MessagesBroadcastSend), ...$rest]));
        $each = $operations->read($this->route([CheckPermission::eachRecord(Permission::MessagesBroadcastSend), ...$rest]));

        $this->assertTrue($plain->asksForEveryRecord(), 'No relationship gives messages.broadcast.send, and a limited holding would pass the step for the operation.');
        $this->assertSame([Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend, true, false, false], [$each->permission, $each->asksEachRecord, $each->ownRecordsOnly, $each->asksForEveryRecord()]);
        $this->assertSame([], array_values(array_filter($this->problems([CheckPermission::eachRecord(Permission::MessagesBroadcastSend), ...$rest]), static fn (string $problem): bool => str_contains($problem, 'permission') || str_contains($problem, 'record'))));
        $this->assertContains('declares that its own code asks each record of system.job.view, which no holding may be limited for', $this->problems([CheckPermission::eachRecord(Permission::SystemJobView), ...$rest]));
    }

    public function test_an_operation_that_asks_each_record_and_names_a_person_in_its_path_is_about_that_person(): void
    {
        $rest = [RateLimit::using(RateLimitClass::Admin), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $operations = new OperationDeclarations(new RoutePermission(new ContractFrame));
        $person = new Route(['POST'], 'api/v1/people/{personId}/samples', ['uses' => ReadSample::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::eachRecord(Permission::CertificationsCertificationHoldingCreate), ...$rest]]);

        $declared = $operations->read($person);
        $plain = $operations->read($this->route([CheckPermission::eachRecord(Permission::CertificationsCertificationHoldingCreate), ...$rest]));

        $this->assertSame([true, true, [VisibilityClass::Name], false], [$declared->asksEachRecord, $declared->namesPathPerson, $declared->pathPersonClasses, $declared->asksForEveryRecord()]);
        $this->assertSame([true, false], [$plain->asksEachRecord, $plain->namesPathPerson], 'A path that names no person names nobody.');
    }

    public function test_own_records_may_be_declared_for_a_permission_an_audience_or_a_tokens_subject_gives(): void
    {
        $rest = [RateLimit::using(RateLimitClass::SignedInMember), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];

        foreach ([Permission::MessagesDocumentMineView, Permission::MembersHandOverUse, Permission::MembersSignInOwn] as $permission) {
            $declared = (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($this->route([CheckPermission::ownRecords($permission), ...$rest]));

            $this->assertSame([true, false], [$declared->ownRecordsOnly, $declared->asksForEveryRecord()], $permission->value);
        }
    }

    public function test_a_limit_counted_by_target_reads_back_and_each_way_it_breaks_the_rules_is_a_problem(): void
    {
        $rest = [CheckPermission::using(Permission::MembersPersonUpdate), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $operations = new OperationDeclarations(new RoutePermission(new ContractFrame));
        $byField = new Route(['POST'], 'api/v1/samples/{sampleId}/aims', ['uses' => AimSample::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, ...$rest, RateLimit::using(RateLimitClass::Admin), CountTarget::field('code')]]);
        $byPath = new Route(['POST'], 'api/v1/samples/{sampleId}/changes', ['uses' => ChangeSample::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, ...$rest, RateLimit::using(RateLimitClass::Admin), CountTarget::pathRecord('sampleId')]]);

        $this->assertSame('field:code', $operations->read($byField)->rateLimitTarget?->text());
        $this->assertSame(['by' => 'pathRecord', 'name' => 'sampleId'], $operations->read($byPath)->rateLimitTarget?->contract());
        $this->assertSame('caller', $operations->read($this->route([...$rest, RateLimit::using(RateLimitClass::SignedInMember), CountTarget::caller()]))->rateLimitTarget?->text());
        $bySetting = $operations->read($this->route([...$rest, RateLimit::using(RateLimitClass::SignedInMember), CountTarget::caller('sampleSearchesPerMinute')]))->rateLimitTarget;
        $this->assertSame(['caller:sampleSearchesPerMinute', ['by' => 'caller', 'setting' => 'sampleSearchesPerMinute']], [$bySetting?->text(), $bySetting?->contract()]);
        $this->assertNull($operations->read($this->route([...$rest, RateLimit::using(RateLimitClass::Admin)]))->rateLimitTarget);
        $this->assertContains('declares a target to count, caller, and its rate limit class integration counts none', $this->problems([...$rest, RateLimit::using(RateLimitClass::Integration), CountTarget::caller()]));
        $this->assertContains('counts its limit by the field name, which its form request does not declare', $this->problems([...$rest, RateLimit::using(RateLimitClass::Admin), CountTarget::field('name')]));
        $this->assertContains('counts its limit by the field address, which its form request does not declare', $this->problems([...$rest, RateLimit::using(RateLimitClass::Admin), CountTarget::typedAddress('address')]));
        $this->assertContains("counts its limit by the path's parameter eventId, which its path does not have", $this->problems([...$rest, RateLimit::using(RateLimitClass::Admin), CountTarget::pathRecord('eventId')]));
        $this->assertContains("declares a target to count that is not a field, a path's parameter or the caller: everyone", $this->problems([...$rest, RateLimit::using(RateLimitClass::Admin), CountTarget::class.':everyone']));
        $this->assertContains("declares a target to count that is not a field, a path's parameter or the caller: field", $this->problems([...$rest, RateLimit::using(RateLimitClass::Admin), CountTarget::class.':field']));
        $this->assertContains('declares CountTarget twice', $this->problems([...$rest, RateLimit::using(RateLimitClass::Admin), CountTarget::caller(), CountTarget::caller()]));
    }

    public function test_a_limit_that_counts_marked_answers_reads_back_defaults_to_false_and_any_other_second_word_is_a_problem(): void
    {
        $rest = [CheckPermission::using(Permission::MembersPersonUpdate), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $operations = new OperationDeclarations(new RoutePermission(new ContractFrame));

        $marked = $operations->read($this->route([...$rest, RateLimit::countingMarkedAnswers(RateLimitClass::Integration)]));
        $plain = $operations->read($this->route([...$rest, RateLimit::using(RateLimitClass::Integration)]));

        $this->assertSame([RateLimitClass::Integration, true], [$marked->rateLimitClass, $marked->countsMarkedAnswers]);
        $this->assertSame([RateLimitClass::Integration, false], [$plain->rateLimitClass, $plain->countsMarkedAnswers]);
        $this->assertSame([], array_values(array_filter($this->problems([...$rest, RateLimit::countingMarkedAnswers(RateLimitClass::Integration)]), static fn (string $problem): bool => str_contains($problem, 'rate limit'))), 'The one second word it takes is no problem.');
        $this->assertContains("declares its rate limit class with the word 'countsEverything', where it takes only countsMarkedAnswers", $this->problems([...$rest, RateLimit::using(RateLimitClass::Integration).',countsEverything']));
        $this->assertContains('declares rate limit class with 3 values, where it takes one', $this->problems([...$rest, RateLimit::countingMarkedAnswers(RateLimitClass::Integration).',again']));
    }

    public function test_a_field_a_limit_is_counted_by_is_one_of_one_spelling_at_the_top_of_the_input_and_always_has_a_value(): void
    {
        $rest = [CheckPermission::using(Permission::MembersPersonUpdate), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything), RateLimit::using(RateLimitClass::Admin)];
        $aimed = fn (string $target): array => (new OperationDeclarations(new RoutePermission(new ContractFrame)))->problems(new Route(['POST'], 'api/v1/samples/{sampleId}/aims', ['uses' => AimTargets::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, ...$rest, $target]]));
        $spellings = 'whose rules let one value be sent in more than one spelling: a field a limit is counted by is a public id, a list of values or integer:strict';

        foreach (['code', 'type', 'count', 'listedType'] as $field) {
            $this->assertSame([], array_values(array_filter($aimed(CountTarget::field($field)), static fn (string $problem): bool => str_contains($problem, 'counts its limit'))), $field);
        }
        $this->assertSame([], array_values(array_filter($aimed(CountTarget::typedAddress('address')), static fn (string $problem): bool => str_contains($problem, 'counts its limit'))));
        $this->assertContains('counts its limit by the field price.amount, which is not at the top of its input', $aimed(CountTarget::field('price.amount')));
        $this->assertContains("counts its limit by the field price, {$spellings}", $aimed(CountTarget::field('price')));
        $this->assertContains("counts its limit by the field tags, {$spellings}", $aimed(CountTarget::field('tags')));
        $this->assertContains("counts its limit by the field name, {$spellings}", $aimed(CountTarget::field('name')));
        $this->assertContains("counts its limit by the field loose, {$spellings}", $aimed(CountTarget::field('loose')));
        $this->assertContains('counts its limit by the field note, which may be left out and declares no value it is then taken to be', $aimed(CountTarget::field('note')));
        $this->assertContains('counts its limit by the field maybe, which may be sent as null', $aimed(CountTarget::field('maybe')));
        $this->assertContains('counts its limit by the field secret, which is a secret input and is never counted by its value', $aimed(CountTarget::field('secret')));
        $this->assertContains('counts its limit by the address in the field count, which is not text', $aimed(CountTarget::typedAddress('count')));
    }

    public function test_an_idempotency_key_required_reads_back_answers_its_refusal_and_needs_the_key_kept(): void
    {
        $rest = [CheckPermission::using(Permission::MembersPersonUpdate), RateLimit::using(RateLimitClass::Admin), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];

        $required = (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($this->route([...$rest, KeepIdempotency::class, RequireIdempotencyKey::class]));
        $kept = (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($this->route([...$rest, KeepIdempotency::class]));

        $this->assertSame([true, true], [$required->takesIdempotencyKey, $required->requiresIdempotencyKey]);
        $this->assertContains(RefusalCode::IdempotencyKeyNeeded, $required->answerableRefusals());
        $this->assertFalse($kept->requiresIdempotencyKey);
        $this->assertNotContains(RefusalCode::IdempotencyKeyNeeded, $kept->answerableRefusals());
        $this->assertContains('declares RequireIdempotencyKey, and does not keep idempotency: it declares KeepIdempotency beside it', $this->problems([...$rest, RequireIdempotencyKey::class]));
        $this->assertContains('gives RequireIdempotencyKey a value, where it takes none', $this->problems([...$rest, KeepIdempotency::class, RequireIdempotencyKey::class.':always']));
    }

    public function test_a_file_or_a_form_body_is_never_a_first_party_operations(): void
    {
        $firstParty = [CheckPermission::public(), RateLimit::using(RateLimitClass::SignIn), CheckReauthentication::using(Reauthentication::None), CheckScope::none(), OperationDeclarations::FIRST_PARTY_ONLY];
        $file = new Route(['PUT'], 'api/v1/sketches/{sketchId}/picture', ['uses' => PutSketchPicture::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, ...$firstParty]]);
        $form = new Route(['POST'], 'api/v1/sketchUnsubscribes', ['uses' => UnsubscribeSketch::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, ...$firstParty]]);

        $this->assertContains('declares FirstPartyOnly, and its form request SketchPictureRequest takes a file or a form as its body, which no first-party operation takes', (new OperationDeclarations(new RoutePermission(new ContractFrame)))->problems($file));
        $this->assertContains('declares FirstPartyOnly, and its form request SketchUnsubscribeRequest takes a file or a form as its body, which no first-party operation takes', (new OperationDeclarations(new RoutePermission(new ContractFrame)))->problems($form));
    }

    public function test_each_of_the_four_left_out_is_a_problem(): void
    {
        $four = [CheckPermission::using(Permission::MembersPersonView), RateLimit::using(RateLimitClass::Admin), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $what = ['permission', 'rate limit class', 'reauthentication', 'scopes'];
        foreach ($four as $index => $declaration) {
            $without = array_values(array_diff($four, [$declaration]));

            $this->assertContains("declares no {$what[$index]}", $this->problems($without));
        }
    }

    public function test_a_declaration_made_twice_or_outside_the_catalogue_is_a_problem(): void
    {
        $problems = $this->problems([
            CheckPermission::class.':members.nothing', RateLimit::using(RateLimitClass::Admin), RateLimit::using(RateLimitClass::Admin),
            CheckReauthentication::class.':sometimes', CheckScope::using(TokenScope::Everything), DeclareRefusals::class.':noSuchCode', AnswerStatus::using(200),
        ]);

        $this->assertContains("names the permission 'members.nothing', which is not in the catalogue", $problems);
        $this->assertContains('declares RateLimit twice', $problems);
        $this->assertContains("names the reauthentication 'sometimes', which is not in the catalogue", $problems);
        $this->assertContains("names the refusal code 'noSuchCode', which is not in the catalogue", $problems);
        $this->assertContains('declares an answer status that is not 201, 202 or 204', $problems);
    }

    public function test_a_public_operation_with_a_scope_and_one_that_is_not_without_are_problems(): void
    {
        $this->assertContains('a public operation lists no scope, and every other lists at least one',
            $this->problems([CheckPermission::public(), RateLimit::using(RateLimitClass::PublicReading), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)]));
        $this->assertContains('a public operation lists no scope, and every other lists at least one',
            $this->problems([CheckPermission::using(Permission::MembersPersonView), RateLimit::using(RateLimitClass::Admin), CheckReauthentication::using(Reauthentication::None), CheckScope::none()]));
    }

    public function test_a_controller_outside_the_operations_namespace_is_a_problem(): void
    {
        $problems = $this->problems([CheckPermission::public(), RateLimit::using(RateLimitClass::PublicReading), CheckReauthentication::using(Reauthentication::None), CheckScope::none()]);

        $this->assertSame(['names the controller '.ReadSample::class.', which is not App\\Http\\Controllers\\Api\\<Tag>\\<OperationId>'], $problems);
    }

    public function test_an_operation_about_the_person_its_path_names_says_so_and_only_where_the_path_names_one(): void
    {
        $rest = [RateLimit::using(RateLimitClass::Admin), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $about = new Route(['GET'], 'api/v1/people/{personId}/samples', ['uses' => ReadSample::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::namingPerson(Permission::SystemRoleView, Permission::SystemRoleMineView), ...$rest]]);

        $declared = (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($about);

        $this->assertSame([Permission::SystemRoleView, true, false], [$declared->permission, $declared->namesPathPerson, $declared->ownRecordsOnly]);
        $this->assertFalse((new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($this->route([CheckPermission::using(Permission::SystemRoleView, Permission::SystemRoleMineView), ...$rest]))->namesPathPerson);
        $this->assertContains('declares that it names the person its path names, and its path names no personId and no record of one person', $this->problems([CheckPermission::namingPerson(Permission::SystemRoleView, Permission::SystemRoleMineView), ...$rest]));
        $record = new Route(['GET'], 'api/v1/memberships/{membershipId}/neighbors', ['uses' => ReadMembershipNeighbors::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::namingPerson(Permission::MembersMembershipList), ...$rest]]);
        $this->assertNotContains('declares that it names the person its path names, and its path names no personId and no record of one person', (new OperationDeclarations(new RoutePermission(new ContractFrame)))->problems($record), 'A path that names a record of one person names that person too.');
        $this->assertTrue((new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($record)->namesPathPerson);
    }

    public function test_an_operation_whose_answer_is_one_persons_record_is_about_the_person_its_path_names_by_its_type(): void
    {
        $rest = [RateLimit::using(RateLimitClass::Admin), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
        $person = new Route(['GET'], 'api/v1/people/{personId}', ['uses' => ReadPerson::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::using(Permission::MembersPersonView), ...$rest]]);
        $membership = new Route(['PUT'], 'api/v1/memberships/{membershipId}/end', ['uses' => EndMembership::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::using(Permission::MembersMembershipAssign), ...$rest]]);
        $marked = new Route(['GET'], 'api/v1/people/{personId}', ['uses' => ReadPerson::class.'@__invoke', 'middleware' => [OperationDeclarations::GROUP, CheckPermission::namingPerson(Permission::MembersPersonView), ...$rest]]);

        $readPerson = (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($person);
        $endMembership = (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($membership);

        $this->assertTrue($readPerson->namesPathPerson);
        $this->assertSame([VisibilityClass::Name], $readPerson->pathPersonClasses, 'A person is answered by their id and name, which are always there.');
        $this->assertTrue($endMembership->namesPathPerson, 'A record of one person names that person by its answer, whatever its path calls it.');
        $this->assertSame([VisibilityClass::Account, VisibilityClass::Name], $endMembership->pathPersonClasses, 'A membership is its account fields with its holder named whole.');
        $this->assertFalse((new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($this->route([CheckPermission::using(Permission::SystemRoleView, Permission::SystemRoleMineView), ...$rest]))->namesPathPerson, 'A person record given to every caller names nobody by its type.');
        $this->assertContains('declares that it names the person its path names, which its answer, one person\'s record, says already', (new OperationDeclarations(new RoutePermission(new ContractFrame)))->problems($marked));
    }

    public function test_a_route_that_takes_a_step_off_is_a_problem_and_is_not_read(): void
    {
        $route = $this->route([CheckPermission::using(Permission::MembersPersonView), RateLimit::using(RateLimitClass::Admin), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)])
            ->withoutMiddleware([CheckPermission::class, CheckScope::class]);

        $this->assertContains('takes the step '.CheckPermission::class.' off its route, where no operation leaves out a step of the layer', (new OperationDeclarations(new RoutePermission(new ContractFrame)))->problems($route));
        $this->assertContains('takes the step '.CheckScope::class.' off its route, where no operation leaves out a step of the layer', (new OperationDeclarations(new RoutePermission(new ContractFrame)))->problems($route));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('takes the step '.CheckPermission::class.' off its route');

        (new OperationDeclarations(new RoutePermission(new ContractFrame)))->read($route);
    }

    public function test_the_two_declarations_made_where_they_apply_read_back_and_default_to_false(): void
    {
        $keyAlone = [CheckPermission::public(), RateLimit::using(RateLimitClass::SignIn), CheckReauthentication::using(Reauthentication::None), CheckScope::none()];
        $operations = new OperationDeclarations(new RoutePermission(new ContractFrame));

        $firstParty = $operations->read($this->route([...$keyAlone, OperationDeclarations::FIRST_PARTY_ONLY, OperationDeclarations::KEEPS_OWN_TRANSACTIONS]));
        $plain = $operations->read($this->route($keyAlone));

        $this->assertSame([true, true], [$firstParty->firstParty, $firstParty->keepsOwnTransactions]);
        $this->assertSame([false, false], [$plain->firstParty, $plain->keepsOwnTransactions]);
        $this->assertTrue($operations->declaresFirstParty($this->route([...$keyAlone, OperationDeclarations::FIRST_PARTY_ONLY])));
        $this->assertTrue($operations->declaresFirstParty($this->route([...$keyAlone, OperationDeclarations::FIRST_PARTY_ONLY.':maybe'])), 'A declaration given a value is still read as made, for the step that must not stop at it.');
        $this->assertFalse($operations->declaresFirstParty($this->route($keyAlone)));
        $this->assertContains('declares FirstPartyOnly twice', $this->problems([...$keyAlone, OperationDeclarations::FIRST_PARTY_ONLY, OperationDeclarations::FIRST_PARTY_ONLY]));
        $this->assertContains('gives KeepsOwnTransactions a value, where it takes none', $this->problems([...$keyAlone, OperationDeclarations::FIRST_PARTY_ONLY, OperationDeclarations::KEEPS_OWN_TRANSACTIONS.':yes']));
    }

    public function test_a_first_party_operation_can_be_refused_the_mark_whatever_its_permission_and_a_signed_in_one_a_sign_in(): void
    {
        $operations = new OperationDeclarations(new RoutePermission(new ContractFrame));
        $keyAlone = $operations->read($this->route([CheckPermission::public(), RateLimit::using(RateLimitClass::SignIn), CheckReauthentication::using(Reauthentication::None), CheckScope::none(), OperationDeclarations::FIRST_PARTY_ONLY]));
        $withToken = $operations->read($this->route([CheckPermission::using(Permission::MembersSignInOwn), RateLimit::using(RateLimitClass::SignIn), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything), OperationDeclarations::FIRST_PARTY_ONLY]));
        $public = $operations->read($this->route([CheckPermission::public(), RateLimit::using(RateLimitClass::SignIn), CheckReauthentication::using(Reauthentication::None), CheckScope::none()]));

        $this->assertContains(RefusalCode::PermissionMissing, $keyAlone->answerableRefusals());
        $this->assertNotContains(RefusalCode::SignInNeeded, $keyAlone->answerableRefusals(), 'A key alone names no sign-in session for the browser to be signed in to.');
        $this->assertNotContains(RefusalCode::ScopeExcludes, $keyAlone->answerableRefusals());
        $this->assertContains(RefusalCode::SignInNeeded, $withToken->answerableRefusals());
        $this->assertSame(1, count(array_keys($withToken->answerableRefusals(), RefusalCode::PermissionMissing, true)));
        $this->assertNotContains(RefusalCode::SignInNeeded, $public->answerableRefusals());
    }

    public function test_a_route_file_whose_name_begins_frontend_is_loaded_under_the_first_party_declaration(): void
    {
        $this->assertSame([OperationDeclarations::GROUP, OperationDeclarations::FIRST_PARTY_ONLY], OperationDeclarations::routeFileMiddleware('/server/routes/api/frontendSignIn.php'));
        $this->assertSame([OperationDeclarations::GROUP], OperationDeclarations::routeFileMiddleware('/server/routes/api/signIn.php'));
        $this->assertSame([OperationDeclarations::GROUP], OperationDeclarations::routeFileMiddleware('/server/routes/frontend/api/people.php'), 'The file\'s own name decides, never its folder.');
    }

    /**
     * The problems of a route with these declarations.
     *
     * @param  list<string>  $middleware  The declarations.
     * @return list<string>
     */
    private function problems(array $middleware): array
    {
        return (new OperationDeclarations(new RoutePermission(new ContractFrame)))->problems($this->route($middleware));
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
