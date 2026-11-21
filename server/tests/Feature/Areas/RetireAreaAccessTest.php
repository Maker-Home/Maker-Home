<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Http\Requests\Areas\SetAreaRequirementsRequest;
use App\Models\Badges\BadgeEnrollment;
use App\Services\Badges\BadgeEnrollments;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCheckFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Certifications\CertificationsTestCase;
use Tests\Support\Badges\PhoneKey;

/**
 * Who is let in once an area is retired with what is inside it moved (docs/design.md ACC-29, ACC-2 step
 * 7, CERT-2, HW-5): the one decider is asked as before, and a reader at an area inside, or at a tool, that
 * moved now asks what the area that took it requires, and no longer what the retired area required.
 */
final class RetireAreaAccessTest extends CertificationsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(BadgeEnrollments::class);
    }

    /**
     * Call an operation, forgetting this test's form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(SetAreaRequirementsRequest::class);

        return $response;
    }

    public function test_a_reader_inside_that_moved_asks_what_the_area_that_took_it_requires_and_no_longer_the_retired_ones(): void
    {
        $admin = $this->keeper();
        $shop = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);
        $tool = $this->tool($admin['headers'], $shop);
        $target = $this->area($admin['headers']);
        $atRoom = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $atRoom['id'], 'area', $room)->assertStatus(200);
        $atTool = $this->reader($admin['headers']);
        $this->locate($admin['headers'], $atTool['id'], 'tool', $tool)->assertStatus(200);
        $shopOrientation = $this->certification($admin['headers'], ['name' => 'Shop walk-through']);
        $targetOrientation = $this->certification($admin['headers'], ['name' => 'Annex walk-through']);
        $this->requireOnArea($admin['headers'], $shop, $shopOrientation);
        $this->requireOnArea($admin['headers'], $target, $targetOrientation);
        $member = $this->app->make(AccessCheckFixture::class)->inGoodStanding();
        $phone = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($member, $phone->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $scan = function (string $key) use ($phone, $member, $enrollment): TestResponse {
            $this->travel(20)->seconds();

            $answer = $this->callOperation('POST', '/api/v1/access/check', ['credential' => $phone->code($member->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1), 'action' => 'start'], $this->withKey($key))->assertStatus(200);
            // A check allowed at a tool opens a session, which its reader ends at once, so each scan here is decided afresh.
            if ($answer->json('sessionId') !== '') {
                $this->callOperationFromRead('PUT', '/api/v1/toolSessions/'.$answer->json('sessionId').'/end', [], $this->withKey($key))->assertStatus(204);
            }

            return $answer;
        };
        $shopHolding = (string) $this->grant($admin['headers'], $member, $shopOrientation)->assertStatus(200)->json('id');
        foreach ([$atRoom, $atTool] as $reader) {
            $this->assertTrue($scan($reader['key'])->json('allowed'), 'The shop\'s holder comes in before it is retired.');
        }

        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$shop.'?moveTo='.$target, headers: $admin['headers'])->assertStatus(200);
        foreach ([$atRoom, $atTool] as $reader) {
            $refused = $scan($reader['key']);
            $this->assertSame([false, 'certificationMissing', 'Annex walk-through'], [$refused->json('allowed'), $refused->json('reason'), $refused->json('line2')], 'What the area that took it requires now counts.');
        }
        $this->grant($admin['headers'], $member, $targetOrientation)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/certificationHoldings/'.$shopHolding.'/revocation', ['reason' => 'Granted to try the door.'], $admin['headers'])->assertStatus(200);
        foreach ([$atRoom, $atTool] as $reader) {
            $this->assertTrue($scan($reader['key'])->json('allowed'), 'What the retired area required no longer counts.');
        }
    }

    /**
     * Mark one certification as what an area requires to enter.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $areaId  The area.
     * @param  string  $certificationId  The certification.
     */
    private function requireOnArea(array $as, string $areaId, string $certificationId): void
    {
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$areaId.'/requirements', ['certifications' => [['certificationId' => $certificationId, 'required' => true]]], $as)->assertStatus(200);
    }
}
