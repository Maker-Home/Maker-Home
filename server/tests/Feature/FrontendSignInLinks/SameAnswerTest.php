<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Contracts\People\SuspensionRepository;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * No telling who is on file (docs/design.md SEC-16): a link asked for an address on file, for one nobody
 * has and for a suspended person's is answered alike, after the same work, a job pushed for each; only the
 * worker tells them apart, and only the address on file is sent one. A link that does not work is answered
 * alike whatever the reason.
 */
final class SameAnswerTest extends FrontendSignInLinksTestCase
{
    public function test_a_link_asked_for_an_address_on_file_one_nobody_has_and_a_suspended_persons_is_answered_alike(): void
    {
        $person = $this->people->withSignIn();
        $suspended = $this->people->withSignIn();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($suspended, 'Sample suspension.', ActedBy::person($this->people->person(50))));
        $addresses = [$this->addressOf($person), 'nobody-'.bin2hex(random_bytes(4)).'@example.org', $this->addressOf($suspended)];

        $responses = [];
        foreach ($addresses as $address) {
            $responses[] = $this->shapeOf($this->pass('linkRequests', ['address' => $address, 'type' => 'passwordReset']));
            $this->assertSame(1, $this->workQueue(), 'One job for each ask, on file or not.');
        }

        $this->assertSame($responses[0], $responses[1]);
        $this->assertSame($responses[0], $responses[2]);
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::RESET_LINK, $addresses[0]));
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::RESET_LINK, $addresses[1]));
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::RESET_LINK, $addresses[2]));
    }

    /**
     * What an answer says, but for the values that are each call's own: its status, its body and the
     * names of its headers.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return array{status: int, body: string, headers: list<string>}
     */
    private function shapeOf(TestResponse $response): array
    {
        $headers = array_keys($response->headers->all());
        sort($headers);

        return ['status' => $response->getStatusCode(), 'body' => (string) $response->getContent(), 'headers' => $headers];
    }
}
