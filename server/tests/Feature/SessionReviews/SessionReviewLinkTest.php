<?php

declare(strict_types=1);

namespace Tests\Feature\SessionReviews;

use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\SessionReviews\SessionReview;
use App\Models\SignIn\SinglePurposeLink;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\SessionReviews\SessionReviewSettings;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * The single-purpose link that answers one session review (docs/design.md EVT-47, SEC-32): it reads that one
 * review and answers it once, which spends it; it reaches nothing else of its person and no other review;
 * and it stops when the review closes.
 */
final class SessionReviewLinkTest extends SessionReviewsTestCase
{
    public function test_the_asks_link_reads_its_review_and_answers_it_once_which_spends_it(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $session = $this->reviewedClass();
        ['came' => [$registration]] = $this->handedIn($session, 1);
        $this->deliver($session);
        $this->sendSteps();
        $review = $this->reviewOf($registration);
        $secret = $this->secretIn($this->asksOf($review)[0]);
        $token = $this->exchanged($secret);

        $this->read($review, $token)->assertStatus(200)->assertJsonPath('id', $review->public_id)->assertJsonPath('state', 'open')->assertJsonPath('questions.0.key', 'overall');
        $this->callOperation('GET', '/api/v1/people/'.$this->stored(Person::class)->whereKey($registration->person_id)->sole()->public_id, headers: $token)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $token)->assertStatus(403);

        $this->submitReview($review, $token)->assertStatus(200)->assertJsonPath('state', 'answered');
        $this->read($review, $token)->assertStatus(401);
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401);
        $this->assertNotNull($this->reviewOf($registration)->answered_at);

        $link = (new SinglePurposeLink)->newQuery()->where('fingerprint', SinglePurposeLinkService::fingerprint($secret))->sole();
        $this->assertSame([SinglePurposeLinkType::SessionReview, $registration->person_id, $review->public_id], [$link->type, $link->person_id, $link->subject]);
        $this->assertStringNotContainsString($secret, (string) json_encode($log->entries(), JSON_PARTIAL_OUTPUT_ON_ERROR), 'No log line holds the secret.');
        $this->assertFalse(TableText::anyHolds(['single_purpose_links', 'sign_in_sessions', 'audit_entries', 'audit_sensitive_values', 'jobs', 'hook_outbox', 'idempotency_keys'], $secret), 'No table holds the secret.');
    }

    public function test_a_link_answers_no_other_review_and_stops_when_its_review_closes(): void
    {
        $session = $this->reviewedClass();
        ['came' => [$mine, $other]] = $this->handedIn($session, 2);
        $this->deliver($session);
        $secret = $this->issued($this->reviewOf($mine));
        $token = $this->exchanged($secret);

        $this->read($this->reviewOf($other), $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->submitReview($this->reviewOf($other), $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdrawQuote($this->reviewOf($mine), $token)->assertStatus(403);
        $this->assertNull($this->reviewOf($other)->answered_at);

        $this->travel(SessionReviewSettings::DEFAULT_OPEN_DAYS)->days();
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401);
        $this->submitReview($this->reviewOf($mine), $token)->assertStatus(401);
        $this->assertFalse($this->stored(SessionReview::class)->where('session_id', $session->id)->whereNotNull('answered_at')->exists());
    }
}
