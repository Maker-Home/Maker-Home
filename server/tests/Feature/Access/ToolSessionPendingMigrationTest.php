<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Services\Access\AccessCheck;
use App\Services\Access\ToolSessions;
use App\Services\Access\ToolSessionsTable;
use App\Services\Audit\MigrationWindow;
use App\Services\Hardware\HardwareAnswers;
use App\Services\Hardware\HardwareService;
use App\Services\Places\PlaceAnswers;
use App\Services\Tools\Tools;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * The server while the migration that adds tool sessions is pending (docs/design.md ACC-9, and the coding
 * standards' "Code survives a pending migration"): a check at a tool is answered and recorded as before,
 * opening no session and locking no tool; a tool is made and changed without its two fields and read as
 * free, on and off for four hours; hardware is read with no session; the list is empty; and nothing is
 * asked of a table that is not there.
 */
final class ToolSessionPendingMigrationTest extends ToolSessionsTestCase
{
    public function test_checks_tools_and_hardware_are_answered_as_before_while_the_migration_is_pending(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE tool_sessions');
                DB::statement('ALTER TABLE tools DROP COLUMN session_mode, DROP COLUMN session_seconds');
            });
            $this->forgetTheTable();
            $before = $this->lastRecord();

            $this->scan($person, $reader)->assertJsonPath('allowed', true)->assertJsonPath('sessionId', '')->assertJsonPath('seconds', 0);
            $this->assertCount(1, $this->recordsAfter($before), 'Recorded as before.');
            $this->readTool($tool)->assertJsonPath('inUse', false)->assertJsonPath('sessionMode', 'onAndOff')->assertJsonPath('sessionSeconds', 14400);
            $this->callOperation('PATCH', '/api/v1/tools/'.$tool, ['sessionMode' => 'onOnly', 'name' => 'Renamed '.$this->ids->next()->value], $this->manager['headers'])->assertStatus(200)->assertJsonPath('sessionMode', 'onAndOff');
            $this->tool(['sessionSeconds' => 600]);
            $this->readHardware($reader['id'])->assertJsonPath('session', null);
            $this->callOperation('GET', '/api/v1/toolSessions', headers: $this->manager['headers'])->assertStatus(200)->assertJsonPath('items', []);
            $this->assertFalse(Schema::hasTable('tool_sessions'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->forgetTheTable();
        }
        $this->assertTrue($this->app->make(ToolSessionsTable::class)->isThere(), 'The table is there once its migration is applied.');
    }

    /**
     * Ask afresh whether the table is there, as a new process would: the answer is made again, and so is
     * every service and controller that holds it.
     */
    private function forgetTheTable(): void
    {
        $this->app->instance(ToolSessionsTable::class, new ToolSessionsTable($this->app->make(ConnectionResolverInterface::class)));
        foreach ([ToolSessions::class, AccessCheck::class, Tools::class, PlaceAnswers::class, HardwareAnswers::class, HardwareService::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
        // A route keeps the controller it made, so each is made again and asks the table afresh.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }
}
