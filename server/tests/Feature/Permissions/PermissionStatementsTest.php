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
 * given it, and a personal token narrowed to one area without the admin work, so a second source of
 * permissions adds nothing to their answers, and a holder of nothing pays what a holder of a role with
 * no carried permission pays.
 *
 * What each count is. A person, holding nothing: the person, their holdings, the roles and the lists of
 * permissions of those holdings (asked even where there are none), their certifications that carry
 * permissions, and their roles that need a certification. A holder of a certification that carries
 * nothing: the same, since it is no holding. An admin: the person, their holdings, their role and its
 * list, then whether their powers are live (the session, its last use, the person, a suspension now, the
 * last suspension, the last change of sign-in address, a second factor set up, the last use again), and
 * the stamp of the holding's use, read first and, never stamped before, written. A key: the key, whether its maker was merged, the maker, a suspension
 * now, and the maker's holdings, roles and lists, which a key never outgrows. A narrowed token: nothing,
 * since its scope refuses it before anything is read.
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

        $this->assertSame(['member' => 6, 'certified' => 6, 'admin' => 14, 'key' => 7, 'narrowed' => 0], ApiTestCase::withoutTags($counts), 'The statements each answer runs, as the class comment counts them.');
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
