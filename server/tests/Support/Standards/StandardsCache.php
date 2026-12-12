<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * What the standards test found in each file when it last read it, so that a run reads again only the files
 * that changed (docs/codingStandards.md, Enforcement and review). It is kept in one file under the server's
 * `storage/framework/cache/standards/`, as the code checker keeps its own under `storage/framework/cache/`.
 *
 * A file's entry is found by its path and the hash of its contents. A PHP file's entry holds its findings and
 * the facts the rules across files take from it (its traits, the classes that use one, what its test classes
 * do with the clock), so those rules still run over every file on every run. Where a rule asked about another
 * class ({@see ClassesAsked}), the entry holds the hash of each file that class rests on and the classes that
 * did not exist, and is kept only while those are as they were. The whole cache is keyed by the checker's own
 * source files, the lock files of the installed packages, PHP's version and the lists of words the checker was
 * given, so a change to a rule never answers from what an older rule found.
 *
 * @phpstan-type Facts array{findings: list<Finding>, traits: array<string, array{file: string, methods: array<string, bool>}>, traitUsers: list<array{class: string, parent: ?string, interfaces: list<string>, traits: list<string>, methods: list<string>}>, clocks: array<string, array{file: string, parent: ?string, overrides: bool, callsBack: bool, stopsInSetUp: bool}>}
 * @phpstan-type PhpEntry array{hash: string, findings: list<list<string>>, traits: array<string, array{file: string, methods: array<string, bool>}>, traitUsers: list<array{class: string, parent: ?string, interfaces: list<string>, traits: list<string>, methods: list<string>}>, clocks: array<string, array{file: string, parent: ?string, overrides: bool, callsBack: bool, stopsInSetUp: bool}>, files: array<string, string>, absent: list<string>}
 */
final class StandardsCache
{
    /** The cache's file, in its folder. */
    private const string FILE = 'standards.cache';

    /** @var array<string, PhpEntry> Each PHP file's entry as the last run left it, by its path. */
    private array $oldPhp = [];

    /** @var array<string, array{hash: string, findings: list<list<string>>}> Each text file's entry as the last run left it, by its path. */
    private array $oldText = [];

    /** @var array<string, PhpEntry> Each PHP file's entry for this run. */
    private array $php = [];

    /** @var array<string, array{hash: string, findings: list<list<string>>}> Each text file's entry for this run. */
    private array $text = [];

    /**
     * @param  string  $folder  The cache's folder.
     * @param  string  $key  What the whole cache is good for: the checker's rules as they are now.
     * @param  string  $root  The repository's root, from which every path is given.
     */
    private function __construct(
        private readonly string $folder,
        private readonly string $key,
        private readonly string $root,
    ) {}

    /**
     * The cache in its folder, with what the last run left where it was left under the same key.
     *
     * @param  string  $folder  The cache's folder.
     * @param  string  $key  What the whole cache is good for.
     * @param  string  $root  The repository's root.
     */
    public static function open(string $folder, string $key, string $root): self
    {
        $cache = new self($folder, $key, $root);
        $kept = @file_get_contents($folder.'/'.self::FILE);
        $data = is_string($kept) ? @unserialize($kept, ['allowed_classes' => false]) : false;
        if (is_array($data) && ($data['key'] ?? null) === $key && is_array($data['php'] ?? null) && is_array($data['text'] ?? null)) {
            /** @var array{php: array<string, PhpEntry>, text: array<string, array{hash: string, findings: list<list<string>>}>} $data */
            $cache->oldPhp = $data['php'];
            $cache->oldText = $data['text'];
        }

        return $cache;
    }

    /**
     * The hash of a file's contents, as the cache keys it.
     *
     * @param  string  $contents  The contents.
     */
    public static function hash(string $contents): string
    {
        return hash('xxh128', $contents);
    }

