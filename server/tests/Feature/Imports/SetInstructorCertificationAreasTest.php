<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\Sessions\ProgramType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Programs\Program;
use App\Services\Areas\Areas;
use App\Services\Categories\Categories;
use App\Services\Certifications\Certifications;
use App\Services\Programs\ProgramInstructors;
use App\Support\Certifications\CertificationChange;
use App\Support\Imports\ImportSettings;
use App\Support\Programs\NewProgram;
use App\Support\Sessions\PricingLevelInput;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\ProgramFixture;
use Illuminate\Support\Facades\DB;

/**
 * The one-off set-instructor-certification-areas (docs/design.md MIG-2, CERT-11): a dry run writes nothing
 * and lists what it would place; a write places a certification of a class's teachers that has no area in the
 * area the category area map of the source names for the class's category, and never touches one that has an
 * area.
 */
final class SetInstructorCertificationAreasTest extends ImportsTestCase
{
    /** The script's artisan name. */
    private const string COMMAND = 'mh:oneoff:set-instructor-certification-areas';

    public function test_a_blank_is_placed_by_the_map_one_placed_is_left_and_a_dry_run_writes_nothing(): void
    {
        $source = $this->source(['readsEvents']);
        $tail = $this->tail();
        $areas = $this->app->make(AreaFixture::class);
        $shop = $areas->area('Shop');
        $other = $areas->area('Other');
        $category = $this->app->make(Categories::class)->create("Welding {$tail}");
        $this->settings->set(ImportSettings::CATEGORY_AREA_MAP, [$source->name() => ["Welding {$tail}" => $shop->id]]);
        $blank = $this->taught("Welding Basics {$tail}", $category->public_id);
        $placed = $this->taught("Welding More {$tail}", $category->public_id);
        DB::transaction(function () use ($placed, $other): void {
            $locked = $this->app->make(Areas::class)->inUseForUpdate($other->id);
            $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->change($placed, new CertificationChange(changesArea: true, area: $locked)));
        });
        $options = ['--source' => $source->id->value];

        [$dryExit, $dryOutput] = $this->runCommand(self::COMMAND, $options);

        $this->assertSame(0, $dryExit, $dryOutput);
        $this->assertStringContainsString('Dry run: nothing was written.', $dryOutput);
        $this->assertStringContainsString($blank->public_id, $dryOutput);
        $this->assertStringNotContainsString($placed->public_id, $dryOutput);
        $this->assertNull($this->areaOf($blank), 'A dry run writes nothing.');

        [$exit, $output] = $this->runCommand(self::COMMAND, [...$options, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame([$this->areaKey($shop->id), $this->areaKey($other->id)], [$this->areaOf($blank), $this->areaOf($placed)]);
    }

    /**
     * The certification of the teachers of a class made in a category, with one instructor.
     *
     * @param  string  $name  The class's name.
     * @param  string  $categoryId  The category's public id.
     */
    private function taught(string $name, string $categoryId): Certification
    {
        $program = $this->app->make(ProgramFixture::class)->program(new NewProgram($name, 'A class.', [new PricingLevelInput(null, null, null, null, null, null, null)], 7200, 6, [], ProgramType::ClassProgram, categoryIds: [$categoryId]));
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $this->people->person()));

        return $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->sole();
    }

    /**
     * The row key of a certification's area as stored now; null for none.
     *
     * @param  Certification  $certification  The certification.
     */
    private function areaOf(Certification $certification): ?int
    {
        $key = $this->stored(Certification::class)->whereKey($certification->id)->value('area_id');

        return $key === null ? null : (int) $key;
    }

    /**
     * The row key of an area by its public id.
     *
     * @param  string  $publicId  Its public id.
     */
    private function areaKey(string $publicId): int
    {
        return (int) $this->stored(Area::class)->where('public_id', $publicId)->value('id');
    }
}
