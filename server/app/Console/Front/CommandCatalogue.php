<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The MakerHome commands artisan knows, read from artisan's own list (`artisan list --format=json`),
 * so a command added by dropping a class into `app/Console/Commands/` is offered at once.
 *
 * Besides every `mh:` command, the scheduler's three are offered under the words `cron tick`,
 * `cron list` and `cron run-job`, which run Laravel's `schedule:run` and `schedule:list`, and
 * `mh:scheduling:run-job`, which runs one built-in job with the run row a tick writes.
 */
final class CommandCatalogue
{
    /** The scheduler's commands, by the words a person types after `mh cron`. */
    public const array CRON = [
        'tick' => ['schedule:run', 'Run the scheduled jobs that are due now'],
        'list' => ['schedule:list', 'Show every scheduled job and when it next runs'],
        'run-job' => ['mh:scheduling:run-job', 'Run one scheduled job now'],
    ];

    /** @var ?list<ArtisanCommand> */
    private ?array $commands = null;

    /**
     * @param  Workplace  $workplace  Where artisan runs.
     */
    public function __construct(private readonly Workplace $workplace) {}

    /**
     * Every MakerHome command, in name order, read once per run of the front.
     *
     * @return list<ArtisanCommand>
     *
     * @throws \RuntimeException When artisan cannot list its commands; the message says why.
     */
    public function commands(): array
    {
        if ($this->commands !== null) {
            return $this->commands;
        }
        $listing = $this->workplace->capture(['php', 'artisan', 'list', '--format=json']);
        if ($listing->exitCode !== 0) {
            throw new \RuntimeException('artisan list exited with '.$listing->exitCode.'; is the server container up ('.implode(' ', $this->workplace->compose(['up', '-d'])).')?');
        }

        return $this->commands = self::fromListing($listing->output);
    }

    /**
     * The MakerHome commands in artisan's JSON listing.
     *
     * @param  string  $listingJson  What `artisan list --format=json` printed.
     * @return list<ArtisanCommand>
     *
     * @throws \RuntimeException When the listing is not artisan's JSON.
     */
    public static function fromListing(string $listingJson): array
    {
        $listing = json_decode($listingJson, true);
        if (! is_array($listing) || ! is_array($listing['commands'] ?? null)) {
            throw new \RuntimeException('artisan list did not print its JSON listing.');
        }
        $commands = [];
        foreach ($listing['commands'] as $entry) {
            if (! is_array($entry) || ! is_string($entry['name'] ?? null) || ($entry['hidden'] ?? false) === true) {
                continue;
            }
            if (str_starts_with($entry['name'], ArtisanCommand::PREFIX)) {
                $commands[] = new ArtisanCommand($entry['name'], is_string($entry['description'] ?? null) ? $entry['description'] : '');
            }
        }
        foreach (self::CRON as $word => [$artisanName, $description]) {
            $commands[] = new ArtisanCommand(ArtisanCommand::PREFIX.'cron:'.$word, $description.' ('.$artisanName.')');
        }
        usort($commands, static fn (ArtisanCommand $first, ArtisanCommand $second): int => strcmp($first->name, $second->name));

        return $commands;
    }

    /**
     * The command a person's words name, and the arguments left after them.
     *
     * The longest run of leading words that names a command wins, so `mh lint` and `mh lint pint` are
     * both found.
     *
     * @param  list<string>  $arguments  Everything after `mh`.
     * @return ?array{0: string, 1: list<string>} The artisan name and its arguments; null when no command
     *                                            is named.
     *
     * @throws \RuntimeException When artisan cannot list its commands.
     */
    public function resolve(array $arguments): ?array
    {
        $words = [];
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '-')) {
                break;
            }
            $words[] = $argument;
        }
        $known = [];
        foreach ($this->commands() as $command) {
            $known[$command->name] = true;
        }
        for ($count = count($words); $count > 0; $count--) {
            $name = ArtisanCommand::PREFIX.implode(':', array_slice($words, 0, $count));
            if (isset($known[$name])) {
                $rest = array_slice($arguments, $count);
                if (($words[0] ?? '') === 'cron' && $count === 2) {
                    return [self::CRON[$words[1]][0], $rest];
                }

                return [$name, $rest];
            }
        }

        return null;
    }

    /**
     * The commands of one group, such as every `mh db` command.
     *
     * @param  string  $group  The group's word.
     * @return list<ArtisanCommand>
     *
     * @throws \RuntimeException When artisan cannot list its commands.
     */
    public function group(string $group): array
    {
        return array_values(array_filter($this->commands(), static fn (ArtisanCommand $command): bool => $command->group() === $group));
    }
}
