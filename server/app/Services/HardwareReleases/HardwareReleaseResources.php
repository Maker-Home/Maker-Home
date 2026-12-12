<?php

declare(strict_types=1);

namespace App\Services\HardwareReleases;

use App\Enums\Catalogue\HardwareType;
use App\Http\Resources\Hardware\HardwareRelease as HardwareReleaseResource;
use App\Http\Resources\Hardware\HardwareReleaseList;
use App\Http\Resources\Reference;
use App\Models\Files\StoredFile;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\HardwareReleases\ReleaseVersion;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The answers for releases (docs/design.md HW-15): the one place a release's answer is put together for a
 * caller, each fact read once for all the releases of an answer, so a page of them costs the same few
 * statements as one. Its program's size and SHA-256 are its stored file's. Whether a piece runs it is
 * worked out when asked, from the version each piece of its type that is not retired last stated, by the
 * hardware's ordering of versions. Who uploaded it is a reference, given as every reference to a person is (SEC-10),
 * and the key that did only to one who may see integration keys.
 */
final readonly class HardwareReleaseResources
{
    /**
     * @param  StoredFiles  $files  Each release's program.
     * @param  HardwareService  $hardware  What each piece last stated.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  IntegrationKeyService  $keys  The key that uploaded a release, where a key did.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private StoredFiles $files,
        private HardwareService $hardware,
        private PersonMentions $mentions,
        private IntegrationKeyService $keys,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the releases that keep their program with its fingerprint, newest first.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?HardwareType  $type  Only releases for this type; null for every type.
     * @param  Caller  $caller  Who is asking.
     * @return HardwareReleaseList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?HardwareType $type, Caller $caller): HardwareReleaseList|Refusal
    {
        // A release whose program is gone, or has no fingerprint, has no answer, so it is left out before the page is cut.
        $query = HardwareRelease::query()->whereExists(static fn (QueryBuilder $program): QueryBuilder => $program->selectRaw('1')->from('stored_files')
            ->where('stored_files.purpose', HardwareReleases::PURPOSE)
            ->whereColumn('stored_files.owner_id', 'hardware_releases.id')
            ->whereNotNull('stored_files.sha256'));
        if ($type !== null) {
            $query->where('hardware_type', $type->value);
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderByDesc('created_at')->orderByDesc('id');
        $found = $this->pager->page($ordered, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        /** @var list<HardwareRelease> $releases */
        $releases = $found->items;

        return new HardwareReleaseList($this->of($releases, $caller), $found->nextCursor, $found->previousCursor, $found->totalSize, $found->totalSizeIsMore);
    }

    /**
     * The answer for one release.
     *
     * @param  HardwareRelease  $release  The release, saved, with its program kept.
     * @param  Caller  $caller  Who is asking.
     *
     * @throws \LogicException When its program is gone or has no fingerprint, which nothing leaves so.
     */
    public function one(HardwareRelease $release, Caller $caller): HardwareReleaseResource
    {
        return $this->of([$release], $caller)[0] ?? throw new \LogicException('A release keeps its program, held to its fingerprint.');
    }

    /**
     * The answers for some releases, in their order. A release whose program is gone, as one deleted
     * after the releases were read and before their programs were, is left out.
     *
     * @param  list<HardwareRelease>  $releases  The releases, saved.
     * @param  Caller  $caller  Who is asking.
     * @return list<HardwareReleaseResource>
     */
    public function of(array $releases, Caller $caller): array
    {
        if ($releases === []) {
            return [];
        }
        $programs = $this->files->ofOwners(HardwareReleases::PURPOSE, array_map(static fn (HardwareRelease $release): int => $release->id, $releases));
        $personIds = array_values(array_unique(array_filter(array_map(static fn (HardwareRelease $release): ?int => $release->uploaded_by_person_id, $releases), static fn (?int $id): bool => $id !== null)));
        $people = [];
        foreach ($personIds === [] ? [] : Person::query()->whereKey($personIds)->get() as $person) {
            $people[$person->id] = $person;
        }
        $shown = $this->mentions->givenTo($caller);
        $keyIds = $this->keys->referencesOf(array_map(static fn (HardwareRelease $release): ?int => $release->uploaded_by_integration_key_id, $releases));
        $stated = $this->statedByType(array_values(array_unique(array_map(static fn (HardwareRelease $release): string => $release->hardware_type, $releases))));
        $resources = [];
        foreach ($releases as $release) {
            $program = $programs[$release->id][0] ?? null;
            if (! $program instanceof StoredFile || $program->sha256 === null) {
                continue;
            }
            $person = $release->uploaded_by_person_id === null ? null : $people[$release->uploaded_by_person_id] ?? null;
            $resources[] = new HardwareReleaseResource(
                $release->publicId(),
                $release->typeOf(),
                $release->version,
                $program->size_bytes,
                $program->sha256,
                $release->created_at,
                $person !== null && $shown($person) ? Reference::of($person) : null,
                self::inUse($release, $stated[$release->hardware_type] ?? []),
                $release->uploaded_by_integration_key_id === null ? null : ($keyIds[$release->uploaded_by_integration_key_id] ?? null),
            );
        }

        return $resources;
    }

    /**
     * The versions the pieces of some types that are not retired last stated, by type, each numbered one once.
     *
     * @param  list<string>  $types  The types' keys.
     * @return array<string, list<string>> By the type's key.
     */
    private function statedByType(array $types): array
    {
        $pieces = array_values(Hardware::query()->whereIn('type', $types)->whereNull('retired_at')->orderBy('id')->get()->all());
        $details = $this->hardware->getDetails($pieces);
        $stated = [];
        foreach ($pieces as $piece) {
            $version = $details[$piece->id]->seen?->clientVersion;
            if ($version !== null && ReleaseVersion::numbered($version)) {
                $stated[$piece->type][$version] = true;
            }
        }

        return array_map(static fn (array $versions): array => array_map('strval', array_keys($versions)), $stated);
    }

    /**
     * Whether a piece states it runs a release's version, by the hardware's ordering.
     *
     * @param  HardwareRelease  $release  The release.
     * @param  list<string>  $stated  The numbered versions the pieces of its type state.
     */
    private static function inUse(HardwareRelease $release, array $stated): bool
    {
        foreach ($stated as $version) {
            if (ReleaseVersion::compare($version, $release->version) === 0) {
                return true;
            }
        }

        return false;
    }
}
