<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The scripts that send forms read a form's method and its address from its attributes
 * (public/assets/modal.js, sendOnce.js, parts.js): a field named `method` or `action`, such as how a
 * payment was made, hides the form's own property, and a POST form so read would be taken for a GET and
 * go as a whole page, unsent once and out of the modal.
 */
final class FormAttributesReadTest extends TestCase
{
    /** @var list<string> The scripts that send forms. */
    private const array SCRIPTS = ['modal.js', 'sendOnce.js', 'parts.js'];

    public function test_the_scripts_that_send_forms_read_the_method_and_the_address_from_the_attributes(): void
    {
        foreach (self::SCRIPTS as $script) {
            $source = (string) file_get_contents(public_path('assets/'.$script));

            $this->assertDoesNotMatchRegularExpression('/\bform\.(method|action)\b(?!\s*=[^=])/', $source, $script.' reads a form\'s method or address by its property, which a field of that name hides.');
            $this->assertStringContainsString("form.getAttribute('method')", $source, $script);
        }
    }
}
