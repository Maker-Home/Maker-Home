<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Enums\Catalogue\Level;
use App\Models\Files\StoredFile;
use App\Services\IdentityChecks\IdentityDocumentImages;
use App\Support\Files\FilesSettings;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\IdentityChecks\ConcurrentIdentityImageWrite;
use Tests\Support\Pricing\ReleasesProcessesTogether;

/**
 * Two images of one identity check sent together (docs/design.md SEC-35, MEM-18): each runs in a process of
 * its own, released together from a gate, so they truly meet. The check's row is locked while an image is
 * kept, so the two are kept one after the other, the second in the place of the first, and the check is
 * left with one image, which is one of the two, and no file that its record does not name.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class IdentityCheckImageRacesTest extends IdentityChecksTestCase
{
    use ReleasesProcessesTogether;

    public function test_two_images_set_for_one_check_together_leave_it_one(): void
    {
        $this->keepImages();
        $check = $this->checkOf($this->person(), $this->staff(Level::Edit));
        $marks = ['firstMark'.bin2hex(random_bytes(6)), 'secondMark'.bin2hex(random_bytes(6))];
        $gate = 'test.gate:identityImage-'.bin2hex(random_bytes(4));
        $storage = $this->settings->text(FilesSettings::PLUGIN);

        $answers = $this->runTogether($gate, array_map(fn (string $mark): string => ConcurrentIdentityImageWrite::command($check->public_id, $mark, $gate, $this->pluginRoot, $storage), $marks));

        $this->assertSame(['kept', 'kept'], $answers);
        $kept = $this->stored(StoredFile::class)->where('purpose', IdentityDocumentImages::PURPOSE)->where('owner_id', $check->id);
        $this->assertSame(1, $kept->count(), 'The check is left with one image.');
        $this->assertContains($kept->sole()->size_bytes, [404 + strlen($marks[0]), 404 + strlen($marks[1])]);
    }
}
