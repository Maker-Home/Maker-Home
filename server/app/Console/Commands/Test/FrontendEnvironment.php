<?php

declare(strict_types=1);

namespace App\Console\Commands\Test;

/**
 * The reference frontend's whole environment on a browser stage ({@see StageCommand}), as `env -i` gives
 * it: its own short block (docs/design.md OPS-20, OPS-21) and nothing of the server's, so the frontend
 * holds no database credential and no master key. Its key and its client are the stage's own ({@see
 * FrontendCredentials}), which the stage registers on its server; so is its session store's key. Its storage folder is
 * the stage's, which the frontend reads only because the built-in server is started to put the
 * environment where Laravel looks for it ({@see BuiltInServer}).
 */
final readonly class FrontendEnvironment
{
    /**
     * The switch that has the server ask the reauthentication an operation declares (docs/design.md SEC-59),
     * on for the stage's server, its workers and its frontend, as the test environments turn it on.
     */
    public const string ASK_REAUTHENTICATION = 'MH_ASK_REAUTHENTICATION=true';

    /** The path every program the frontend runs is looked for in. */
    private const string SEARCH_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    /**
     * The variables, each as `NAME=value`.
     *
     * @param  string  $temporaryDirectory  The stage's temp directory, which also holds the frontend's log.
     * @param  string  $storage  The frontend's storage folder.
     * @param  string  $apiUrl  Where the frontend calls the server: the loopback, by number.
     * @param  string  $sessionStoreKey  The key of its session store, 64 hex digits.
     * @param  FrontendCredentials  $credentials  Its client id and secret and its key.
     * @return list<string>
     */
    public static function variables(string $temporaryDirectory, string $storage, string $apiUrl, string $sessionStoreKey, FrontendCredentials $credentials): array
    {
        $variables = [
            'PATH' => self::SEARCH_PATH,
            'HOME' => '/tmp',
            'TMPDIR' => $temporaryDirectory,
            'MH_ENVIRONMENT' => 'testing',
            'MH_API_URL' => $apiUrl,
            'MH_FRONTEND_KEY' => $credentials->frontendKey,
            'MH_CLIENT_ID' => $credentials->clientId,
            'MH_CLIENT_SECRET' => $credentials->clientSecret,
            'MH_SESSION_STORE_KEY' => $sessionStoreKey,
            'MH_SOURCE_URL' => 'https://example.org/source',
            'MH_FRONT_ADDRESS_HEADER' => '',
            'MH_ASK_REAUTHENTICATION' => 'true',
            // The development bar only covers what floats at the foot of a page; its own spec turns it on.
            'MH_DEV_BAR' => 'off',
            'MH_FRONTEND_CONCURRENCY' => '4',
            'MH_LOG_WRITE' => 'file',
            'MH_LOG_FILE' => $temporaryDirectory.'/frontendLog',
            'MH_LOG_LEVEL' => 'debug',
            'LARAVEL_STORAGE_PATH' => $storage,
            'APP_SERVICES_CACHE' => $storage.'/bootstrapCache/services.php',
            'APP_PACKAGES_CACHE' => $storage.'/bootstrapCache/packages.php',
            'APP_CONFIG_CACHE' => $storage.'/bootstrapCache/config.php',
            'APP_ROUTES_CACHE' => $storage.'/bootstrapCache/routes.php',
            'APP_EVENTS_CACHE' => $storage.'/bootstrapCache/events.php',
        ];

        return array_map(static fn (string $variableName, string $value): string => $variableName.'='.$value, array_keys($variables), array_values($variables));
    }

    /**
     * The command that serves the frontend with only these variables, as the stage starts it.
     *
     * @param  list<string>  $variables  The variables, as {@see variables()} gives them.
     * @param  string  $listenOn  The address it listens on, as `127.0.0.1:41001`.
     * @param  string  $frontend  The frontend's root folder.
     * @return list<string>
     */
    public static function command(array $variables, string $listenOn, string $frontend): array
    {
        return BuiltInServer::command($listenOn, BuiltInServer::router($frontend), $variables, true);
    }
}
