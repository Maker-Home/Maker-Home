<?php

declare(strict_types=1);

namespace Plugins\LocalDisk;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\StorageObject;
use App\Contracts\Capabilities\StoredObject;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\StandardRefusals;
use App\Support\Backups\ApplicationFolders;
use App\Support\Refusal;

/**
 * The first storage plugin (docs/design.md section 6.2, SEC-17, CNT-3): a folder on this server's own
 * disk, set in its settings, outside the web root. In the containers it is the files volume, at
 * /var/lib/makerhome/files in the server, the scheduler and the worker, so a job reads what an operation
 * kept. Nothing serves the folder: the web server serves static files only under `/assets/`, and a file
 * leaves only through an operation of the part it belongs to.
 *
 * An object's location is its name, a path of segments under the folder. Each segment begins with a
 * letter or a digit and holds only letters, digits, dots, dashes and underscores, and the name ends with
 * its last one, so no name can climb out with `..`, start from the root, land on a hidden file or carry a
 * line feed. A name is walked from the folder down a segment at a time: a segment that is a link is
 * refused, and a missing folder is made singly, so nothing is ever made past a link or outside the
 * folder. Each folder made takes the mode of the store's own folder, so every account that uses the store
 * (the server, a worker, a command) reaches what another put there. What is opened or written is held to
 * the folder again at the use, its links resolved, so a link placed after the name was checked is not
 * followed. Anything else is refused as invalidArgument. A folder that is not set, not an absolute path to a folder that exists, or that is
 * inside the application's own folders is refused as unavailable.
 *
 * An object is copied in under a hidden name of its own, forced to the disk, checked against its size
 * and SHA-256 and only then given its name, and the folder that holds it is forced to the disk after,
 * with each folder made for it, so the name stands after a power cut once the put has answered; a copy
 * cut short never stands as an object, and a copy that fails, by a full disk or a stream that gives out,
 * is removed whatever way it fails. A copy a process killed at its time limit left behind, which ran no
 * clean-up, is never opened. It is listed with what the folder holds, so the files part's comparison
 * with the records names it, and a put into its folder removes it once nothing has written it for
 * longer than any file is moved for: a put that is writing its own copy beside it touches that copy at
 * every write. It keeps what it is given until the core removes it.
 */
