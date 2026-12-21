<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The pull to refresh indicator the page shell draws above the top edge of every page: drawn hidden and
 * out of a screen reader's hearing, with its script loaded, on a page of the admin's area, of the
 * member's area and of the public pages alike.
 */
final class PullToRefreshTest extends AdminScreenTestCase
{
    public function test_a_page_of_each_area_draws_the_indicator_hidden_and_loads_its_script(): void
    {
        $pages = ['/' => 'public', '/admin/programs' => 'admin', '/portal/search' => 'member'];
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));

        foreach ($pages as $url => $area) {
            if ($area === 'admin') {
                $this->signInHolding(['events.program.view']);
            }
            $html = (string) $this->get($url)->assertOk()->getContent();

            $this->assertStringContainsString('mh-area-'.$area, $html, $url.' is drawn in its area.');
            $this->assertMatchesRegularExpression('#<div class="mh-refresh" data-mh-refresh hidden aria-hidden="true" data-testid="pullToRefresh"><svg[^>]*>.*?</svg>\s*</div>#s', $html, $url.' draws the indicator.');
            $this->assertMatchesRegularExpression('#<script src="/assets/refresh\.js\?v=\d+" defer></script>#', $html, $url.' loads its script.');
        }
    }
}
