<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where the frontend runs, as `MH_ENVIRONMENT` names it with Laravel's words. Anything unset or unknown
 * is production, so showing a development-only page never depends on remembering to say so.
 */
enum EnvironmentName: string
{
    case Local = 'local';
    case Testing = 'testing';
    case Production = 'production';

    /**
     * The environment a variable's value names.
     *
     * @param  ?string  $value  The value of `MH_ENVIRONMENT`, or null when it is unset.
     */
    public static function fromVariable(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Production;
    }

    /**
     * Whether pages made for developers, such as the component page, are served.
     */
    public function servesDevelopmentPages(): bool
    {
        return $this !== self::Production;
    }
}
