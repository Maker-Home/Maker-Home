<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\ArtisanCommand;
use App\Console\Front\CommandCatalogue;
use App\Console\Front\ProcessOutput;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedHostDetails;
use Tests\Support\RecordingProcessRunner;

/**
 * The catalogue of the commands the front offers, read from artisan once, with the longest run of words that
 * names a command winning.
 */
final class CommandCatalogueTest extends TestCase
{
    public function test_only_the_maker_home_commands_and_the_schedulers_are_offered(): void
    {
        $names = array_map(static fn (ArtisanCommand $command): string => $command->name, CommandCatalogue::fromListing(self::listing()));

        $this->assertSame(['mh:config:generate-key', 'mh:cron:list', 'mh:cron:run-job', 'mh:cron:tick', 'mh:lint', 'mh:lint:pint'], $names);
    }

    public function test_the_longest_run_of_words_that_names_a_command_wins(): void
    {
        $catalogue = $this->catalogue();

        $this->assertSame(['mh:lint', []], $catalogue->resolve(['lint']));
        $this->assertSame(['mh:lint:pint', ['--fix']], $catalogue->resolve(['lint', 'pint', '--fix']));
        $this->assertSame(['mh:config:generate-key', ['--key-version=2']], $catalogue->resolve(['config', 'generate-key', '--key-version=2']));
        $this->assertNull($catalogue->resolve(['config']));
        $this->assertNull($catalogue->resolve(['nothing', 'here']));
    }

    public function test_the_cron_words_run_the_schedulers_commands(): void
    {
        $catalogue = $this->catalogue();

        $this->assertSame(['schedule:run', []], $catalogue->resolve(['cron', 'tick']));
        $this->assertSame(['schedule:list', []], $catalogue->resolve(['cron', 'list']));
        $this->assertSame(['mh:scheduling:run-job', ['scheduling.purgeRuns']], $catalogue->resolve(['cron', 'run-job', 'scheduling.purgeRuns']));
    }

    public function test_a_group_lists_its_commands_and_artisan_is_asked_once(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, self::listing())]);
        $catalogue = new CommandCatalogue(new Workplace(new FixedHostDetails(['pdo_pgsql']), $processes, '/checkout'));

        $this->assertCount(2, $catalogue->group('lint'));
        $this->assertSame(['config', 'generate-key'], $catalogue->group('config')[0]->words());
        $this->assertCount(1, $processes->runs());
        $this->assertSame(['php artisan list --format=json'], $processes->commandLines());
    }

    public function test_artisan_that_cannot_list_is_an_error_that_says_so(): void
    {
        $catalogue = new CommandCatalogue(new Workplace(new FixedHostDetails(['pdo_pgsql']), new RecordingProcessRunner([], [new ProcessOutput(1, '')]), '/checkout'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('docker compose up -d');
        $catalogue->commands();
    }

    public function test_a_listing_that_is_not_artisans_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);

        CommandCatalogue::fromListing('not json');
    }

    /**
     * A catalogue over the sample listing.
     */
    private function catalogue(): CommandCatalogue
    {
        return new CommandCatalogue(new Workplace(new FixedHostDetails(['pdo_pgsql']), new RecordingProcessRunner([], [new ProcessOutput(0, self::listing())]), '/checkout'));
    }

    /**
     * Artisan's JSON listing, cut down to the fields the catalogue reads.
     */
    public static function listing(): string
    {
        return (string) json_encode(['commands' => [
            ['name' => 'about', 'description' => 'Display basic information', 'hidden' => false],
            ['name' => 'mh:lint:pint', 'description' => 'Check the formatting with Pint', 'hidden' => false],
            ['name' => 'mh:lint', 'description' => 'Check the code', 'hidden' => false],
            ['name' => 'mh:config:generate-key', 'description' => 'Generate the master encryption key', 'hidden' => false],
            ['name' => 'mh:secret', 'description' => 'A hidden one', 'hidden' => true],
            ['name' => 'schedule:run', 'description' => 'Run the scheduled commands', 'hidden' => false],
        ]]);
    }
}
