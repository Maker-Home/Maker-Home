<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Permissions\RolePowers;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Services\Permissions\GrantsMemo;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * A token whose scope does not take a permission is refused by the permission function before it reads anything
 * (PRM-11, P5).
 */
final class ScopeRefusesFirstTest extends CertificationSourcesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The real powers, read from each caller's session, as every answer reads them.
        $this->app->forgetInstance(RolePowers::class);
        $this->app->forgetInstance(PermissionFunction::class);
    }

    public function test_a_token_whose_scope_refuses_the_permission_is_refused_before_any_statement(): void
    {
        $permission = Permission::MembersPersonView;
        [$member] = $this->signedIn();
        [$narrowed] = $this->signedIn([$permission]);
        $session = $this->callers->withPersonalToken($narrowed, [TokenScope::MembersRead])['session'];

        $this->assertNotSame([], $this->statementsOf($this->callers->caller($member), $permission), 'A member\'s answer reads what it needs.');
        $this->assertSame([], $this->statementsOf(new Caller(CredentialType::PersonalToken, $narrowed->publicId(), $session->publicId(), [TokenScope::MembersRead]), $permission), 'A narrowed token is refused before anything is read.');
    }

    /**
     * The statements the permission function sends to answer a caller about a permission.
     *
     * @param  Caller  $caller  The caller.
     * @param  Permission  $permission  The permission.
     * @return list<string>
     */
    private function statementsOf(Caller $caller, Permission $permission): array
    {
        $this->app->make(GrantsMemo::class)->forget();
        $seen = [];
        DB::listen(static function (QueryExecuted $query) use (&$seen): void {
            $seen[] = $query->sql;
        });
        $this->app->make(PermissionFunction::class)->checkOperation($caller, $permission);

        return $seen;
    }
}
