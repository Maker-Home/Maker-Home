<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The menu `mh` shows when it is run with no arguments on a terminal: a group, then one of its commands,
 * with a way back in the second list and a way out in the first.
 *
 * The groups are the front's own (`update`, `changelog`, `test`) and every group in artisan's list, so a command
 * added to the server shows here with nothing else changed.
 */
final readonly class Menu
{
    private const string QUIT = '__quit__';

    private const string BACK = '__back__';

    /** The front's own commands, as words after `mh`, to their description. */
    public const array FRONT_COMMANDS = [
        'update' => 'Pull the code, install the packages, migrate and restart; in production, stop the door only for a migration, the scheduler and the workers too with --stop-workers, and back up with --backup',
        'changelog' => 'Write the admin home\'s What\'s new from the commits of the last thirty days that carry a Changelog trailer or note',
        'test phpunit' => 'Both PHPUnit suites; --coverage adds a coverage report',
        'test phpunit unit' => 'The unit suite',
        'test phpunit integration' => 'The integration suite, against a database of its own',
        'test phpunit frontend' => 'The frontend\'s suites alone, their test classes beside each other',
        'test go' => 'The Go programs\' vet and tests, the reader\'s and the wall display\'s',
        'test rules' => 'The rule tests of both applications, each with its time; run before every landing',
        'test e2e' => 'The browser tests',
        'test all' => 'PHPUnit, then the Go tests, then the browser tests; stops at the first failure',
        'test sandbox' => 'The tests that call the outside systems\' own test systems; run on purpose only',
        'test stage' => 'The browser stage brought up and taken down for real; run on purpose only',
    ];

    /**
     * @param  Prompter  $prompter  How the person is asked.
     */
    public function __construct(private Prompter $prompter) {}

    /**
     * Ask for a command.
     *
     * @param  list<ArtisanCommand>  $commands  The artisan commands offered beside the front's own.
     * @return ?list<string> The words to run after `mh`; null when the person chose to quit.
     */
    public function choose(array $commands): ?array
    {
        $groups = $this->groups($commands);
        while (true) {
            $groupOptions = [];
            foreach ($groups as $group => $entries) {
                $groupOptions[$group] = count($entries) === 1 ? sprintf('%-10s %s', $group, reset($entries)) : $group;
            }
            $groupOptions[self::QUIT] = '(quit)';
            $group = $this->prompter->select('What do you want to do?', $groupOptions);
            if ($group === self::QUIT) {
                return null;
            }
            $entries = $groups[$group];
            if (count($entries) === 1) {
                return explode(' ', (string) array_key_first($entries));
            }
            $chosen = $this->chooseIn('mh '.$group, $entries);
            if ($chosen !== null) {
                return $chosen;
            }
        }
    }

    /**
     * Ask for one command of a group that was named without its command.
     *
     * @param  string  $group  The group's word.
     * @param  list<ArtisanCommand>  $commands  The group's commands.
     * @return ?list<string> The words to run after `mh`; null when the person cancelled.
     */
    public function chooseInGroup(string $group, array $commands): ?array
    {
        $entries = [];
        foreach ($commands as $command) {
            $entries[implode(' ', $command->words())] = $command->description;
        }

        return $this->chooseIn('mh '.$group, $entries);
    }

    /**
     * Every command by group: the words after `mh` to the description.
     *
     * @param  list<ArtisanCommand>  $commands  The artisan commands.
     * @return array<string, array<string, string>>
     */
    public function groups(array $commands): array
    {
        $groups = [];
        foreach (self::FRONT_COMMANDS as $words => $description) {
            $groups[explode(' ', $words)[0]][$words] = $description;
        }
        foreach ($commands as $command) {
            $groups[$command->group()][implode(' ', $command->words())] = $command->description;
        }

        return $groups;
    }

    /**
     * Ask for one entry of a list, with a way back.
     *
     * @param  string  $label  The question.
     * @param  array<string, string>  $entries  The words after `mh` to the description.
     * @return ?list<string> The chosen words; null for the way back.
     */
    private function chooseIn(string $label, array $entries): ?array
    {
        $options = [self::BACK => '← back'];
        foreach ($entries as $words => $description) {
            $options[$words] = sprintf('%-28s %s', $words, $description);
        }
        $chosen = $this->prompter->select($label, $options);

        return $chosen === self::BACK ? null : explode(' ', $chosen);
    }
}
