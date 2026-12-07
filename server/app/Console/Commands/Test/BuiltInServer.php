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
 *
 * The server takes a request with no TLS whole only where the web server names the listener `direct` in
 * `MH_LISTENER` (App\Support\Api\PlainHttp), a server variable that no caller can set. The built-in
 * server has no such parameter, so the stage serves the server through a router of its own that names the
 * listener before Laravel's router runs ({@see listenerRouter()}).
 */
final readonly class BuiltInServer
{
    /** Laravel's router for PHP's built-in web server, as `artisan serve` uses it, from an app's root. */
    public const string ROUTER = 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';

    /** PHP's options for every program of the stage: the debugger off, since nothing listens for it. */
    public const array PHP_OPTIONS = ['-d', 'xdebug.mode=off'];

    /**
     * How many requests a built-in server answers at once: a page asks the server several things side by
     * side, and the browser several files, which one process would answer one after another.
     */
    public const int WORKERS = 4;

    /** PHP's options for a built-in server: the environment in `$_ENV`, where Laravel reads its storage path. */
    private const array SERVER_OPTIONS = ['-d', 'variables_order=EGPCS'];

    /**
     * The command that serves an app on an address, run from the app's public folder, with {@see WORKERS}
     * processes answering, which PHP reads from `PHP_CLI_SERVER_WORKERS`, under one `env` that adds the
     * variables given, to the caller's environment or, where it is asked alone, to nothing else.
     *
     * @param  string  $listenOn  The address, as `127.0.0.1:41001`.
     * @param  string  $router  The router script: {@see router()} for an app, or a script of a test's own.
     * @param  list<string>  $variables  Further variables, each `NAME=value`.
     * @param  bool  $alone  Whether the server gets these variables alone, and none of the caller's.
     * @return list<string>
     */
    public static function command(string $listenOn, string $router, array $variables = [], bool $alone = false): array
    {
        return ['env', ...($alone ? ['-i'] : []), ...$variables, 'PHP_CLI_SERVER_WORKERS='.self::WORKERS, PHP_BINARY, ...self::PHP_OPTIONS, ...self::SERVER_OPTIONS, '-S', $listenOn, $router];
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

    /**
     * Write a router that names the listener in `MH_LISTENER`, as the web server's parameter does, then
     * hands the request to Laravel's router for an app.
     *
     * @param  string  $folder  Where the router is written: the stage's temp directory.
     * @param  string  $appRoot  The app's root folder.
     * @param  string  $listener  The listener's name.
     * @return string The router's path.
     *
     * @throws \RuntimeException When it cannot be written.
     */
    public static function listenerRouter(string $folder, string $appRoot, string $listener): string
    {
        $path = $folder.'/listenerRouter.php';
        $script = "<?php\n\ndeclare(strict_types=1);\n\n\$_SERVER['MH_LISTENER'] = ".var_export($listener, true).";\n\n"
            .'return require '.var_export(self::router($appRoot), true).";\n";
        if (@file_put_contents($path, $script) === false) {
            throw new \RuntimeException("The stage could not write its router at {$path}.");
        }

        return $path;
    }
}
