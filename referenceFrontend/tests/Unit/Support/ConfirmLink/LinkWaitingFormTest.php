<?php

declare(strict_types=1);

namespace Tests\Unit\Support\ConfirmLink;

use App\Support\ConfirmLink\LinkWaitingForm;
use PHPUnit\Framework\TestCase;

/**
 * A kept form a link was sent for (App\Support\ConfirmLink\LinkWaitingForm): read back only when every
 * field is there, its method is one a form is sent with, and its address is a path on the frontend.
 */
final class LinkWaitingFormTest extends TestCase
{
    public function test_a_form_is_read_back_as_it_was_kept(): void
    {
        $form = new LinkWaitingForm('proofOne', 'aState', 'PATCH', '/portal/profile', 'personOne');

        $this->assertEquals($form, LinkWaitingForm::fromStored($form->toArray()));
        $this->assertFalse($form->isPage());
        $this->assertTrue(new LinkWaitingForm('proofOne', 'aState', 'GET', '/admin/keys', 'personOne')->isPage());
    }

    public function test_a_form_with_a_field_missing_or_empty_is_none(): void
    {
        $whole = new LinkWaitingForm('proofOne', 'aState', 'POST', '/portal/profile', 'personOne')->toArray();

        foreach (array_keys($whole) as $field) {
            $this->assertNull(LinkWaitingForm::fromStored(array_diff_key($whole, [$field => true])), $field.' missing');
            $this->assertNull(LinkWaitingForm::fromStored([$field => ''] + $whole), $field.' empty');
        }
    }

    public function test_a_form_whose_address_leads_off_the_frontend_or_whose_method_is_not_a_forms_is_none(): void
    {
        $whole = new LinkWaitingForm('proofOne', 'aState', 'POST', '/portal/profile', 'personOne')->toArray();

        foreach (['//elsewhere.example.org/form', 'https://elsewhere.example.org/form', '/\\elsewhere', "/form\r\nLocation: x"] as $path) {
            $this->assertNull(LinkWaitingForm::fromStored(['path' => $path] + $whole), $path);
        }
        foreach (['TRACE', 'post', 'OPTIONS'] as $method) {
            $this->assertNull(LinkWaitingForm::fromStored(['method' => $method] + $whole), $method);
        }
    }
}
