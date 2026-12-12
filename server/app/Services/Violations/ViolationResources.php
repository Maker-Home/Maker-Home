<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Http\Resources\Reference;
use App\Http\Resources\Violations\Violation as ViolationResource;
use App\Http\Resources\Violations\ViolationFile;
use App\Http\Resources\Violations\ViolationReview;
use App\Models\Areas\Area;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Models\Violations\Violation;
use App\Services\IntegrationKeys\IntegrationKeyService;

/**
 * The answers for violations (docs/design.md VIO-7), each with its type, its person, its place, who recorded,
 * withdrew and reviewed it, and, for a read of one, its files, read together for a page in a fixed number of
 * statements. The admins' fields are cut by the answer writer for each caller ({@see ViolationResource}).
 */
final readonly class ViolationResources
{
    /**
     * @param  Violations  $violations  The moment the statuses are read at.
     * @param  ViolationTypes  $types  Their types.
     * @param  ViolationFiles  $files  Their files.
     * @param  IntegrationKeyService  $keys  The integration keys that acted on them.
     */
    public function __construct(
        private Violations $violations,
        private ViolationTypes $types,
        private ViolationFiles $files,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer for one violation, with its files.
     *
     * @param  Violation  $violation  The violation.
     */
    public function one(Violation $violation): ViolationResource
    {
        return $this->of([$violation], true)[0];
    }

    /**
     * The answers for some violations, read together.
     *
     * @param  list<Violation>  $violations  The violations.
     * @param  bool  $withFiles  Whether their files are read: for a read of one, and not for a row.
     * @return list<ViolationResource>
     */
    public function of(array $violations, bool $withFiles = false): array
    {
        if ($violations === []) {
            return [];
        }
        $now = $this->violations->now();
        $types = $this->types->byKeys(array_map(static fn (Violation $violation): int => $violation->violation_type_id, $violations));
        $personKeys = [];
        $keyIds = [];
        $areaKeys = [];
        $toolKeys = [];
        foreach ($violations as $violation) {
            foreach ([$violation->person_id, $violation->recorded_by_person_id, $violation->withdrawn_by_person_id, $violation->reviewed_by_person_id] as $key) {
                if ($key !== null) {
                    $personKeys[$key] = true;
                }
            }
            array_push($keyIds, $violation->recorded_by_integration_key_id, $violation->withdrawn_by_integration_key_id, $violation->reviewed_by_integration_key_id);
            if ($violation->area_id !== null) {
                $areaKeys[$violation->area_id] = true;
            }
            if ($violation->tool_id !== null) {
                $toolKeys[$violation->tool_id] = true;
            }
        }
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_keys($personKeys))->get()->keyBy('id')->all();
        /** @var array<int, Area> $areas */
        $areas = $areaKeys === [] ? [] : Area::query()->whereKey(array_keys($areaKeys))->get()->keyBy('id')->all();
        /** @var array<int, Tool> $tools */
        $tools = $toolKeys === [] ? [] : Tool::query()->whereKey(array_keys($toolKeys))->get()->keyBy('id')->all();
        $keys = $this->keys->referencesOf($keyIds);
        $files = $withFiles ? $this->files->ofMany(array_map(static fn (Violation $violation): int => $violation->id, $violations)) : [];
        $resources = [];
        foreach ($violations as $violation) {
            $type = $types[$violation->violation_type_id] ?? throw new \LogicException('A violation names a type on file.');
            $person = $people[$violation->person_id] ?? throw new \LogicException('A violation names a person on file.');
            $mention = static fn (?int $key): ?Reference => $key === null || ! isset($people[$key]) ? null : Reference::of($people[$key]);
            $area = $violation->area_id === null ? null : ($areas[$violation->area_id] ?? null);
            $tool = $violation->tool_id === null ? null : ($tools[$violation->tool_id] ?? null);
            $resources[] = new ViolationResource(
                $violation->publicId(),
                $person->publicId(),
                Reference::byId($type->publicId(), $type->name),
                $violation->occurred_at,
                $violation->words_for_person,
                Violations::statusAt($violation, $now),
                Violations::countsUntil($violation),
                $violation->withdrawn_at,
                $violation->points,
                $violation->person_is_told,
                $violation->happened,
                $violation->consequence,
                $area === null ? null : Reference::of($area),
                $tool === null ? null : Reference::of($tool),
                $violation->links,
                $mention($violation->recorded_by_person_id),
                $violation->recorded_by_integration_key_id === null ? null : ($keys[$violation->recorded_by_integration_key_id] ?? null),
                $violation->recorded_at,
                $mention($violation->withdrawn_by_person_id),
                $violation->withdrawn_by_integration_key_id === null ? null : ($keys[$violation->withdrawn_by_integration_key_id] ?? null),
                $violation->withdraw_reason,
                $violation->reviewed_at === null || $violation->review === null ? null : new ViolationReview(
                    $violation->review,
                    $mention($violation->reviewed_by_person_id),
                    $violation->reviewed_by_integration_key_id === null ? null : ($keys[$violation->reviewed_by_integration_key_id] ?? null),
                    $violation->reviewed_at,
                ),
                $withFiles ? array_map(static fn (StoredFile $file): ViolationFile => ViolationFile::of($file), $files[$violation->id] ?? []) : null,
                $violation,
            );
        }

        return $resources;
    }
}
