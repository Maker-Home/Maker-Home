<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\StorageProviderAbility;
use App\Support\Refusal;

/**
 * The `storageProvider` capability (docs/design.md section 6.2, SEC-17, CNT-3): where the system keeps
 * the files it stores, a photo, a page's file, an export, already in the form the core keeps them in,
 * encrypted where their purpose asks. It puts a stream under a name, gives one back, removes one and says
 * whether it holds one. Whether it lists what it holds is its declared ability
 * ({@see StorageProviderAbility}).
 *
 * The core chooses every name, a plain path of segments, and records where each object is kept. A
 * provider refuses a name or a location that would reach outside its own store. It decides nothing about
 * a file: who may read it, its type, its size and how long it is kept are the core's.
 */
interface StorageProvider extends Provider
{
    /** The contract's version (INT-12). */
    public const string VERSION = '1';

    /**
     * Keep one object under its name. Putting it again under a name it already holds with the same
     * checksum stores nothing again and answers as the first did; with another checksum it replaces it.
     *
     * @param  StorageObject  $object  What to keep, read from its stream's start.
     * @return StorageEntry|Refusal A refusal with code `malformed` for a name that would reach outside its
     *                              store, `unavailable` when it cannot take it now or the copy cannot be
     *                              made whole.
     */
    public function put(StorageObject $object): StorageEntry|Refusal;

    /**
     * Give a kept object back, as a stream read from its start.
     *
     * @param  StorageEntry  $entry  The object, as {@see put()} answered it.
     * @return \SplFileObject|Refusal A refusal with code `notFound` when it no longer holds it, `malformed`
     *                                for a location outside its store, `unavailable` when it cannot now.
     */
    public function open(StorageEntry $entry): \SplFileObject|Refusal;

    /**
     * Whether it holds an object.
     *
     * @param  StorageEntry  $entry  The object.
     * @return bool|Refusal A refusal with code `malformed` for a location outside its store,
     *                      `unavailable` when it cannot say now.
     */
    public function holds(StorageEntry $entry): bool|Refusal;

    /**
     * Remove a kept object.
     *
     * @param  StorageEntry  $entry  The object.
     * @return true|Refusal A refusal with code `notFound` when it no longer holds it, `malformed` for a
     *                      location outside its store, `unavailable` when it cannot now.
     */
    public function remove(StorageEntry $entry): true|Refusal;

    /**
     * The locations of the objects it holds, in byte order, a page at a time. Only a provider that
     * declares it lists is asked.
     *
     * @param  ?string  $after  The last location of the page before; null for the first page.
     * @param  int  $limit  The most locations to answer, from 1.
     * @return list<string>|Refusal A refusal with code `unavailable` when it cannot list now.
     */
    public function held(?string $after, int $limit): array|Refusal;
}
