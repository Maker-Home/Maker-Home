<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Payments\ConcurrentPluginUsesChange;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * A change in part of the payment settings' matrix while a payment plugin is switched off (docs/design.md
 * PAY-4, INT-15): the Disable holds the plugins' state lock in its transaction, as every change of a
 * plugin's state does, and the change, made as changeSetting makes it in a process of its own, takes that
 * lock before its check, so it waits for the Disable and is then refused. Exactly one of the two wins, and
 * the matrix never names a plugin that is off.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PaymentSettingsRacesTest extends PaymentsTestCase
{
    /** How long the test waits for the change to wait on the Disable, in seconds. */
    private const float MOST_WAIT_SECONDS = 20.0;

    public function test_a_yes_given_by_a_change_in_part_while_the_plugin_is_switched_off_waits_and_is_refused(): void
    {
        $plugin = $this->fakePlugin();
        GivenPaymentPluginUses::remove($this->settings, $plugin);
        DB::beginTransaction();
        try {
            $off = $this->app->make(PluginAdministration::class)->changeState($this->installed($plugin->name()), PluginState::Off);
            $this->assertInstanceOf(InstalledPlugin::class, $off, 'Nothing named the plugin when the Disable checked.');
            $process = proc_open([PHP_BINARY, '-r', ConcurrentPluginUsesChange::command($plugin->id->value, $this->folders->root)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $this->assertSame("ready\n", fgets($pipes[1]), 'The change did not get ready.');
            $waited = $this->waitsOnALock();
            DB::commit();
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "The change failed: {$answer} {$errors}");
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        $this->assertTrue($waited, "The change waited for the Disable. It answered: {$answer} {$errors}");
        $this->assertSame('', $errors);
        $this->assertSame('malformed', $answer, 'The change is refused once the plugin is off.');
        $this->assertSame(PluginState::Off, $this->installed($plugin->name())->state);
        $stored = DB::table('settings')->where('name', PaymentsSettings::PLUGIN_USES)->value('value');
        $this->assertStringNotContainsString($plugin->id->value, (string) $stored, 'The matrix never names a plugin that is off.');
    }

    /**
     * Whether another session of the run's database comes to wait on a lock while the Disable holds its
     * locks, asked again until it does or the time runs out.
     */
    private function waitsOnALock(): bool
    {
        $own = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $until = hrtime(true) + (int) (self::MOST_WAIT_SECONDS * 1e9);
        while (hrtime(true) < $until) {
            $asked = DB::selectOne('SELECT count(*) AS waiting FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE NOT l.granted AND a.datname = current_database() AND l.pid <> ?', [$own]);
            if ((int) $asked->waiting > 0) {
                return true;
            }
        }

        return false;
    }
}
