<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The kit's one photo field (resources/views/components/photo-field.blade.php, docs/design.md MEM-13):
 * the file field a form sends, and under it the part that takes a picture with the device's camera, drawn
 * hidden for public/assets/camera.js to show, which names the field it fills and sends nothing itself.
 */
final class KitPhotoFieldTest extends TestCase
{
    public function test_the_field_is_the_one_a_form_sends_and_the_camera_part_under_it_fills_it(): void
    {
        $html = (string) $this->blade('<x-photo-field id="samplePhoto" name="photo" label="Orientation photo" testid="sampleCamera" camera="environment" required />');

        $this->assertStringContainsString('<label class="form-label required" for="samplePhoto">Orientation photo</label>', $html);
        $this->assertMatchesRegularExpression('#<input type="file" class="form-control" id="samplePhoto" name="photo"\s+accept="image/png,image/jpeg,image/gif,image/webp" aria-describedby="samplePhoto-hint"\s+required\s+data-mh-picture data-mh-picture-bytes="10000000" data-mh-picture-side="8192">#', $html, 'The field is a picture field, with the limits of a person\'s photo.');
        $this->assertSame(1, preg_match_all('#<input type="file"[^>]* name="#', $html), 'The camera\'s own field has no name, so the form sends one file.');
        $this->assertSame(1, preg_match('#<div class="mt-3" data-mh-camera="samplePhoto" data-testid="sampleCamera" hidden>(.*)</div>#s', $html, $found), 'The camera\'s part is drawn hidden and names the field it fills.');
        $camera = $found[1] ?? '';
        $this->assertStringContainsString('accept="image/*" capture="environment"', $camera);
        $this->assertSeeInOrderIn($camera, ['>Take a picture</button>', '<video ', '>Capture</button>', '>Cancel</button>', '<canvas ', '>Retake</button>', 'data-mh-camera-status']);
        $this->assertDoesNotMatchRegularExpression('# style=|<script|<style|Remove#', $html);
    }

    public function test_a_refusal_of_the_field_is_drawn_under_it(): void
    {
        $html = (string) $this->blade('<x-photo-field id="samplePhoto" name="photo" label="Picture" testid="sampleCamera" error="Choose a photo, or take one." />');

        $this->assertStringContainsString('<label class="form-label" for="samplePhoto">Picture</label>', $html);
        $this->assertStringContainsString('class="form-control is-invalid" id="samplePhoto"', $html);
        $this->assertStringContainsString('aria-describedby="samplePhoto-hint samplePhoto-error"', $html);
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertStringContainsString('<div class="invalid-feedback" id="samplePhoto-error">Choose a photo, or take one.</div>', $html);
        $this->assertStringContainsString('capture="user"', $html);
        $this->assertStringNotContainsString(' required', $html);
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
