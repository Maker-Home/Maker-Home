<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\PublicIdGenerator;
use Illuminate\Routing\Route;
use Tests\ApiTestCase;
use Tests\Support\Api\EveryRecordPermissionAnswer;
use Tests\Support\Api\ScriptedCallerIdentifier;

/**
 * A path that names no record gives a relationship nothing to reach (docs/design.md SEC-10, PRM-15): the
 * API layer asks the permission function whether the caller holds the permission for every record, and
 * refuses as not permitted otherwise; an operation on the caller's own records alone declares so and is
 * not asked. Every operation built is held to the rule.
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
        $asked = [];
        $own = [];
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (! $operations->isOperation($route) || $route->parameterNames() !== []) {
                continue;
            }
            $declared = $operations->read($route);
            if ($declared->asksForEveryRecord()) {
                $asked[] = $declared->operationId;
            } elseif ($declared->ownRecordsOnly) {
                $own[] = $declared->operationId;
            }
        }
        sort($asked);
        sort($own);

        $this->assertSame(['listGivenRoles', 'listPermissions', 'listRoles'], $asked, 'Each list whose permission a relationship could give.');
        $this->assertSame(['listQueues', 'readCurrentToken', 'requestFreshProof', 'revokeCurrentToken'], $own, 'Each acts on the token or the session in use, or lists the queues given to the caller\'s roles.');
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
