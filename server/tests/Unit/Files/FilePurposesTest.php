<?php

declare(strict_types=1);

namespace Tests\Unit\Files;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\StoredFileType;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Files\FileRefused;
use PHPUnit\Framework\TestCase;

/**
 * What files are kept for (docs/design.md SEC-17): a purpose is declared once by name, with at least one
 * type and one byte, is found by name and by the type of record its files belong to, and a refused file
 * is answered `fileRefused` with its reason.
 */
final class FilePurposesTest extends TestCase
{
    public function test_a_purpose_is_declared_once_and_found_by_name_and_by_its_owner(): void
    {
        $purposes = new FilePurposes;
        $photo = new FilePurpose('personPhoto', Person::class, [StoredFileType::Jpeg], 1000, false);
        $plan = new FilePurpose('planPicture', Plan::class, [StoredFileType::Png], 1000, false);
        $purposes->declare($photo);
        $purposes->declare($plan);

        $this->assertSame($photo, $purposes->get('personPhoto'));
        $this->assertSame([$photo], $purposes->ownedBy(Person::class));
        $this->assertTrue($photo->takes(StoredFileType::Jpeg));
        $this->assertFalse($photo->takes(StoredFileType::Png));
        $this->expectException(\LogicException::class);
        $purposes->declare(new FilePurpose('personPhoto', Person::class, [StoredFileType::Png], 1, true));
    }

    public function test_an_undeclared_purpose_is_a_mistake_in_the_code(): void
    {
        $this->expectException(\LogicException::class);
        new FilePurposes()->get('nobodyDeclaredThis');
    }

    public function test_a_purpose_needs_a_plain_name_a_type_and_a_byte(): void
    {
        foreach ([['Not plain', [StoredFileType::Png], 1], ['noTypes', [], 1], ['noBytes', [StoredFileType::Png], 0]] as [$key, $types, $bytes]) {
            try {
                new FilePurpose($key, Person::class, $types, $bytes, false);
                $this->fail("The purpose {$key} was taken.");
            } catch (\InvalidArgumentException $refused) {
                $this->assertNotSame('', $refused->getMessage());
            }
        }
    }

    public function test_a_refused_file_is_answered_as_file_refused(): void
    {
        $purpose = new FilePurpose('personPhoto', Person::class, [StoredFileType::Jpeg, StoredFileType::Png], 2 << 20, false);

        $refusal = FileRefused::tooLarge($purpose)->refusal();

        $this->assertSame(RefusalCode::FileRefused, $refusal->code);
        $this->assertSame('That file is larger than taken here: at most 2 MB.', $refusal->message);
        $this->assertStringContainsString('tooLarge', $refusal->devMessage);
        $this->assertSame('That file is not of a type taken here, whatever its name says. Send one of: jpg, png.', FileRefused::typeNotTaken($purpose)->message);
    }
}