    /**
     * What the last run found in a PHP file, where the file and every file a rule read for it are as they
     * were, and every class a rule found missing is missing still; else null. An entry given back is kept
     * for the next run.
     *
     * @param  string  $relative  The file's path from the root.
     * @param  string  $hash  The hash of its contents now.
     * @param  array<string, string>  $hashes  The hash of each PHP file read this run, by its path.
     * @return ?Facts
     */
    public function php(string $relative, string $hash, array $hashes): ?array
    {
        $entry = $this->oldPhp[$relative] ?? null;
        if ($entry === null || $entry['hash'] !== $hash) {
            return null;
        }
        foreach ($entry['files'] as $file => $fileHash) {
            if (($hashes[$file] ?? $this->hashOfFile($file)) !== $fileHash) {
                return null;
            }
        }
        foreach ($entry['absent'] as $class) {
            if (class_exists($class)) {
                return null;
            }
        }
        $this->php[$relative] = $entry;

        return ['findings' => self::findings($entry['findings']), 'traits' => $entry['traits'], 'traitUsers' => $entry['traitUsers'], 'clocks' => $entry['clocks']];
    }

    /**
     * Keep what this run found in a PHP file.
     *
     * @param  string  $relative  The file's path from the root.
     * @param  string  $hash  The hash of its contents.
     * @param  array<string, string>  $hashes  The hash of each PHP file read this run, by its path.
     * @param  Facts  $details  What was found.
     * @param  array{files: list<string>, absent: list<string>}  $asked  What the rules read for it beyond the file.
     */
    public function keepPhp(string $relative, string $hash, array $hashes, array $details, array $asked): void
    {
        $files = [];
        foreach ($asked['files'] as $file) {
            $fileHash = $hashes[$file] ?? $this->hashOfFile($file);
            if ($fileHash === null) {
                return;
            }
            $files[$file] = $fileHash;
        }
        $this->php[$relative] = [
            'hash' => $hash,
            'findings' => self::rows($details['findings']),
            'traits' => $details['traits'],
            'traitUsers' => $details['traitUsers'],
            'clocks' => $details['clocks'],
            'files' => $files,
            'absent' => $asked['absent'],
        ];
    }

    /**
     * What the last run found in a text file read for the words, where it is as it was; else null. An entry
     * given back is kept for the next run.
     *
     * @param  string  $relative  The file's path from the root.
     * @param  string  $hash  The hash of its contents now.
     * @return ?list<Finding>
     */
    public function text(string $relative, string $hash): ?array
    {
        $entry = $this->oldText[$relative] ?? null;
        if ($entry === null || $entry['hash'] !== $hash) {
            return null;
        }
        $this->text[$relative] = $entry;

        return self::findings($entry['findings']);
    }

    /**
     * Keep what this run found in a text file.
     *
     * @param  string  $relative  The file's path from the root.
     * @param  string  $hash  The hash of its contents.
     * @param  list<Finding>  $findings  What was found.
     */
    public function keepText(string $relative, string $hash, array $findings): void
    {
        $this->text[$relative] = ['hash' => $hash, 'findings' => self::rows($findings)];
    }

    /**
     * Write this run's entries in place of the last run's, leaving out every file this run did not read. A
     * cache that cannot be written is left as it was: the next run reads again what it must.
     */
    public function save(): void
    {
        if (! is_dir($this->folder) && ! @mkdir($this->folder, 0775, true) && ! is_dir($this->folder)) {
            return;
        }
        $temporary = @tempnam($this->folder, self::FILE.'.');
        if ($temporary === false) {
            return;
        }
        if (@file_put_contents($temporary, serialize(['key' => $this->key, 'php' => $this->php, 'text' => $this->text])) === false || ! @rename($temporary, $this->folder.'/'.self::FILE)) {
            @unlink($temporary);
        }
    }

    /**
     * The hash of a file read for no other reason, or null where it cannot be read.
     *
     * @param  string  $relative  The file's path from the root.
     */
    private function hashOfFile(string $relative): ?string
    {
        $contents = @file_get_contents($this->root.'/'.$relative);

        return is_string($contents) ? self::hash($contents) : null;
    }

    /**
     * Findings as the cache keeps them: plain rows.
     *
     * @param  list<Finding>  $findings  The findings.
     * @return list<list<string>>
     */
    private static function rows(array $findings): array
    {
        return array_map(static fn (Finding $finding): array => [$finding->file, $finding->function, $finding->rule, $finding->detail], $findings);
    }

    /**
     * Findings from the rows the cache keeps.
     *
     * @param  list<list<string>>  $rows  The rows.
     * @return list<Finding>
     */
    private static function findings(array $rows): array
    {
        return array_map(static fn (array $row): Finding => new Finding($row[0], $row[1], $row[2], $row[3]), $rows);
    }
}
