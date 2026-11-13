<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Contracts\Foundation\Application;

/**
 * The reference frontend's folder, beside the server's, as `mh lint` checks it: a Laravel app of its
 * own with its own `vendor/bin` tools and its own `pint.json` and `phpstan.neon`. Until the folder has
 * a `composer.json` there is no frontend app to check.
 */
final readonly class FrontendCheckout
{
    /** The frontend's folder, from the server's. */
    public const string FOLDER = '../referenceFrontend';

    /** The frontend's folder on this machine. */
    public string $path;

    /**
     * @param  Application  $app  The server application, whose folder the frontend's is beside.
     * @param  ?string  $path  Another folder to take as the frontend's; null for the one beside the server's.
     */
    public function __construct(Application $app, ?string $path = null)
    {
        $this->path = $path ?? $app->basePath(self::FOLDER);
    }

    /**
     * Whether there is a frontend app to check.
     */
    public function isPresent(): bool
    {
        return is_file($this->path.'/composer.json');
    }

    /**
     * Whether the frontend's packages hold a tool.
     *
     * @param  string  $tool  The tool's path in the frontend's folder, such as `vendor/bin/pint`.
     */
    public function hasTool(string $tool): bool
    {
        return is_file($this->path.'/'.$tool);
    }
}
