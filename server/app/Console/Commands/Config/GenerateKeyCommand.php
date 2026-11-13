<?php

declare(strict_types=1);

namespace App\Console\Commands\Config;

use App\Support\Secrets\MasterKeyGenerator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh config generate-key`: make a master encryption key in the form `MH_ENCRYPTION_KEY` takes
 * (docs/design.md SEC-4, SEC-64) and print it for the person to put in the environment.
 *
 * It needs no key of its own, so it runs on a machine that has none yet; it writes nothing and keeps no
 * copy. A replacement key is given the next version, so the values made under the old one can still be
 * read while they are encrypted again. Laravel's own `key:generate` is never used: Laravel's key is
 * derived from this one.
 */
#[Signature('mh:config:generate-key
    {--key-version=1 : The version to give the key: 1 for a new system, one more than the current key\'s when replacing it}')]
#[Description('Generate the master encryption key for the environment')]
final class GenerateKeyCommand extends Command
{
    /**
     * Print a new master key.
     *
     * @param  MasterKeyGenerator  $keys  Makes the key.
     */
    public function handle(MasterKeyGenerator $keys): int
    {
        $given = (string) $this->option('key-version');
        if (preg_match('/^[1-9][0-9]{0,8}$/', $given) !== 1) {
            $this->error("The key version is a whole number from 1 up; '{$given}' is not that.");

            return self::FAILURE;
        }
        $version = (int) $given;

        $key = $keys->generate($version);
        $this->line('A new master encryption key, version '.$version.' (one derived key per purpose):');
        $this->newLine();
        $this->line("  MH_ENCRYPTION_KEY='".$key->toText()."'");
        $this->newLine();
        $this->line('Put it in the environment of every server process. It is not stored anywhere else:');
        $this->line('lose it and every stored secret is lost with it, so keep the sealed copies as the operating procedure says.');
        $this->line('When replacing a key, put the old one in MH_ENCRYPTION_KEY_PREVIOUS until every value is encrypted again.');

        return self::SUCCESS;
    }
}
