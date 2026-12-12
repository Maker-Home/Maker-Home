<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PictureField;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Tests\TestCase;

/**
 * The kit's one picture field (<x-field type="file" :picture=...>, docs/design.md MEM-13): the file field a
 * form sends, and under it Take a picture, drawn hidden for public/assets/camera.js to show where the browser
 * has a camera, which names the field it fills, opens the camera the field names and sends nothing itself;
 * and, with `most`, the same field taking several pictures in the kit's list of rows.
 */
final class KitPictureFieldTest extends TestCase
{
    public function test_the_field_is_the_one_a_form_sends_and_take_a_picture_under_it_fills_it(): void
    {
        $html = (string) $this->blade('<x-field id="samplePhoto" field="photo" label="Private photo" type="file" :picture="$picture" camera="environment" testid="samplePhoto" required />', ['picture' => PictureField::PersonPhoto]);

        $this->assertStringContainsString('<label class="form-label required" for="samplePhoto">Private photo</label>', $html);
        $this->assertMatchesRegularExpression('#<input type="file" class="form-control" id="samplePhoto" name="photo"\s+accept="image/png,image/jpeg,image/gif,image/webp" data-mh-picture data-mh-picture-bytes="10000000" data-mh-picture-side="8192" data-testid="samplePhoto" required>#', $html, 'The field is a picture field, with the limits of a person\'s photo.');
        $this->assertSame(1, preg_match_all('#<input type="file"[^>]* name="#', $html), 'The camera\'s own field has no name, so the form sends one file.');
        $this->assertSame(1, preg_match('#<div class="mt-2" data-mh-camera="samplePhoto"\s+data-testid="samplePhotoCamera"\s+hidden>(.*)</div>#s', $html, $found), 'Take a picture is drawn hidden, names the field it fills, and is named after the field for the tests.');
        $camera = $found[1] ?? '';
        $this->assertStringContainsString('accept="image/*" capture="environment"', $camera, 'The camera given is the one it opens.');
        $this->assertSeeInOrderIn($camera, ['>Take a picture</button>', '<video ', '>Capture</button>', '>Cancel</button>', '<canvas ', '>Retake</button>', 'data-mh-camera-status']);
        $this->assertDoesNotMatchRegularExpression('# style=|<script|<style|Remove#', $html);
    }

    public function test_without_a_camera_given_it_opens_the_one_its_picture_is_taken_with(): void
    {
        $photo = (string) $this->blade('<x-field id="samplePhoto" field="photo" label="Picture" type="file" :picture="$picture" camera-testid="ownCamera" />', ['picture' => PictureField::PersonPhoto]);
        $receipt = (string) $this->blade('<x-field id="sampleReceipt" field="receipt" label="Receipt" type="file" :picture="$picture" />', ['picture' => PictureField::ReimbursementReceipt]);

        $this->assertStringContainsString('capture="user"', $photo, 'A person\'s photo opens the camera on the screen\'s side.');
        $this->assertMatchesRegularExpression('#data-mh-camera="samplePhoto"\s+data-testid="ownCamera"#', $photo);
        $this->assertStringContainsString('capture="environment"', $receipt, 'A receipt opens the camera on the back.');
        $this->assertMatchesRegularExpression('#<div class="mt-2" data-mh-camera="sampleReceipt"\s+hidden>#', $receipt, 'With no testid, Take a picture is drawn unnamed.');
    }

    public function test_a_refusal_is_drawn_under_the_field_and_a_disabled_one_offers_no_camera(): void
    {
        $html = (string) $this->blade('<x-field id="samplePhoto" field="photo" label="Picture" type="file" :picture="$picture" error="Choose a photo, or take one." />', ['picture' => PictureField::PersonPhoto]);
        $off = (string) $this->blade('<x-field id="samplePhoto" field="photo" label="Picture" type="file" :picture="$picture" no-permission />', ['picture' => PictureField::PersonPhoto]);
        $plain = (string) $this->blade('<x-field id="sampleFile" field="file" label="File" type="file" />');

        $this->assertStringContainsString('class="form-control is-invalid" id="samplePhoto"', $html);
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertStringContainsString('<div class="invalid-feedback" id="samplePhoto-error">Choose a photo, or take one.</div>', $html);
        $this->assertStringNotContainsString(' required', $html);
        $this->assertStringNotContainsString('data-mh-camera', $off, 'A field the person may not change offers no camera.');
        $this->assertStringNotContainsString('data-mh-camera', $plain, 'A file field that is no picture field offers no camera.');
    }

