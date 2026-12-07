<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin's home draws every control a person lacks the permission for, disabled, and leaves none out
 * (docs/codingStandards.md, Pages): the page drawn for a person who holds every permission and for one who
 * holds none, since the home asks none, names the same controls.
 */
final class HomeControlsTest extends AdminScreenTestCase
{
    public function test_the_home_leaves_out_no_control_for_want_of_a_permission(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin', [], function (): void {
            $this->api->fallback('GET', '/api/v1/taskLists', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/metrics', 200, A::list([]));
        });
    }
}
