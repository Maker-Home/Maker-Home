<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The Back to the top button the page shell draws at the right edge of every page: drawn hidden, a link
 * to the top named for a screen reader, with its script loaded, on a page of the admin's area, of the
 * member's area and of the public pages alike.
 */
final class UpButtonTest extends AdminScreenTestCase
{
    public function test_a_page_of_each_area_draws_the_up_button_hidden_with_its_name_and_its_script(): void
    {
        $pages = ['/' => 'public', '/admin/courses' => 'admin', '/portal/search' => 'member'];
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));

        foreach ($pages as $address => $area) {
            if ($area === 'admin') {
                $this->signInHolding(['events.course.view']);
            }
            $html = (string) $this->get($address)->assertOk()->getContent();

            $this->assertStringContainsString('mh-area-'.$area, $html, $address.' is drawn in its area.');
            $this->assertMatchesRegularExpression('#<a class="btn btn-outline-primary mh-up" href="\#" title="Back to the top" data-mh-up hidden data-testid="upButton"><svg[^>]*>.*?</svg>\s*<span class="visually-hidden"> Back to the top</span></a>#s', $html, $address.' draws the button.');
            $this->assertMatchesRegularExpression('#<script src="/assets/upButton\.js\?v=\d+" defer></script>#', $html, $address.' loads its script.');
        }
    }
}
