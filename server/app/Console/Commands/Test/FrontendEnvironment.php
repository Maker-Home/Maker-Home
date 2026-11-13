<?php

declare(strict_types=1);

namespace App\Console\Commands\Test;

/**
 * The reference frontend's whole environment on a browser stage ({@see StageCommand}), as `env -i` gives
 * it: its own short block (docs/design.md OPS-20, OPS-21) and nothing of the server's, so the frontend
 * holds no database credential and no master key. Its key and its client are placeholders, since the
 * stage's database registers neither; its session store's key is the stage's own.
 */
final readonly class FrontendEnvironment
{
    /** The path every program the frontend runs is looked for in. */
    private const string SEARCH_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    /**
     * The variables, each as `NAME=value`.
     *
     * @param  string  $temporaryDirectory  The stage's temp directory, which also holds the frontend's log.
     * @param  string  $storage  The frontend's storage folder.
     * @param  string  $apiUrl  Where the frontend calls the server: the loopback, by number.
     * @param  string  $signInUrl  The server's address for the browser, where sign-in is sent.
     * @param  string  $sessionStoreKey  The key of its session store, 64 hex digits.
     * @return list<string>
     */
    public static function variables(string $temporaryDirectory, string $storage, string $apiUrl, string $signInUrl, string $sessionStoreKey): array
    {
        $variables = [
            'PATH' => self::SEARCH_PATH,
            'HOME' => '/tmp',
            'TMPDIR' => $temporaryDirectory,
            'MH_ENVIRONMENT' => 'testing',
            'MH_API_URL' => $apiUrl,
            'MH_SIGN_IN_URL' => $signInUrl,
            'MH_FRONTEND_KEY' => 'mhk_stageFront_'.bin2hex(random_bytes(16)),
            'MH_CLIENT_ID' => 'stageFrontendClient',
            'MH_CLIENT_SECRET' => bin2hex(random_bytes(16)),
            'MH_SESSION_STORE_KEY' => $sessionStoreKey,
            'MH_SOURCE_URL' => 'https://example.org/source',
            'MH_FRONT_ADDRESS_HEADER' => '',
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
}
