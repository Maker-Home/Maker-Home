<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\Services\Admin\AdminResponses;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;

/**
 * A refused page is answered with the one status that fits its code, on every screen.
 */
final class AdminResponsesTest extends TestCase
{
    public function test_a_refused_page_is_answered_with_the_one_status_that_fits_its_code_on_every_screen(): void
    {
        $statuses = [];
        foreach (['invalidArgument', 'noCredential', 'permissionMissing', 'scopeExcludes', 'secondFactorNeeded', 'reauthenticationNeeded', 'addressBlocked', 'notFound', 'overLimit', 'unavailable', 'unexpected', 'roleStillHeld', 'aCodeANewerServerSends'] as $code) {
            $statuses[$code] = AdminResponses::statusOf(new ShownRefusal($code, 'Refused.'));
        }

        $this->assertSame([
            'invalidArgument' => 400, 'noCredential' => 401, 'permissionMissing' => 403, 'scopeExcludes' => 403, 'secondFactorNeeded' => 403,
            'reauthenticationNeeded' => 403, 'addressBlocked' => 403, 'notFound' => 404, 'overLimit' => 429,
            'unavailable' => 503, 'unexpected' => 502, 'roleStillHeld' => 422, 'aCodeANewerServerSends' => 422,
        ], $statuses);
    }
}
