<?php

declare(strict_types=1);

namespace App\Console\Commands\Test;

/**
 * How a browser stage starts a Laravel app under PHP's built-in web server ({@see StageCommand}): the
 * one command line both of its servers are started with.
 *
 * The built-in server puts no environment variable in `$_SERVER`, and the images' PHP leaves the
 * environment out of `$_ENV` (`variables_order` is `GPCS`). Laravel reads its storage path,
 * `LARAVEL_STORAGE_PATH`, from those two arrays alone, so an app started there without more would write
 * its sessions, its session locks and its compiled views into its own `storage/` in the checkout,
 * shared by every stage at once. So the server is started with `variables_order=EGPCS`, which puts the
 * environment in `$_ENV`, and each app takes the storage folder its stage gives it.
 */
final readonly class BuiltInServer
{
    /** Laravel's router for PHP's built-in web server, as `artisan serve` uses it, from an app's root. */
    public const string ROUTER = 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';

    /** PHP's options for every program of the stage: the debugger off, since nothing listens for it. */
    public const array PHP_OPTIONS = ['-d', 'xdebug.mode=off'];

    /** PHP's options for a built-in server: the environment in `$_ENV`, where Laravel reads its storage path. */
    private const array SERVER_OPTIONS = ['-d', 'variables_order=EGPCS'];

    /**
     * The command that serves an app on an address, run from the app's public folder.
     *
     * @param  string  $listenOn  The address, as `127.0.0.1:41001`.
     * @param  string  $router  The router script: {@see router()} for an app, or a script of a test's own.
     * @return list<string>
     */
    public static function command(string $listenOn, string $router): array
    {
        return [PHP_BINARY, ...self::PHP_OPTIONS, ...self::SERVER_OPTIONS, '-S', $listenOn, $router];
    }

    /**
     * Laravel's router for an app.
     *
     * @param  string  $appRoot  The app's root folder.
     */
    public static function router(string $appRoot): string
    {
        return $appRoot.'/'.self::ROUTER;
    }
}
