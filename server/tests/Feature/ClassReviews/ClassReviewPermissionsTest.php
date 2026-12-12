<?php

declare(strict_types=1);

namespace Tests\Feature\ClassReviews;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Permissions\StartingRoles;

/**
 * Who reaches class reviews (docs/design.md EVT-47, PRM-15, SEC-10): a review is read by its own person, the
 * link its notice carries and an admin who views every review; it is answered by its person or the link
 * alone, and its permission to quote withdrawn by its person alone; an instructor reads no review, and the summary
 * of their own course alone; and every refused reach of another's review is answered as an id of none.
 */
final class ClassReviewPermissionsTest extends ClassReviewsTestCase
{
    public function test_a_review_is_read_by_its_person_and_an_admin_who_views_reviews_and_by_nobody_else(): void
    {
        $class = $this->reviewedClass();
        $instructor = $this->member(null);
        $this->teach($class, [$instructor]);
        ['came' => [$registration]] = $this->handedIn($class, 1);
        $this->deliver($class);
        $review = $this->reviewOf($registration);

        $this->read($review, $this->asPersonOf($registration))->assertStatus(200);
        $this->read($review, $this->reviewsAdmin())->assertStatus(200)->assertJsonPath('person.id', $this->stored(Person::class)->whereKey($registration->person_id)->sole()->public_id);
        $refused = [];
        foreach (['another member' => $this->signedIn(person: $this->member(null))[1], 'its class\'s instructor' => $this->signedIn(person: $instructor)[1], 'the events role without the permission' => $this->signedIn([Permission::EventsEventView, Permission::MembersPersonView])[1]] as $who => $as) {
            $unknown = $this->read($this->unknownId()->value, $as);
            $response = $this->read($review, $as);
            $refused[$who] = [$response->getStatusCode(), $response->json('error.code')] === [$unknown->getStatusCode(), $unknown->json('error.code')] ? $response->getStatusCode() : 'told apart';
        }

        $this->assertSame(['another member' => 403, 'its class\'s instructor' => 403, 'the events role without the permission' => 403], $refused);
    }

    public function test_only_its_person_or_its_link_answers_a_review_and_only_its_person_withdraws_its_leave_to_quote(): void
    {
        $class = $this->reviewedClass();
        ['came' => [$registration]] = $this->handedIn($class, 1);
        $this->deliver($class);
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

    public function test_the_summary_is_read_by_the_courses_instructors_and_an_admin_and_by_no_other_instructor_or_member(): void
    {
        $class = $this->reviewedClass();
        $instructor = $this->member(null);
        $this->teach($class, [$instructor]);
        $elsewhere = $this->member(null);
        $this->teach($this->aClass(5), [$elsewhere]);
        $path = '/api/v1/courses/'.$this->courseOf($class)->public_id.'/classReviewSummary';

        $this->callOperation('GET', $path, headers: $this->signedIn(person: $instructor)[1])->assertStatus(200);
        $this->callOperation('GET', $path, headers: $this->reviewsAdmin())->assertStatus(200);
        $this->callOperation('GET', $path, headers: $this->signedIn(person: $elsewhere)[1])->assertStatus(403)->assertJsonPath('error.permission', 'events.classReviewSummary.view');
        $this->callOperation('GET', $path, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(403);
        $this->callOperation('GET', $path)->assertStatus(401);
    }

    public function test_the_list_is_given_to_an_admin_who_views_reviews_alone_and_keeps_to_its_filters(): void
    {
        $class = $this->reviewedClass();
        ['came' => [$quoted, $other]] = $this->handedIn($class, 2);
        $this->deliver($class);
        $this->submitReview($this->reviewOf($quoted), $this->asPersonOf($quoted), true)->assertStatus(200);
        $path = '/api/v1/classReviews?eventId='.$class->public_id;

        $this->callOperation('GET', $path, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(403)->assertJsonPath('error.permission', 'events.classReview.view');
        $all = $this->callOperation('GET', $path, headers: $this->reviewsAdmin())->assertStatus(200);
        $quotable = $this->callOperation('GET', $path.'&quotable=true', headers: $this->reviewsAdmin())->assertStatus(200);
        $open = $this->callOperation('GET', $path.'&state=open', headers: $this->reviewsAdmin())->assertStatus(200);

        $this->assertCount(2, (array) $all->json('items'));
        $this->assertSame([$this->reviewOf($quoted)->public_id], array_column((array) $quotable->json('items'), 'id'));
        $this->assertSame([$this->reviewOf($other)->public_id], array_column((array) $open->json('items'), 'id'));
        $all->assertJsonMissingPath('items.0.questions');
    }
}
