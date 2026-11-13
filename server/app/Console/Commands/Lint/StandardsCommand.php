<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Process\Factory;

/**
 * `mh lint standards`: the parse check of the coding standards, which is the unit test
 * `tests/Unit/StandardsTest.php`, run alone. Each finding is printed as file, function and rule.
 */
#[Signature('mh:lint:standards')]
#[Description('Check the code against the coding standards\' parse rules')]
final class StandardsCommand extends ToolCommand
{
    /**
     * Run the standards test.
     *
     * @param  Factory  $processes  Laravel's process runner.
     */
    public function handle(Factory $processes): int
    {
        return $this->runTool($processes, ['vendor/bin/phpunit', '--no-coverage', 'tests/Unit/StandardsTest.php']);
    }
}
