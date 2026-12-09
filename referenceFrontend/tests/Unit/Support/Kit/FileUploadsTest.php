<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Kit;

use App\Support\Kit\FileUploads;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;

/**
 * The kit's one reader of a file a form sends (App\Support\Kit\FileUploads): its three answers, the words
 * for a file that did not arrive with the largest file read from PHP's own setting, and that it is the
 * only reader, since no controller reads an uploaded file by itself.
 */
final class FileUploadsTest extends TestCase
{
    /** The controllers that take a file, each through the reader. */
    private const array TAKE_A_FILE = [
        'Admin/Documents/AddDocumentFile.php',
        'Admin/Documents/PublishDocumentVersion.php',
        'Admin/Events/EventPictureInput.php',
        'Admin/Hardware/UploadHardwareRelease.php',
        'Admin/People/AttachScan.php',
        'Admin/People/PersonPhotoInput.php',
        'Admin/People/RecordPaperSignature.php',
        'Admin/Settings/SetOrganizationLogo.php',
        'Admin/Store/AddItemPicture.php',
        'Admin/Violations/AddViolationFile.php',
        'Admin/Violations/RecordViolation.php',
        'Feedback/SendFeedback.php',
        'Portal/ClassReviews/AddClassReviewPicture.php',
        'Portal/Onboarding/SetPrivatePhoto.php',
        'Portal/Profile/UpdateProfile.php',
        'Portal/Reimbursements/AskReimbursement.php',
        'Public/ClassReviews/AddClassReviewLinkPicture.php',
    ];

    public function test_a_file_that_arrived_whole_is_its_bytes_and_its_name(): void
    {
        $uploads = new FileUploads;
        $read = $uploads->read(UploadedFile::fake()->createWithContent('photo.png', 'picture bytes'), 'Choose one.');

        $this->assertSame('picture bytes', $read->bytes);
        $this->assertSame('photo.png', $read->name);
        $this->assertNull($read->fault);
        $this->assertTrue($read->chosen);
    }

    public function test_a_file_as_a_request_holds_it_is_read_whatever_its_class(): void
    {
        $kept = UploadedFile::fake()->createWithContent('photo.jpg', 'as a browser sent it');
        $asTheRequestHoldsIt = new \Symfony\Component\HttpFoundation\File\UploadedFile($kept->getPathname(), 'photo.jpg', 'image/jpeg', UPLOAD_ERR_OK, true);

        $read = (new FileUploads)->read($asTheRequestHoldsIt, 'Choose one.');

        $this->assertSame(['as a browser sent it', 'photo.jpg', null, true], [$read->bytes, $read->name, $read->fault, $read->chosen]);
    }

    public function test_nothing_chosen_is_the_forms_own_sentence(): void
    {
        $uploads = new FileUploads;
        $read = $uploads->read(null, 'Take a photo, or choose one.');

        $this->assertSame('Take a photo, or choose one.', $read->fault);
        $this->assertFalse($read->chosen);
        $this->assertSame('', $read->bytes);
    }

    public function test_a_file_chosen_that_did_not_arrive_whole_says_so_and_never_that_none_was_chosen(): void
    {
        $uploads = new FileUploads;
        $path = UploadedFile::fake()->createWithContent('photo.jpg', 'part of it')->getPathname();

        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_CANT_WRITE] as $error) {
            $read = $uploads->read(new UploadedFile($path, 'photo.jpg', 'image/jpeg', $error, true), 'Take a photo, or choose one.');

            $this->assertSame($uploads->notArrived(), $read->fault, 'Upload error '.$error.' is a file that did not arrive.');
            $this->assertTrue($read->chosen);
            $this->assertSame('', $read->bytes);
        }
    }

    public function test_the_words_for_a_file_that_did_not_arrive_give_the_largest_file_as_php_reads_it(): void
    {
        $uploads = new FileUploads;
        $setting = (string) ini_get('upload_max_filesize');
        $megabytes = intdiv(ini_parse_quantity($setting), 1_048_576);
        $this->assertSame(ini_parse_quantity($setting), $megabytes * 1_048_576, 'This test reads a setting given in whole megabytes, as PHP\'s default and the frontend\'s are.');

        $this->assertSame("That file didn't arrive. Files up to ".$megabytes.' MB can be sent; try again, or choose a smaller one.', $uploads->notArrived());
    }

    public function test_no_controller_reads_an_uploaded_file_by_itself(): void
    {
        $root = dirname(__DIR__, 4).'/app/Http/Controllers/';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $readers = [];
        foreach ($files as $file) {
            $code = (string) file_get_contents($file->getPathname());
            $this->assertStringNotContainsString('UploadedFile', $code, substr($file->getPathname(), strlen($root)).' reads an uploaded file by itself: read it with App\Support\Kit\FileUploads.');
            if (str_contains($code, '->files->get(')) {
                $this->assertStringContainsString('FileUploads $uploads', $code, substr($file->getPathname(), strlen($root)).' takes a file without the reader.');
                $readers[] = substr($file->getPathname(), strlen($root));
            }
        }
        sort($readers);

        $this->assertSame(self::TAKE_A_FILE, $readers);
    }
}
