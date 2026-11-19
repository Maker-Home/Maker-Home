<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Services\Audit\AuditPath;
use App\Services\Audit\MigrationWindow;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditPathViolation;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The entry a database migration writes for what it renamed (docs/design.md OPS-11, AUD-1): the audit
 * path records it only while a migration runs and only as the system's doing, so no caller can write an
 * entry that says names were changed.
 */
final class RecordRenameTest extends TestCase
{
    public function test_a_rename_is_recorded_only_inside_a_migration_by_the_system(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        $this->assertFalse($this->recorded(FakeActorContext::job('migration:sample')), 'Outside a migration, it is refused.');
        $this->assertFalse($window->during(fn (): bool => $this->recorded(FakeActorContext::person())), 'A person acting is refused, even inside a migration.');
        $this->assertTrue($window->during(fn (): bool => $this->recorded(FakeActorContext::job('migration:sample'))), 'Inside a migration, the system records it.');
    }

    /**
     * Ask for the entry as one actor, in a transaction that is rolled back.
     *
     * @param  Actor  $actor  Who is acting.
     * @return bool Whether an entry was held; false where it was refused.
     */
    private function recorded(Actor $actor): bool
    {
        DB::beginTransaction();
        try {
            return $this->app->make(ActorContext::class)->actingAs($actor, fn (): bool => $this->app->make(AuditPath::class)->recordRename('9999_01_01_000000_a_sample_rename', ['table.old' => ['old', 'new']]));
        } catch (AuditPathViolation) {
            return false;
        } finally {
            DB::rollBack();
        }
    }
}
