<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * A one-off script for the tests of the one-off base: it would rename one thing, and records each run
 * it was asked for and whether it wrote.
 */
#[Signature('mh:oneoff:sample-rename {label : The new label}')]
#[Description('Rename the sample thing')]
final class SampleOneOffCommand extends OneOffCommand
{
    /** @var list<array{run: OneOffRun, wrote: bool}> */
    public array $runs = [];

    /**
     * An argument's value as text.
     *
     * @param  array<mixed>|string|int|float|bool|null  $value  What artisan gave.
     */
    private static function text(array|string|int|float|bool|null $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Show the one change and make it when told to.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $wrote = $this->confirmChanges($run, ['Thing', 'Label now', 'Label after'], [['sample', 'old', self::text($this->argument('label'))]]);
        $this->runs[] = ['run' => $run, 'wrote' => $wrote];

        return self::SUCCESS;
    }
}
