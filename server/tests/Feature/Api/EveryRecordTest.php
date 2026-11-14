<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\PublicIdGenerator;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Tests\ApiTestCase;
use Tests\Support\Api\EveryRecordPermissionAnswer;
use Tests\Support\Api\Operations\ReadSampleStatus;
use Tests\Support\Api\ScriptedCallerIdentifier;

/**
 * A path that names no record gives a relationship nothing to reach (docs/design.md SEC-10, PRM-15): the
 * API layer asks the permission function whether the caller holds the permission for every record, and
 * refuses as not permitted otherwise; an operation on the caller's own records alone declares so and is
 * not asked, for a permission that `own`, `queueRole`, `audience` or `scopeSubject` gives. Every operation
 * built is held to the rule, with no list of them kept here, so an operation added edits nothing.
 */
final class EveryRecordTest extends ApiTestCase
{
    public function test_a_caller_who_holds_the_permission_only_through_a_relationship_is_refused_a_list_that_names_no_record(): void
    {
        $answers = $this->answers(forEveryRecord: false);

        $this->callOperation('GET', '/api/v1/roles', headers: ['Authorization' => 'Bearer member'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame([Permission::SystemRoleView], $answers->askedForEveryRecord);
    }

    public function test_a_caller_who_holds_the_permission_for_every_record_is_answered(): void
    {
        $this->answers(forEveryRecord: true);

        $this->callOperation('GET', '/api/v1/roles', headers: ['Authorization' => 'Bearer member'])->assertStatus(200);
    }

    public function test_every_built_operation_whose_path_names_no_record_is_asked_for_every_record_or_acts_on_own_records_alone(): void
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $checked = 0;
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (! $operations->isOperation($route) || $route->parameterNames() !== []) {
                continue;
            }
            $declared = $operations->read($route);
            $relationships = $declared->permission?->relationships() ?? [];
            if ($relationships === []) {
                $this->assertFalse($declared->ownRecordsOnly || $declared->asksForEveryRecord(), "{$declared->operationId}: no relationship gives its permission, so the step for the operation has asked already.");

                continue;
            }
            $checked++;
            $this->assertNotSame($declared->ownRecordsOnly, $declared->asksForEveryRecord(), "{$declared->operationId}: asked for every record, or on own records alone, and never both.");
            if ($declared->ownRecordsOnly) {
                $this->assertNotSame([], array_intersect(array_map(static fn (Relationship $relationship): string => $relationship->value, CheckPermission::OWN_RECORD_RELATIONSHIPS), array_map(static fn (Relationship $relationship): string => $relationship->value, $relationships)), "{$declared->operationId}: a relationship that reaches the caller's own records gives its permission.");
            }
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function test_an_operation_for_own_records_with_an_audience_permission_passes_the_walk_and_is_not_asked_for_every_record(): void
    {
        $answers = $this->answers(forEveryRecord: false);
        $routes = [];
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use (&$routes): void {
            $routes[] = Routes::get('/samplePages', ReadSampleStatus::class)->middleware([
                CheckPermission::ownRecords(Permission::MessagesPageRead),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckFreshProof::using(FreshProof::None),
                CheckScope::using(TokenScope::Everything),
            ]);
        });

        $this->assertSame([], array_values(array_filter($this->app->make(OperationDeclarations::class)->problems($routes[0]), static fn (string $problem): bool => ! str_contains($problem, 'names the controller'))));
        $this->callOperation('GET', '/api/v1/samplePages', headers: ['Authorization' => 'Bearer member'])->assertStatus(200);
        $this->assertSame([], $answers->askedForEveryRecord);
    }

    /**
     * Bind a caller with a person's token and a permission function that lets them use any operation,
     * and answers the question for every record as told.
     *
     * @param  bool  $forEveryRecord  What it answers for every record.
     */
    private function answers(bool $forEveryRecord): EveryRecordPermissionAnswer
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $callers = new ScriptedCallerIdentifier;
        $callers->accept('member', new Caller(CredentialKind::Token, $ids->next(), $ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $answers = new EveryRecordPermissionAnswer($forEveryRecord);
        $this->app->instance(PermissionAnswer::class, $answers);

        return $answers;
    }
}
