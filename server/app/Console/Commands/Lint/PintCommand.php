<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Process\Factory;

/**
 * `mh lint pint`: Laravel's formatter over the server's code (pint.json: the Laravel preset plus
 * `declare(strict_types=1)`), and then over the two entry points with no suffix, `artisan` and the
 * repository's `mh`, which its own search for `*.php` files never finds. It only reports, unless told to
 * fix, and fails when either pass does.
 */
#[Signature('mh:lint:pint {--fix : Rewrite the files instead of only reporting}')]
#[Description('Check the formatting with Pint')]
final class PintCommand extends ToolCommand
{
    /** The entry points with no suffix, from the server's folder. */
    public const array ENTRY_POINTS = ['artisan', '../mh'];

    /**
     * Run Pint.
     *
     * @param  Factory  $processes  Laravel's process runner.
     */
    public function handle(Factory $processes): int
    {
        $pint = $this->option('fix') === true ? ['vendor/bin/pint'] : ['vendor/bin/pint', '--test'];
        $code = $this->runTool($processes, $pint);
        $entryPoints = $this->runTool($processes, [...$pint, ...self::ENTRY_POINTS]);

        return $code !== self::SUCCESS ? $code : $entryPoints;
    }
}
