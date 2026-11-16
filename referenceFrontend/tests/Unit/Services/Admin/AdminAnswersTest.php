<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\Services\Admin\AdminAnswers;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;

final class AdminAnswersTest extends TestCase
{
    public function test_a_refused_page_is_answered_with_the_one_status_that_fits_its_code_on_every_screen(): void
    {
        $statuses = [];
        foreach (['malformed', 'noCredential', 'permissionMissing', 'scopeExcludes', 'secondFactorNeeded', 'reauthenticationNeeded', 'addressBlocked', 'notFound', 'overLimit', 'unavailable', 'unexpected', 'roleStillHeld', 'aCodeANewerServerSends'] as $code) {
            $statuses[$code] = AdminAnswers::statusOf(new ShownRefusal($code, 'Refused.'));
        }

        $this->assertSame([
            'malformed' => 400, 'noCredential' => 401, 'permissionMissing' => 403, 'scopeExcludes' => 403, 'secondFactorNeeded' => 403,
            'reauthenticationNeeded' => 403, 'addressBlocked' => 403, 'notFound' => 404, 'overLimit' => 429,
            'unavailable' => 503, 'unexpected' => 502, 'roleStillHeld' => 422, 'aCodeANewerServerSends' => 422,
        ], $statuses);
    }
}
