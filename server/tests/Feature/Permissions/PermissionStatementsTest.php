<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Permissions\RolePowers;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Services\Permissions\HoldingsMemo;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * What the permission function costs a caller who holds no certification that carries a permission
 * (docs/design.md PRM-11, P5): the statements one answer runs are pinned for a plain member, a holder of
 * a certification that carries nothing, an admin whose role gives the permission, an integration key
 * given it, and a personal token narrowed to one area without the admin work, at the counts they ran
 * before a certification could carry a permission, so a second source of permissions adds nothing to
 * their answers.
 */
final class PermissionStatementsTest extends CertificationSourcesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The real powers, read from each caller's session, as every answer reads them.
        $this->app->forgetInstance(RolePowers::class);
        $this->app->forgetInstance(PermissionFunction::class);
    }

    public function test_an_answer_runs_the_same_statements_for_a_caller_who_holds_no_certification_that_carries_a_permission(): void
    {
        $permission = Permission::MembersPersonView;
        [$member] = $this->signedIn();
        [$certified] = $this->signedIn();
        $this->grantTo($certified, $this->carrying([]));
        [$admin] = $this->signedIn([$permission]);
        $key = $this->key([$permission]);
        [$narrowed] = $this->signedIn([$permission]);
        $session = $this->callers->withPersonalToken($narrowed, [TokenScope::MembersRead])['session'];
        $callers = [
            'member' => $this->callers->caller($member),
            'certified' => $this->callers->caller($certified),
            'admin' => $this->callers->caller($admin),
            'key' => new Caller(CredentialType::IntegrationKey, integrationKeyId: $key->key->publicId()),
            'narrowed' => new Caller(CredentialType::PersonalToken, $narrowed->publicId(), $session->publicId(), [TokenScope::MembersRead]),
        ];
        $counts = [];
        foreach ($callers as $name => $caller) {
            $this->app->make(HoldingsMemo::class)->forget();
            $counts[$name] = $this->statementsOf(fn (): mixed => $this->app->make(PermissionFunction::class)->forOperation($caller, $permission));
        }

        $this->assertSame(['member' => 4, 'certified' => 4, 'admin' => 13, 'key' => 7, 'narrowed' => 0], ApiTestCase::withoutTags($counts), 'The counts the function ran before a certification could carry a permission.');
    }

    /**
     * How many statements a piece of work ran.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $work();

        return $count;
    }
}
