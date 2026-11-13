<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\Services\Admin\AdminAnswers;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;

final class AdminAnswersTest extends TestCase
{
    public function test_a_refused_page_is_answered_with_the_status_that_fits_its_code(): void
    {
        $statuses = [];
        foreach (['noCredential', 'permissionMissing', 'secondFactorNeeded', 'notFound', 'overLimit', 'unavailable', 'unexpected', 'roleStillHeld', 'aCodeANewerServerSends'] as $code) {
            $statuses[$code] = AdminAnswers::statusOf(new ShownRefusal($code, 'Refused.'));
        }

        $this->assertSame([
            'noCredential' => 401, 'permissionMissing' => 403, 'secondFactorNeeded' => 403, 'notFound' => 404, 'overLimit' => 429,
            'unavailable' => 503, 'unexpected' => 502, 'roleStillHeld' => 422, 'aCodeANewerServerSends' => 422,
        ], $statuses);
    }
}
