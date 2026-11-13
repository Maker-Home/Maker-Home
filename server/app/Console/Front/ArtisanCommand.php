<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * One command from artisan's own list, as the front offers it: `mh config generate-key` is the artisan
 * command `mh:config:generate-key`.
 */
final readonly class ArtisanCommand
{
    /** The prefix of every MakerHome command's artisan name. */
    public const string PREFIX = 'mh:';

    /**
     * @param  string  $name  The artisan name, such as `mh:config:generate-key`.
     * @param  string  $description  Artisan's one-line description.
     */
    public function __construct(
        public string $name,
        public string $description,
    ) {}

    /**
     * The words a person types after `mh`.
     *
     * @return list<string> Such as `['config', 'generate-key']`; empty for a command outside the prefix.
     */
    public function words(): array
    {
        if (! str_starts_with($this->name, self::PREFIX)) {
            return [];
        }

        return explode(':', substr($this->name, strlen(self::PREFIX)));
    }

    /**
     * The group the command belongs to: its first word.
     */
    public function group(): string
    {
        return $this->words()[0] ?? '';
    }
}
