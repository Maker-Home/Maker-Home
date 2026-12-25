<?php

declare(strict_types=1);

namespace Tests\Feature\SessionReviews;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Permissions\StartingRoles;
use Tests\Support\Database\CountsStatements;

/**
 * Who reaches session reviews: a review is read by its own person, its link and an admin who views every review,
 * answered by its person or the link alone, and every refused reach of another's review is answered as an id of none
 * (EVT-47, PRM-15, SEC-10).
 */
final class SessionReviewPermissionsTest extends SessionReviewsTestCase
{
    use CountsStatements;

    public function test_a_page_of_four_reviews_of_four_people_costs_the_statements_of_one_for_an_admin_who_reads_reviews_alone(): void
    {
        $session = $this->reviewedClass();
        $this->handedIn($session, 4);
        $this->deliver($session);
        $as = $this->signedIn([Permission::EventsSessionReviewView])[1];
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/sessionReviews?sessionId='.$session->public_id.'&limit='.$limit, headers: $as)->assertStatus(200);
        $page(1)()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page(1));

        $this->assertCount(4, array_unique(array_column(array_column((array) $page(4)()->json('items'), 'person'), 'id')), 'Four reviews, each of a person of their own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_a_review_is_read_by_its_person_and_an_admin_who_views_reviews_and_by_nobody_else(): void
    {
        $session = $this->reviewedClass();
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        ['came' => [$registration]] = $this->handedIn($session, 1);
        $this->deliver($session);
        $review = $this->reviewOf($registration);

        $this->read($review, $this->asPersonOf($registration))->assertStatus(200);
        $this->read($review, $this->reviewsAdmin())->assertStatus(200)->assertJsonPath('person.id', $this->stored(Person::class)->whereKey($registration->person_id)->sole()->public_id);
        $refused = [];
        foreach (['another member' => $this->signedIn(person: $this->member(null))[1], 'its class\'s instructor' => $this->signedIn(person: $instructor)[1], 'the events role without the permission' => $this->signedIn([Permission::EventsSessionView, Permission::MembersPersonView])[1]] as $who => $as) {
            $unknown = $this->read($this->unknownId()->value, $as);
            $response = $this->read($review, $as);
            $refused[$who] = [$response->getStatusCode(), $response->json('error.code')] === [$unknown->getStatusCode(), $unknown->json('error.code')] ? $response->getStatusCode() : 'told apart';
        }

        $this->assertSame(['another member' => 403, 'its class\'s instructor' => 403, 'the events role without the permission' => 403], $refused);
    }

    public function test_only_its_person_or_its_link_answers_a_review_and_only_its_person_withdraws_its_leave_to_quote(): void
    {
        $session = $this->reviewedClass();
        ['came' => [$registration]] = $this->handedIn($session, 1);
        $this->deliver($session);
        $review = $this->reviewOf($registration);
        $refused = [];
        $refused['another member'] = $this->submitReview($review, $this->signedIn(person: $this->member(null))[1])->getStatusCode();
        $refused['an admin who views reviews'] = $this->submitReview($review, $this->reviewsAdmin())->getStatusCode();
        $refused['the system admin'] = $this->submitReview($review, $this->holdingRole(StartingRoles::SYSTEM_ADMIN))->getStatusCode();
        $this->assertSame(['another member' => 403, 'an admin who views reviews' => 403, 'the system admin' => 403], $refused);
        $this->assertNull($this->reviewOf($registration)->answered_at);

        $as = $this->asPersonOf($registration);
        $this->submitReview($review, $as)->assertStatus(200);
        $this->withdrawQuote($this->reviewOf($registration), $this->reviewsAdmin())->assertStatus(403);
        $this->withdrawQuote($this->reviewOf($registration), $this->signedIn(person: $this->member(null))[1])->assertStatus(403);
        $this->assertTrue($this->reviewOf($registration)->quotable);
        $this->withdrawQuote($this->reviewOf($registration), $as)->assertStatus(200);
    }

    public function test_the_summary_is_read_by_the_programs_instructors_and_an_admin_and_by_no_other_instructor_or_member(): void
    {
        $session = $this->reviewedClass();
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        $elsewhere = $this->member(null);
        $this->teach($this->aClass(5), [$elsewhere]);
        $path = '/api/v1/programs/'.$this->programOf($session)->public_id.'/sessionReviewSummary';

        $this->callOperation('GET', $path, headers: $this->signedIn(person: $instructor)[1])->assertStatus(200);
        $this->callOperation('GET', $path, headers: $this->reviewsAdmin())->assertStatus(200);
        $this->callOperation('GET', $path, headers: $this->signedIn(person: $elsewhere)[1])->assertStatus(403)->assertJsonPath('error.permission', 'events.sessionReviewSummary.view');
        $this->callOperation('GET', $path, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(403);
        $this->callOperation('GET', $path)->assertStatus(401);
    }

    public function test_the_list_is_given_to_an_admin_who_views_reviews_alone_and_keeps_to_its_filters(): void
    {
        $session = $this->reviewedClass();
        ['came' => [$quoted, $other]] = $this->handedIn($session, 2);
        $this->deliver($session);
        $this->submitReview($this->reviewOf($quoted), $this->asPersonOf($quoted), true)->assertStatus(200);
        $path = '/api/v1/sessionReviews?sessionId='.$session->public_id;

        $this->callOperation('GET', $path, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(403)->assertJsonPath('error.permission', 'events.sessionReview.view');
        $all = $this->callOperation('GET', $path, headers: $this->reviewsAdmin())->assertStatus(200);
        $quotable = $this->callOperation('GET', $path.'&quotable=true', headers: $this->reviewsAdmin())->assertStatus(200);
        $open = $this->callOperation('GET', $path.'&state=open', headers: $this->reviewsAdmin())->assertStatus(200);

        $this->assertCount(2, (array) $all->json('items'));
        $this->assertSame([$this->reviewOf($quoted)->public_id], array_column((array) $quotable->json('items'), 'id'));
        $this->assertSame([$this->reviewOf($other)->public_id], array_column((array) $open->json('items'), 'id'));
        $all->assertJsonMissingPath('items.0.questions');
    }
}
