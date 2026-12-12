<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The migration that keeps a plugin fault's action in a column of its own (docs/design.md INT-11, ADM-4,
 * D204): the table is put back as it was, without the column, inside a transaction that is rolled back,
 * faults are written as the code before it wrote them, with the action and a colon at the start of the
 * summary, and the migration is run on them. Each start moves into the new column, the summary keeps its
 * words alone, a colon later in the words stays where it is, and a summary with no action keeps its words
 * and an empty action. The column is then required.
 */
final class PluginFaultActionMigrationTest extends IntegrationsTestCase
{
    public function test_the_start_of_each_stored_summary_moves_into_the_faults_action(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $rows = [
            'messageTransportInterface.send: It threw RuntimeException.' => ['messageTransportInterface.send', 'It threw RuntimeException.'],
            'paymentInterface.refund: It refused with code invalidArgument. Its words: held back.' => ['paymentInterface.refund', 'It refused with code invalidArgument. Its words: held back.'],
            'It took 31.0 seconds, past the limit of 30.' => ['', 'It took 31.0 seconds, past the limit of 30.'],
        ];
        $window = $this->app->make(MigrationWindow::class);
        $written = [];

        DB::beginTransaction();
        try {
            $window->during(function () use ($rows, $plugin, &$written): void {
                DB::statement('ALTER TABLE plugin_faults DROP COLUMN action');
                foreach (array_keys($rows) as $summary) {
                    $id = $this->ids->next()->value;
                    $written[$id] = $summary;
                    DB::table('plugin_faults')->insert(['public_id' => $id, 'plugin_id' => $plugin->recordId, 'type' => 'threw', 'summary' => $summary, 'occurred_at' => now()]);
                }
                (require database_path('migrations/2026_11_14_540408_keep_the_action_of_a_plugin_fault_apart.php'))->up();
            });

            $moved = [];
            foreach (DB::table('plugin_faults')->whereIn('public_id', array_keys($written))->get(['public_id', 'action', 'summary']) as $row) {
                $moved[$written[(string) $row->public_id]] = [$row->action, $row->summary];
            }
            ksort($moved);
            $expected = $rows;
            ksort($expected);
            $this->assertSame($expected, $moved);
            $nullable = DB::selectOne("SELECT is_nullable FROM information_schema.columns WHERE table_name = 'plugin_faults' AND column_name = 'action'");
            $this->assertNotNull($nullable);
            $this->assertSame('NO', $nullable->is_nullable, 'Every fault has an action once the migration has run.');
        } finally {
            DB::rollBack();
        }
        $this->assertTrue(Schema::hasColumn('plugin_faults', 'action'));
    }
}
