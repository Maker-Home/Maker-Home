<?php

declare(strict_types=1);

namespace Tests\Support\Dev;

/**
 * The development arrangement's files as the programs that read them see them: compose.override.yml as
 * Docker Compose reads it with the variables given, and dev/site.conf as nginx picks a site for a request
 * on a port for a host name.
 */
final class DevelopmentFiles
{
    /**
     * The checkout's root.
     */
    public static function root(): string
    {
        return dirname(__DIR__, 4);
    }

    /**
     * A file of the checkout, from its root.
     *
     * @param  string  $path  The path from the root, such as `dev/site.conf`.
     */
    public static function read(string $path): string
    {
        $text = file_get_contents(self::root().'/'.$path);
        if ($text === false) {
            throw new \RuntimeException("{$path} cannot be read.");
        }

        return $text;
    }

    /**
     * compose.override.yml with its variables filled in as Docker Compose fills them from the variables
     * given: `${NAME:-default}` is the value when it is set and not empty, the default otherwise.
     *
     * @param  array<string, string>  $variables  The variables set; none by default.
     */
    public static function composeOverride(array $variables = []): string
    {
        return self::interpolated(self::read('compose.override.yml'), $variables);
    }

    /**
     * Text with its `${NAME:-default}` and `${NAME}` forms filled in from the variables given. A default
     * may hold another such form, `${SECOND:-${FIRST:-127.0.0.1}}`, which is filled in first, as Docker
     * Compose fills it.
     *
     * @param  string  $text  The text as written.
     * @param  array<string, string>  $variables  The variables set.
     */
    public static function interpolated(string $text, array $variables): string
    {
        do {
            $before = $text;
            $text = (string) preg_replace_callback(
                '/\$\{([A-Z0-9_]+)(?::-([^${}]*))?\}/',
                static fn (array $found): string => ($variables[$found[1]] ?? '') !== '' ? $variables[$found[1]] : ($found[2] ?? ''),
                $text,
            );
        } while ($text !== $before);

        return $text;
    }

    /**
     * The ports a compose file publishes, as Docker Compose publishes them: each `address:host:container`
     * line once, since Compose drops a line that repeats another exactly.
     *
     * @param  string  $compose  The compose file with its variables filled in.
     * @return list<string> Such as `127.0.0.1:8191:8191`, in the order the file first names each.
     */
    public static function publishedPorts(string $compose): array
    {
        preg_match_all('/^            - "([^"]*:\d+:\d+)"$/m', $compose, $found);

        return array_values(array_unique($found[1]));
    }

    /**
     * The lines of one service of a compose file, up to the next service.
     *
     * @param  string  $compose  The compose file.
     * @param  string  $service  The service's name, such as `mh-server`.
     */
    public static function service(string $compose, string $service): string
    {
        if (preg_match('/^    '.preg_quote($service, '/').':\n((?:(?:        .*)?\n)*)/m', $compose, $found) !== 1) {
            throw new \RuntimeException("The compose file has no service {$service}.");
        }

        return $found[1];
    }

    /**
     * The server block of a site file that answers a request on a port for a host name, as nginx chooses
     * it: among the blocks listening on the port, the one naming the host, else the port's default server,
     * else the first of them.
     *
     * @param  string  $site  The site file.
     * @param  int  $port  The port inside the container.
     * @param  string  $host  The host name or address, lowercase.
     * @return ?string The block's text, between its braces; null when no block listens on the port.
     */
    public static function blockFor(string $site, int $port, string $host): ?string
    {
        $listening = array_values(array_filter(self::serverBlocks($site), static fn (array $block): bool => isset($block['ports'][$port])));
        foreach ($listening as $block) {
            if (in_array($host, $block['names'], true)) {
                return $block['text'];
            }
        }
        foreach ($listening as $block) {
            if ($block['ports'][$port]) {
                return $block['text'];
            }
        }

        return $listening[0]['text'] ?? null;
    }

    /**
     * The root a site file serves a request on a port for a host name from.
     *
     * @param  string  $site  The site file.
     * @param  int  $port  The port inside the container.
     * @param  string  $host  The host name or address, lowercase.
     * @return ?string Null when the block that answers serves no folder, as the default server does, or no block listens.
     */
    public static function rootFor(string $site, int $port, string $host): ?string
    {
        $block = self::blockFor($site, $port, $host);

        return $block !== null && preg_match('/^\s+root (\S+);$/m', $block, $root) === 1 ? $root[1] : null;
    }

    /**
     * The server blocks of a site file, each with its names and the ports it listens on.
     *
     * @param  string  $site  The site file.
     * @return list<array{text: string, names: list<string>, ports: array<int, bool>}> Each port with whether the block is its default server.
     */
    public static function serverBlocks(string $site): array
    {
        preg_match_all('/^server \{\n(.*?)^\}/ms', $site, $found);
        $blocks = [];
        foreach ($found[1] as $text) {
            $names = preg_match('/^\s+server_name ([^;]+);$/m', $text, $named) === 1 ? preg_split('/\s+/', trim($named[1])) : [];
            preg_match_all('/^\s+listen (\d+)([^;]*);$/m', $text, $listens, PREG_SET_ORDER);
            $ports = [];
            foreach ($listens as $listen) {
                $ports[(int) $listen[1]] = str_contains($listen[2], 'default_server');
            }
            $blocks[] = ['text' => $text, 'names' => $names === false ? [] : $names, 'ports' => $ports];
        }

        return $blocks;
    }
}