    public function test_a_field_of_several_pictures_draws_one_row_to_start_and_adds_up_to_its_most(): void
    {
        $html = (string) $this->blade('<x-field form="ask" :faults="$faults" field="receipts" label="Receipt" type="file" :picture="$picture" :most="3" required hint="One for each page." testid="receipts" />', ['faults' => new FormFaults, 'picture' => PictureField::ReimbursementReceipt]);

        $this->assertMatchesRegularExpression('#<fieldset class="mb-3"\s+data-testid="receipts"\s*>\s*<legend class="form-label required">Receipt</legend>\s*<div class="form-hint mb-2" id="ask-receipts-hint">One for each page.</div>#', $html);
        $rows = substr($html, 0, (int) strpos($html, '<template'));
        $this->assertSame(1, preg_match_all('#data-mh-repeater-row(?!s)#', $rows), 'One row to start.');
        $this->assertStringContainsString('<input type="hidden" name="receipts[0][row]" value="1">', $rows);
        $this->assertMatchesRegularExpression('#<input type="file" class="form-control" id="ask-receipts-0" name="receipts\[0\]\[picture\]"\s+accept="image/png,image/jpeg,image/gif,image/webp" data-mh-picture[^>]* data-testid="receiptsPicture" required aria-describedby="ask-receipts-hint">#', $rows, 'The first row is the required picture field.');
        $this->assertStringContainsString('data-mh-camera="ask-receipts-0"', $rows, 'Each row offers Take a picture.');
        $this->assertStringContainsString('name="receipts[__place__][picture]"', $html, 'The row a press adds is drawn from the template.');
        $this->assertStringContainsString('data-mh-camera="ask-receipts-__place__"', $html);
        $this->assertDoesNotMatchRegularExpression('#name="receipts\[__place__\]\[picture\]"[^>]* required#', $html, 'A row added is not required.');
        $this->assertStringContainsString('data-mh-repeater-most="3"', $html);
        $this->assertStringContainsString('+ Add a picture</button>', $html);
        $this->assertStringContainsString('>Up to 3 pictures.</p>', $html);
    }

    public function test_a_field_of_several_pictures_drawn_again_keeps_its_rows_and_puts_a_fault_beside_its_row(): void
    {
        $session = new Store('sample', new ArraySessionHandler(10));
        $session->put('_old_input', ['receipts' => [0 => ['row' => '1'], 2 => ['row' => '1']]]);
        $this->app->make('request')->setLaravelSession($session);
        $faults = new FormFaults('ask', new ShownRefusal('invalidArgument', 'Not sent.', ['receipts.2.picture' => 'That file is not a picture.']));

        $html = (string) $this->blade('<x-field form="ask" :faults="$faults" field="receipts" label="Receipt" type="file" :picture="$picture" :most="3" />', ['faults' => $faults, 'picture' => PictureField::ReimbursementReceipt]);
        $rows = substr($html, 0, (int) strpos($html, '<template'));

        $this->assertSame(2, preg_match_all('#data-mh-repeater-row(?!s)#', $rows), 'The rows sent are drawn again.');
        $this->assertStringContainsString('id="ask-receipts-2-error">That file is not a picture.</div>', $rows);
        $this->assertStringNotContainsString('ask-receipts-0-error', $rows);
    }

    /**
     * Fail unless each piece is in the markup, in the order given.
     *
     * @param  string  $html  The markup.
     * @param  list<string>  $pieces  What it must hold, in order.
     */
    private function assertSeeInOrderIn(string $html, array $pieces): void
    {
        $from = 0;
        foreach ($pieces as $piece) {
            $at = strpos($html, $piece, $from);
            $this->assertNotFalse($at, 'The markup holds '.$piece.' after what came before it.');
            $from = $at + strlen($piece);
        }
    }
}
