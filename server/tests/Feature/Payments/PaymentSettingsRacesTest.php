<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Payments\PaymentPluginUses;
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
        // The change the other process sends, whole, is one this plugin may take while it is on: so a refusal
        // can come only from the Disable, and not from anything an earlier test left.
        $change = ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => [$plugin->id->value]];
        $this->assertNull($this->app->make(PaymentPluginUses::class)->problem($change), 'The change is refused while the plugin is on.');
        DB::beginTransaction();
        try {
            $off = $this->app->make(PluginAdministration::class)->changeState($this->installed($plugin->name()), PluginState::Off);
            $this->assertInstanceOf(InstalledPlugin::class, $off, 'Nothing named the plugin when the Disable checked.');
            $process = proc_open([PHP_BINARY, '-r', ConcurrentPluginUsesChange::command($plugin->id->value, $this->folders->root)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $ready = (string) fgets($pipes[1]);
            $this->assertMatchesRegularExpression('/^ready [1-9][0-9]*\n$/', $ready, 'The change did not get ready.');
            $waited = $this->waitsOnALock((int) substr(trim($ready), strlen('ready ')));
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

        $this->assertTrue($waited, "The change did not wait for the Disable. It answered: {$answer} {$errors}");
        $this->assertSame('', $errors);
        $this->assertSame("invalidArgument\n".json_encode(['patch' => PaymentPluginUses::NOT_ON], JSON_THROW_ON_ERROR), $answer, 'The change is refused because the plugin is off.');
        $this->assertSame(PluginState::Off, $this->installed($plugin->name())->state);
        $stored = DB::table('settings')->where('name', PaymentsSettings::PLUGIN_USES)->value('value');
        $this->assertStringNotContainsString($plugin->id->value, (string) $stored, 'The matrix never names a plugin that is off.');
    }

    /**
     * Whether the other process's connection comes to wait on a lock while the Disable holds its locks,
     * asked again until it does or the time runs out. It reads the locks alone, which are read afresh at each
     * ask: the sessions' activity is read once in a transaction and kept until it ends, so a connection
     * opened after the first ask would never be seen in it.
     *
     * @param  int  $backend  The other process's connection, as the server numbers it.
     */
    private function waitsOnALock(int $backend): bool
    {
        $until = hrtime(true) + (int) (self::MOST_WAIT_SECONDS * 1e9);
        while (hrtime(true) < $until) {
            $asked = DB::selectOne('SELECT count(*) AS waiting FROM pg_locks WHERE NOT granted AND pid = ?', [$backend]);
            if ((int) $asked->waiting > 0) {
                return true;
            }
        }

        return false;
    }
}
