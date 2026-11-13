<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Process\Factory;

/**
 * `mh lint pint`: Laravel's formatter over the server's code (pint.json: the Laravel preset plus
 * `declare(strict_types=1)`), and then over the two entry points with no suffix, `artisan` and the
 * repository's `mh`, which its own search for `*.php` files never finds. Then the frontend's own Pint
 * over the frontend with its own pint.json, and over its `artisan`. It only reports, unless told to fix,
 * and fails when any pass does.
 */
#[Signature('mh:lint:pint {--fix : Rewrite the files instead of only reporting}')]
#[Description('Check the formatting with Pint')]
final class PintCommand extends ToolCommand
{
    /** The entry points with no suffix, from the server's folder. */
    public const array ENTRY_POINTS = ['artisan', '../mh'];

    /** The frontend's entry point with no suffix, from its folder. */
    public const array FRONTEND_ENTRY_POINTS = ['artisan'];

    /**
     * Run Pint.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  FrontendCheckout  $frontend  The frontend's folder.
     */
    public function handle(Factory $processes, FrontendCheckout $frontend): int
    {
        $pint = $this->option('fix') === true ? ['vendor/bin/pint'] : ['vendor/bin/pint', '--test'];
        $exitCodes = [
            $this->runTool($processes, $pint),
            $this->runTool($processes, [...$pint, ...self::ENTRY_POINTS]),
            $this->runFrontendTool($processes, $frontend, $pint),
        ];
        if ($frontend->isPresent() && $frontend->hasTool($pint[0])) {
            $exitCodes[] = $this->runFrontendTool($processes, $frontend, [...$pint, ...self::FRONTEND_ENTRY_POINTS]);
        }
        foreach ($exitCodes as $exitCode) {
            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
            }
        }

        return self::SUCCESS;
    }
}
