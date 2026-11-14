<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Contracts\Settings\ReencryptableStore;
use App\Support\Settings\ReencryptableStores;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Encrypts again under the current keys what is kept under the master key (docs/design.md SEC-64), for
 * when the master key or a part's derived key is replaced: every value of every re-encryptable store the
 * parts registered ({@see ReencryptableStores}) made under a retired master key (one given in
 * `MH_ENCRYPTION_KEY_PREVIOUS`) or an older version of its purpose.
 *
 * It lists each value it would encrypt again with the keys that made it, and changes nothing in a dry
 * run. A write run changes them all in one transaction, through the audit path, as the command line
 * acting for the person named; each value is read again under its store's lock, so one changed meanwhile
 * is encrypted as it is now. A value that no key this process holds can decrypt stops the run, and
 * nothing is changed.
 *
 * Every store of values kept under the master key is registered and encrypts its values again: the
 * settings, provider settings and stores, authenticator secrets, webhook signing secrets, the token
 * signing pair, the audit trail's kept-apart values and the kept idempotent answers. A store whose part
 * could only count its values would have them listed as not covered, and the run, dry or not, would end
 * in failure, because the retired key still decrypts them. A run that ends in success with nothing left
 * under a retired key says so, and only then is the retired key taken out of the environment; the
 * steps of a replacement are in the header of config/app.php.
 *
 *     mh oneoff reencrypt-secrets                                  What would be encrypted again
 *     mh oneoff reencrypt-secrets --dry-run=no --for=<person id>   Encrypt them again
 */
#[Signature('mh:oneoff:reencrypt-secrets')]
#[Description('Encrypt every stored secret again under the current keys')]
final class ReencryptSecretsCommand extends OneOffCommand
{
    /**
     * @param  ReencryptableStores  $stores  Every place values are kept encrypted.
     * @param  ConnectionResolverInterface  $connections  The database, for the run's one transaction.
     */
    public function __construct(
        private readonly ReencryptableStores $stores,
        private readonly ConnectionResolverInterface $connections,
    ) {
        parent::__construct();
    }

    /**
     * List the values under old keys and, when told to, encrypt again those it covers.
     *
     * @param  OneOffRun  $run  The run.
     *
     * @throws \RuntimeException When a value does not decrypt with the keys this process holds.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $rows = [];
        $work = [];
        $uncovered = [];
        foreach ($this->stores->all() as $store) {
            foreach ($store->underOldKeys() as $secret) {
                if ($store->canReencrypt()) {
                    $rows[] = [$store->name(), $secret->id, $secret->keys];
                    $work[] = [$store, $secret];
                } else {
                    $uncovered[] = [$store->name(), $secret->id, $secret->keys];
                }
            }
        }
        $written = $this->confirmChanges($run, ['Store', 'Value', 'Encrypted under'], $rows);
        if ($written) {
            $changed = $this->connections->connection()->transaction(static function () use ($work): int {
                $changed = 0;
                foreach ($work as [$store, $secret]) {
                    /** @var ReencryptableStore $store */
                    $changed += $store->reencrypt($secret) ? 1 : 0;
                }

                return $changed;
            });
            $this->info("Encrypted again: {$changed}.");
        }
        if ($uncovered === []) {
            if ($rows === [] || $written) {
                $this->info('Nothing the stores keep is under a retired key now: a retired master key can leave MH_ENCRYPTION_KEY_PREVIOUS once every server process runs on the current one (config/app.php says the steps).');
            }

            return self::SUCCESS;
        }
        $this->error('Not covered: '.count($uncovered).' values are still encrypted under an old key, and this command cannot encrypt them again yet. Keep the retired key in the environment.');
        $this->table(['Store', 'Value', 'Encrypted under'], $uncovered);

        return self::FAILURE;
    }
}
