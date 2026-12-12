<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\StorageAbility;
use App\Support\Refusal;

/**
 * The `storageInterface` capability (docs/design.md section 6.2, SEC-17, CNT-3): where the system keeps
 * the files it stores, a photo, a page's file, an export, already in the form the core keeps them in,
 * encrypted where their purpose asks. It puts a stream at a path, reads one back as a stream, deletes one
 * and says whether one exists. Whether it lists every path it holds is its declared ability
 * ({@see StorageAbility}). The methods take Laravel's filesystem words, `put`, `readStream`, `exists` and
 * `delete`, and the standard verb for a paged listing, `list`.
 *
 * The core chooses every path, a plain path of segments, and records where each object is kept. A
 * plugin refuses a path that would reach outside its own store. It decides nothing about a file: who may
 * read it, its type, its size and how long it is kept are the core's.
 */
interface StorageInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '3';

    /**
     * Keep one object at its path. Putting it again at a path it already holds with the same checksum
     * stores nothing again and answers as the first did; with another checksum it replaces it.
     *
     * @param  StorageObject  $object  What to keep, read from its stream's start.
     * @return StoredObject|Refusal A refusal with code `invalidArgument` for a path that would reach outside its
     *                              store, `unavailable` when it cannot take it now or the copy cannot be
     *                              made whole.
     */
    public function put(StorageObject $object): StoredObject|Refusal;

    /**
     * Read a kept object back, as a stream read from its start.
     *
     * @param  StoredObject  $object  The object, as {@see put()} answered it.
     * @return \SplFileObject|Refusal A refusal with code `notFound` when it no longer holds it, `invalidArgument`
     *                                for a path outside its store, `unavailable` when it cannot now.
     */
    public function readStream(StoredObject $object): \SplFileObject|Refusal;

    /**
     * Whether an object exists in its store.
     *
     * @param  StoredObject  $object  The object.
     * @return bool|Refusal A refusal with code `invalidArgument` for a path outside its store, `unavailable` when
     *                      it cannot say now.
     */
    public function exists(StoredObject $object): bool|Refusal;

    /**
     * Delete a kept object.
     *
     * @param  StoredObject  $object  The object.
     * @return true|Refusal A refusal with code `notFound` when it no longer holds it, `invalidArgument` for a
     *                      path outside its store, `unavailable` when it cannot now.
     */
    public function delete(StoredObject $object): true|Refusal;

    /**
     * The paths of every object it holds, in byte order, a page at a time. Only a plugin that declares
     * it lists is asked.
     *
     * @param  ?string  $after  The last path of the page before; null for the first page.
     * @param  int  $limit  The most paths to answer, from 1.
     * @return list<string>|Refusal A refusal with code `unavailable` when it cannot list now.
     */
    public function list(?string $after, int $limit): array|Refusal;
}
