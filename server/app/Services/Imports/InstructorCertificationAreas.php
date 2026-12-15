<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\SettingsReader;
use App\Models\Areas\Area;
use App\Models\Categories\Category;
use App\Models\Certifications\Certification;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramCategory;
use App\Services\Areas\Areas;
use App\Services\Certifications\Certifications;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\CertificationChange;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\InstructorCertificationArea;
use App\Support\Refusal;

/**
 * Where the certification of a class's teachers starts (docs/design.md MIG-2, CERT-11): the import places it
 * once, when it makes the class, and the one-off script places each that has no area, both by
 * {@see InstructorCertificationArea} over the category area map of a source. It is placed through the
 * certifications part's ordinary change, which audits it as any change is audited, and from then on it is an
 * ordinary certification an admin moves by hand.
 */
final readonly class InstructorCertificationAreas
{
    /**
     * @param  SettingsReader  $settings  The category area map.
     * @param  Areas  $areas  The areas the map names, and the lock on the one a certification is placed in.
     * @param  Certifications  $certifications  Changes the certification's area.
     */
    public function __construct(
        private SettingsReader $settings,
        private Areas $areas,
        private Certifications $certifications,
    ) {}

    /**
     * The area in use the certification of a program's teachers starts in, by the rule of
     * {@see InstructorCertificationArea}. Nothing is locked or written.
     *
     * @param  ?string  $sourceName  The source whose map is read; null for none, so only what the program grants counts.
     * @param  int  $programKey  The program's row key.
     * @param  list<string>  $categoryNames  The names of the program's categories, in its order of them.
     * @return ?Area The area; null for none.
     */
    public function areaFor(?string $sourceName, int $programKey, array $categoryNames): ?Area
    {
        $entries = $sourceName === null ? [] : ($this->settings->structured(ImportSettings::CATEGORY_AREA_MAP)[$sourceName] ?? []);
        /** @var list<?int> $granted */
        $granted = array_values(Certification::query()->where('program_id', $programKey)->whereNull('retired_at')->pluck('area_id')->all());
        $key = InstructorCertificationArea::of(is_array($entries) ? $entries : [], $categoryNames, $granted, function (string $publicId): ?int {
            $area = $this->areas->record($publicId);

            return $area !== null && $area->retired_at === null ? $area->id : null;
        });

        return $key === null ? null : Area::query()->whereKey($key)->whereNull('retired_at')->first();
    }

    /**
     * Put a certification in an area, through the ordinary change, the area taken for update so it is not
     * retired meanwhile. The caller has its actor set.
     *
     * @param  Certification  $certification  The certification.
     * @param  Area  $area  The area.
     * @return Certification|Refusal The certification as it now stands; a refusal with code `notFound` for an area retired since it was read, or what the change refuses.
     */
    public function place(Certification $certification, Area $area): Certification|Refusal
    {
        $locked = $this->areas->inUseForUpdate($area->public_id);
        if ($locked === null) {
            return StandardRefusals::notFound();
        }

        return $this->certifications->change($certification, new CertificationChange(changesArea: true, area: $locked));
    }

    /**
     * The names of a program's categories, in the order they were named.
     *
     * @param  int  $programKey  The program's row key.
     * @return list<string>
     */
    public function categoryNames(int $programKey): array
    {
        $keys = array_map(intval(...), ProgramCategory::query()->where('program_id', $programKey)->orderBy('id')->pluck('category_id')->all());
        $names = Category::query()->whereIn('id', $keys)->pluck('name', 'id')->all();

        return array_values(array_map(static fn (int $key): string => (string) $names[$key], array_filter($keys, static fn (int $key): bool => isset($names[$key]))));
    }

    /**
     * Each certification a program names for its teachers that is not deleted, with its program, by the
     * program's row key: what the one-off script reads, placing those that have no area.
     *
     * @return list<array{program: Program, certification: Certification}>
     */
    public function teachersCertifications(): array
    {
        $found = [];
        foreach (Program::query()->whereNotNull('instructor_certification_id')->orderBy('id')->get() as $program) {
            $certification = Certification::query()->whereKey($program->instructor_certification_id)->whereNull('retired_at')->first();
            if ($certification !== null) {
                $found[] = ['program' => $program, 'certification' => $certification];
            }
        }

        return $found;
    }
}
