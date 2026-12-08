<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Support\PublicId;
use App\Support\Refusal;

/**
 * What the two restores share (docs/design.md OPS-31, OPS-35): a restore made from the command line puts
 * records back, so it names the person it is made for, with `--for=<person id>`, asked for on a terminal
 * and refused off one.
 */
abstract class RestoringCommand extends BackupCommand
{
    /**
     * The person the run is for, from `--for` or asked; null when none was given, which is printed.
     */
    protected function forPerson(): ?PublicId
    {
        $given = $this->option('for');
        $text = is_string($given) ? trim($given) : '';
        if ($text === '' && $this->input->isInteractive()) {
            $answer = $this->ask('Who is this run made for? Their person id');
            $text = is_string($answer) ? trim($answer) : '';
        }
        if ($text === '') {
            $this->error('A run from the command line names the person it is made for: give --for=<person id>. Nothing was done.');

            return null;
        }
        $read = PublicId::fromText($text);
        if ($read instanceof Refusal) {
            $this->error('--for: '.$read->message.' Nothing was done.');

            return null;
        }

        return $read;
    }
}
