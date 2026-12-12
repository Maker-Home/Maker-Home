<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Http\Resources\Closures\Closure as ClosureResource;
use App\Http\Resources\Reference;
use App\Models\Announcements\Announcement;
use App\Models\Closures\Closure;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\PublicId;

/**
 * The answers of closures (docs/design.md EVT-27): each with where it stands now, who declared and lifted
 * it, and the ids of its announcements, for a page in a fixed number of statements.
 */
final readonly class ClosureResources
{
    /**
     * @param  ClosureRepository  $closures  Where each stands.
     * @param  IntegrationKeyService  $keys  The id of a key that declared or lifted one.
     */
    public function __construct(
        private ClosureRepository $closures,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answers for closures, in the order given.
     *
     * @param  list<Closure>  $closures  The closures.
     * @return list<ClosureResource>
     */
    public function of(array $closures): array
    {
        if ($closures === []) {
            return [];
        }
        $keys = [];
        foreach ($closures as $closure) {
            if ($closure->declared_by_person_id !== null) {
                $keys[] = $closure->declared_by_person_id;
            }
            if ($closure->lifted_by_person_id !== null) {
                $keys[] = $closure->lifted_by_person_id;
            }
        }
        $people = Person::query()->whereKey(array_values(array_unique($keys)))->get()->keyBy('id');
        $announcementKeys = [];
        foreach ($closures as $closure) {
            $announcementKeys[] = $closure->announcement_id;
            if ($closure->reopening_announcement_id !== null) {
                $announcementKeys[] = $closure->reopening_announcement_id;
            }
        }
        $announcements = Announcement::query()->whereKey($announcementKeys)->get()->keyBy('id');
        $keyIds = $this->keys->referencesOf(array_merge(...array_map(static fn (Closure $closure): array => [$closure->declared_by_integration_key_id, $closure->lifted_by_integration_key_id], $closures)));

        return array_map(function (Closure $closure) use ($people, $keyIds, $announcements): ClosureResource {
            $declarer = $closure->declared_by_person_id === null ? null : $people->get($closure->declared_by_person_id);
            $lifter = $closure->lifted_by_person_id === null ? null : $people->get($closure->lifted_by_person_id);

            return new ClosureResource(
                $closure->publicId(),
                $closure->starts_at,
                $closure->ends_at,
                $closure->reason,
                self::announcementId($announcements->get($closure->announcement_id)),
                $this->closures->stateOf($closure),
                $declarer instanceof Person ? Reference::of($declarer) : null,
                $closure->declared_by_integration_key_id === null ? null : ($keyIds[$closure->declared_by_integration_key_id] ?? null),
                $closure->created_at,
                $closure->lifted_at,
                $lifter instanceof Person ? Reference::of($lifter) : null,
                $closure->lifted_by_integration_key_id === null ? null : ($keyIds[$closure->lifted_by_integration_key_id] ?? null),
                $closure->reopening_announcement_id === null ? null : self::announcementId($announcements->get($closure->reopening_announcement_id)),
            );
        }, $closures);
    }

    /**
     * The public id of an announcement a closure names.
     *
     * @param  ?Announcement  $announcement  The announcement, read for the page.
     *
     * @throws \LogicException When it was not read, which its foreign key prevents.
     */
    private static function announcementId(?Announcement $announcement): PublicId
    {
        return $announcement?->publicId() ?? throw new \LogicException('A closure names an announcement on record.');
    }
}
