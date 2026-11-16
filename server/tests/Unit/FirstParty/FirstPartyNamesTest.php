<?php

declare(strict_types=1);

namespace Tests\Unit\FirstParty;

use App\Http\Middleware\FirstPartyOnly;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Services\SecondFactorPages\StepFlows;
use App\Services\SignInPages\Reauthenticating;
use App\Services\SignInPages\SignIns;
use App\Support\Api\ApiRouteFiles;
use App\Support\Api\OperationDeclarations;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\SecondFactor\PasskeyAddress;
use App\Support\SignInPages\LinkPresses;
use PHPUnit\Framework\TestCase;

/**
 * The names by which the parts of signing in on a first-party frontend meet (docs/design.md API-13,
 * API-17): each part that reads a request attribute the first-party step writes reads it by the name the
 * step writes it under, the declarations name the step's two middleware by their classes, and the
 * application loads the route files by the declarations' one rule. Each part names these as text of its
 * own, so a name changed on one side alone is found here.
 */
final class FirstPartyNamesTest extends TestCase
{
    public function test_each_reader_of_the_steps_attributes_reads_the_name_the_step_writes(): void
    {
        $this->assertSame('mh.firstPartyOrigin', FirstPartyCall::ORIGIN_ATTRIBUTE);
        $this->assertSame(FirstPartyCall::ORIGIN_ATTRIBUTE, PasskeyAddress::FIRST_PARTY_ORIGIN, 'The passkey check reads the frontend\'s address.');
        $this->assertSame(FirstPartyCall::ORIGIN_ATTRIBUTE, Reauthenticating::FIRST_PARTY_ORIGIN, 'The flows of confirming read the frontend\'s address.');
        $this->assertSame('mh.callerDevice', FirstPartyCall::DEVICE_ATTRIBUTE);
        $this->assertSame(FirstPartyCall::DEVICE_ATTRIBUTE, SignIns::CALLER_DEVICE, 'The sign-ins read the device.');
        $this->assertSame('mh.pressedAs', FirstPartyCall::PRESSED_AS_ATTRIBUTE);
        $this->assertSame(FirstPartyCall::PRESSED_AS_ATTRIBUTE, LinkPresses::PRESSED_AS, 'A link\'s press reads the fingerprint.');
        $this->assertSame(FirstPartyCall::PRESSED_AS_ATTRIBUTE, StepFlows::PRESSED_AS, 'The step\'s press reads the fingerprint.');
    }

    public function test_the_declarations_name_the_steps_middleware_by_their_classes(): void
    {
        $this->assertSame(FirstPartyOnly::class, OperationDeclarations::FIRST_PARTY_ONLY);
        $this->assertSame(KeepsOwnTransactions::class, OperationDeclarations::KEEPS_OWN_TRANSACTIONS);
    }

    public function test_the_application_loads_the_route_files_by_the_declarations_rule(): void
    {
        foreach (['/routes/api/frontendSignIn.php', '/routes/api/people.php', '/routes/frontend/api/people.php'] as $file) {
            $this->assertSame(OperationDeclarations::routeFileMiddleware($file), ApiRouteFiles::middlewareOf($file), $file);
        }
    }
}