final readonly class LocalDiskStorage implements StorageInterface
{
    /** The setting that names the folder. */
    public const string FOLDER_SETTING = 'folder';

    /** How many bytes are copied at a time. */
    private const int CHUNK_BYTES = 65536;

    /** One segment of a name. */
    private const string SEGMENT = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/';

    /** The hidden copy of a put in progress, beside the object it will become. */
    private const string PARTIAL = '/^\.[A-Za-z0-9][A-Za-z0-9._-]{0,127}\.[0-9a-f]{12}\.partial\z/';

    /**
     * How long a hidden copy may stand unwritten before a put into its folder removes it, in seconds: a
     * day, past any time a file is given to move in, since the plugin is not told that setting.
     */
    public const int ABANDONED_SECONDS = 86400;

    /**
     * @param  PluginContext  $context  Its settings.
     * @param  ApplicationFolders  $application  The folders it refuses to keep files inside.
     */
    public function __construct(
        private PluginContext $context,
        private ApplicationFolders $application,
    ) {}

    /**
     * Whether the folder is set, fit and can be written, by writing a file there and removing it.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        $folder = $this->folder();
        if ($folder instanceof Refusal) {
            return new SelfTestOutcome(false, $folder->message);
        }
        $probe = $folder.'/.probe-'.bin2hex(random_bytes(6));
        if (@file_put_contents($probe, 'probe') !== 5) {
            return new SelfTestOutcome(false, "The folder {$folder} cannot be written by the server's account.");
        }
        unlink($probe);

        return new SelfTestOutcome(true, "The folder {$folder} can be written.");
    }

    /**
     * Copy an object into the folder under its name.
     *
     * @param  StorageObject  $object  The object.
     * @return StoredObject|Refusal A refusal with code `invalidArgument` for a name that would reach outside the
     *                              folder, `unavailable` when the folder is not fit or the copy cannot be
     *                              made whole.
     */
    #[\Override]
    public function put(StorageObject $object): StoredObject|Refusal
    {
        $made = [];
        $target = $this->path($object->path, true, $made);
        if ($target instanceof Refusal) {
            return $target;
        }
        self::removeAbandoned(dirname($target));
        if (is_file($target) && hash_file('sha256', $target) === $object->sha256) {
            return new StoredObject($object->path, (int) filesize($target), $object->sha256);
        }
        $partial = dirname($target).'/.'.basename($target).'.'.bin2hex(random_bytes(6)).'.partial';
        $named = false;
        try {
            $copied = $this->copy($object->content, $partial);
            if ($copied === null) {
                return $this->unavailable('The file could not be copied into the folder: it may be full or not writable.');
            }
            if ($copied !== [$object->sizeBytes, $object->sha256]) {
                return $this->unavailable('The copy in the folder does not match the file it was created from.');
            }
            if (! $this->inside(dirname($partial))) {
                return self::outside('A folder of the name was made a link that leads out of the store while the file was copied.');
            }
            if (! @rename($partial, $target)) {
                return $this->unavailable('The file could not be given its name in the folder.');
            }
            $named = true;
        } finally {
            if (! $named) {
                @unlink($partial);
            }
        }
        // The name, and each folder made for it, stand after a power cut only once their folders are forced to the disk too.
        foreach ([dirname($target), ...array_map(dirname(...), $made)] as $folder) {
            if (! self::forceToDisk($folder)) {
                return $this->unavailable('The folder that holds the file could not be forced to the disk.');
            }
        }

        return new StoredObject($object->path, $object->sizeBytes, $object->sha256);
    }

    /**
     * Read a kept object back as a stream.
     *
     * @param  StoredObject  $entry  The object.
     * @return \SplFileObject|Refusal A refusal with code `notFound` when the folder no longer holds it,
     *                                `invalidArgument` for a path outside it, `unavailable` when the folder
     *                                is not fit.
     */
    #[\Override]
    public function readStream(StoredObject $entry): \SplFileObject|Refusal
    {
        $path = $this->path($entry->path, false);
        if ($path instanceof Refusal) {
            return $path;
        }
        if (! is_file($path)) {
            return StandardRefusals::notFound();
        }
        try {
            $opened = new \SplFileObject($path, 'rb');
        } catch (\RuntimeException) {
            return $this->unavailable('The file is in the folder and cannot be read by the server\'s account.');
        }
        // What was opened is held to the folder again, so a link placed after the name was checked is not followed.
        $real = realpath($path);
        $found = $real === false || ! $this->inside($real) ? false : @stat($real);
        $held = $opened->fstat();
        if ($found === false || [$found['dev'], $found['ino']] !== [$held['dev'], $held['ino']]) {
            return self::outside('The file was reached through a link that leads out of the store.');
        }

        return $opened;
    }

    /**
     * Whether the folder holds an object.
     *
     * @param  StoredObject  $entry  The object.
     * @return bool|Refusal A refusal with code `invalidArgument` for a path outside it, `unavailable` when
     *                      the folder is not fit.
     */
    #[\Override]
    public function exists(StoredObject $entry): bool|Refusal
    {
        $path = $this->path($entry->path, false);

        return $path instanceof Refusal ? $path : is_file($path);
    }

    /**
     * Delete a kept object, and the folders it leaves empty.
     *
     * @param  StoredObject  $entry  The object.
     * @return true|Refusal A refusal with code `notFound` when the folder no longer holds it, `invalidArgument`
     *                      for a path outside it, `unavailable` when the folder is not fit.
     */
    #[\Override]
    public function delete(StoredObject $entry): true|Refusal
    {
        $folder = $this->folder();
        $path = $this->path($entry->path, false);
        if ($path instanceof Refusal || $folder instanceof Refusal) {
            return $path instanceof Refusal ? $path : $folder;
        }
        if (! is_file($path)) {
            return StandardRefusals::notFound();
        }
        unlink($path);
        for ($parent = dirname($path); $parent !== $folder && str_starts_with($parent, $folder.'/'); $parent = dirname($parent)) {
            if (! @rmdir($parent)) {
                break;
            }
        }

        return true;
    }

    /**
     * The paths the folder holds, in byte order, a page at a time, with the hidden copy of any put
     * in progress or cut short, which no record names.
     *
     * @param  ?string  $after  The last location of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>|Refusal A refusal with code `unavailable` when the folder is not fit.
     */
    #[\Override]
    public function list(?string $after, int $limit): array|Refusal
    {
        $folder = $this->folder();
        if ($folder instanceof Refusal) {
            return $folder;
        }
        $locations = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile()) {
                continue;
            }
            $location = substr($file->getPathname(), strlen($folder) + 1);
            if (($this->segments($location) !== null || self::isPartial($location)) && ($after === null || strcmp($location, $after) > 0)) {
                $locations[] = $location;
            }
        }
        usort($locations, strcmp(...));

        return array_slice($locations, 0, max(0, $limit));
    }

    /**
     * Copy a stream from its start into a new file, forced to the disk.
     *
     * @param  \SplFileObject  $content  The stream.
     * @param  string  $to  The file to make.
     * @return ?array{0: int, 1: string} The size copied and its SHA-256 in hex; null when it could not be
     *                                   written whole.
     */
    private function copy(\SplFileObject $content, string $to): ?array
    {
        $out = @fopen($to, 'xb');
        if ($out === false) {
            return null;
        }
        $digest = hash_init('sha256');
        $size = 0;
        $content->rewind();
        while (! $content->eof()) {
            $chunk = $content->fread(self::CHUNK_BYTES);
            if ($chunk === false) {
                fclose($out);

                return null;
            }
            if ($chunk === '') {
                continue;
            }
            // A write the disk refuses, when it is full, is answered here and not raised.
            if (@fwrite($out, $chunk) !== strlen($chunk)) {
                fclose($out);

                return null;
            }
            hash_update($digest, $chunk);
            $size += strlen($chunk);
        }
        $synced = fflush($out) && fsync($out);
        fclose($out);

        return $synced ? [$size, hash_final($digest)] : null;
    }

    /**
     * Remove the hidden copies in a folder that nothing has written for longer than
     * {@see ABANDONED_SECONDS}: what a process killed in a put left. One that cannot be removed is left.
     *
     * @param  string  $folder  The folder, inside the store.
     */
    private static function removeAbandoned(string $folder): void
    {
        foreach (glob($folder.'/.*.partial') ?: [] as $copy) {
            $written = @filemtime($copy);
            if (self::isPartial(basename($copy)) && is_file($copy) && ! is_link($copy) && $written !== false && $written < time() - self::ABANDONED_SECONDS) {
                @unlink($copy);
            }
        }
    }

    /**
     * Whether a location is the hidden copy of a put, under folders that are plain segments.
     *
     * @param  string  $location  The location.
     */
    private static function isPartial(string $location): bool
    {
        $segments = explode('/', $location);
        $last = array_pop($segments);
        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1) {
                return false;
            }
        }

        return preg_match(self::PARTIAL, $last) === 1;
    }

    /**
     * Force a file or a folder to the disk.
     *
     * @param  string  $path  The file or the folder.
     * @return bool Whether the disk took it.
     */
    private static function forceToDisk(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $synced = @fsync($handle);
        fclose($handle);

        return $synced;
    }

    /**
     * The file a name or a location lands on inside the folder.
     *
     * @param  string  $name  The name or the location.
     * @param  bool  $making  Whether the folders it lands in are made when they are missing.
     * @param  list<string>  $made  Given each folder made, in the order made.
     * @return string|Refusal A refusal with code `invalidArgument` when it would reach outside the folder,
     *                        `unavailable` when the folder is not fit or its folders cannot be made.
     */
    private function path(string $name, bool $making, array &$made = []): string|Refusal
    {
        $folder = $this->folder();
        if ($folder instanceof Refusal) {
            return $folder;
        }
        $segments = $this->segments($name);
        if ($segments === null) {
            return self::outside('A name is segments of letters, digits, dots, dashes and underscores, each beginning with a letter or a digit, joined by slashes.');
        }
        // Walked from the folder down, a segment at a time, so no folder is made past a link and none outside.
        $mode = fileperms($folder) & 0o777;
        $path = $folder;
        foreach ($segments as $index => $segment) {
            $path .= '/'.$segment;
            if (is_link($path)) {
                return self::outside('A segment of the name is a link, which could lead out of the store.');
            }
            if ($index === count($segments) - 1 || is_dir($path)) {
                continue;
            }
            if (! $making) {
                break;
            }
            if (@mkdir($path, $mode)) {
                $made[] = $path;
            } elseif (! is_dir($path)) {
                return $this->unavailable('A folder for the file could not be created in the folder files are kept in.');
            }
            // Made with the store's own mode, whatever the account's mask, so every account that uses the store reaches it.
            @chmod($path, $mode);
        }
        $parent = dirname($path);
        if (is_dir($parent) && ! $this->inside($parent)) {
            return self::outside('A folder inside the store leads out of it.');
        }

        return $folder.'/'.implode('/', $segments);
    }

    /**
     * Whether a folder or a file, its links resolved, is inside the store's folder or is that folder.
     *
     * @param  string  $path  The folder or the file.
     */
    private function inside(string $path): bool
    {
        $folder = $this->folder();
        $real = realpath($path);

        return ! $folder instanceof Refusal && $real !== false && ($real === $folder || str_starts_with($real, $folder.'/'));
    }

    /**
     * The segments of a name, or null when it is not a plain path of segments.
     *
     * @param  string  $name  The name.
     * @return ?list<string>
     */
    private function segments(string $name): ?array
    {
        $segments = explode('/', $name);
        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1) {
                return null;
            }
        }

        return $segments;
    }

    /**
     * The folder, as set and found fit, without a closing slash.
     *
     * @return string|Refusal A refusal with code `unavailable` saying what is wrong with it.
     */
    private function folder(): string|Refusal
    {
        $set = $this->context->settings->text(self::FOLDER_SETTING);
        if ($set === null || trim($set) === '') {
            return $this->unavailable('No folder is set for stored files.');
        }
        if (! str_starts_with($set, '/')) {
            return $this->unavailable("The folder for stored files {$set} is not an absolute path.");
        }
        if (! is_dir($set)) {
            return $this->unavailable("The folder for stored files {$set} does not exist or is not a folder.");
        }
        $inside = $this->application->holding($set);
        if ($inside !== null) {
            return $this->unavailable("The folder for stored files {$set} is inside the application's own folder {$inside}. Choose a folder outside it, such as the files volume.");
        }

        return rtrim((string) realpath($set), '/');
    }

    /**
     * The refusal of a name or a location that would reach outside the store.
     *
     * @param  string  $detail  Why, for an admin.
     */
    private static function outside(string $detail): Refusal
    {
        return new Refusal(RefusalCode::InvalidArgument, 'That name would reach outside the folder files are kept in.', $detail);
    }

    /**
     * The refusal of a folder or a copy that cannot be used now.
     *
     * @param  string  $message  What is wrong, for an admin.
     */
    private function unavailable(string $message): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $message, 'The storage plugin cannot keep or give a file now; its own test says why.');
    }
}
