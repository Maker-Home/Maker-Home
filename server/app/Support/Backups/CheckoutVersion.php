<?php

declare(strict_types=1);

namespace App\Support\Backups;

/**
 * The version of the code a server runs, as the commit its checkout is on (docs/design.md OPS-3, OPS-35),
 * which a backup carries under its seal so that a restore knows the code its migrations and plugins
 * match. It is read from the checkout's own git files, which every service mounts with the code, and not
 * by running git, which no image that runs carries: `HEAD`, the branch it names, and the packed refs.
 * A checkout that is a linked work tree is followed to the repository that holds its refs. Anything it
 * cannot read is answered as not known, and never fails the work that asked.
 */
final readonly class CheckoutVersion
{
    /**
     * @param  string  $root  The checkout's root, which holds `.git`.
     */
    public function __construct(private string $root) {}

    /**
     * The commit the checkout is on, forty hex digits; null when it cannot be read.
     */
    public function commit(): ?string
    {
        $gitDirectory = $this->gitDirectory();
        if ($gitDirectory === null) {
            return null;
        }
        $head = self::read($gitDirectory.'/HEAD');
        if ($head === null) {
            return null;
        }
        if (self::isCommit($head)) {
            return $head;
        }
        if (preg_match('#^ref: (refs/[A-Za-z0-9._/-]+)$#D', $head, $named) !== 1 || str_contains($named[1], '..')) {
            return null;
        }
        $common = self::read($gitDirectory.'/commondir');
        $refsDirectory = $common === null ? $gitDirectory : self::resolve($gitDirectory, $common);
        $ref = self::read($refsDirectory.'/'.$named[1]);
        if ($ref !== null) {
            return self::isCommit($ref) ? $ref : null;
        }
        foreach (explode("\n", self::read($refsDirectory.'/packed-refs') ?? '') as $line) {
            $parts = explode(' ', trim($line));
            if (count($parts) === 2 && $parts[1] === $named[1] && self::isCommit($parts[0])) {
                return $parts[0];
            }
        }

        return null;
    }

    /**
     * The checkout's git folder: `.git` itself, or the folder a linked work tree's `.git` file names.
     */
    private function gitDirectory(): ?string
    {
        $git = $this->root.'/.git';
        if (is_dir($git)) {
            return $git;
        }
        $pointer = self::read($git);
        if ($pointer === null || ! str_starts_with($pointer, 'gitdir: ')) {
            return null;
        }
        $directory = self::resolve($this->root, substr($pointer, strlen('gitdir: ')));

        return is_dir($directory) ? $directory : null;
    }

    /**
     * A small file's text, trimmed; null when it cannot be read.
     *
     * @param  string  $path  The file.
     */
    private static function read(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $contents = @file_get_contents($path, false, null, 0, 1 << 20);

        return $contents === false ? null : trim($contents);
    }

    /**
     * A path a git file names, relative to a folder unless it is absolute.
     *
     * @param  string  $from  The folder it is relative to.
     * @param  string  $path  The path.
     */
    private static function resolve(string $from, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $from.'/'.$path;
    }

    /**
     * Whether a text is a commit, forty lower-case hex digits.
     *
     * @param  string  $text  The text.
     */
    private static function isCommit(string $text): bool
    {
        return preg_match('/^[0-9a-f]{40}$/D', $text) === 1;
    }
}
