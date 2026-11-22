<?php

declare(strict_types=1);

namespace App\Console\Commands\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Services\HardwareReleases\HardwareReleaseKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Makes the key a type of hardware's releases are signed with, or replaces it (docs/design.md HW-15,
 * SEC-4), and prints its public half as the block each piece of the type installs, `release.pub` on a
 * reader. The private half is never printed.
 *
 * Without `--replace` it makes a key only where the type has none; where the type has one, it makes
 * nothing and prints the public half in place, so a piece installed later can be given it. With
 * `--replace` it makes a new one: every piece of that type then refuses every release until the new
 * block is installed on it by hand.
 *
 *     mh hardware make-release-key --type=reader
 *     mh hardware make-release-key --type=reader --replace
 */
#[Signature('mh:hardware:make-release-key
    {--type= : The type of hardware, such as reader}
    {--replace : Replace the key in place; every piece of that type must then be visited to install the new public key}')]
#[Description('Create the key a type of hardware\'s releases are signed with and print its public key; where one exists, print its public key and change nothing unless --replace is given')]
final class MakeReleaseKeyCommand extends Command
{
    /**
     * Make or replace the key, and print its public half.
     *
     * @param  HardwareReleaseKeys  $keys  The keys.
     */
    public function handle(HardwareReleaseKeys $keys): int
    {
        $given = $this->option('type');
        $type = is_string($given) ? HardwareType::tryFrom($given) : null;
        if ($type === null || $type->releases() === null) {
            $taking = array_values(array_filter(HardwareType::cases(), static fn (HardwareType $each): bool => $each->releases() !== null));
            $this->error('Say which type of hardware with --type: '.implode(', ', array_map(static fn (HardwareType $each): string => $each->value, $taking)).'. Nothing was changed.');

            return self::FAILURE;
        }
        if ($this->option('replace') === true) {
            $keys->replace($type);
            $this->info("A new release key for {$type->value} is in place. Install this public key on each {$type->value} by hand: until then it refuses every update.");
        } elseif (! $keys->make($type)) {
            $this->info("A release key for {$type->value} is in place already and was not replaced. Its public key:");
            $this->output->write((string) $keys->publicKey($type));
            $this->line("--replace makes a new one, and replacing it means a visit to each {$type->value} to install the new public key.");

            return self::SUCCESS;
        } else {
            $this->info("A release key for {$type->value} is in place. Install this public key on each {$type->value}:");
        }
        $this->output->write((string) $keys->publicKey($type));

        return self::SUCCESS;
    }
}
