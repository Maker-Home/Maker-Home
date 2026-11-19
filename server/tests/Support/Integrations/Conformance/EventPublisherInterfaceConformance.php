<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\EventListingMeeting;
use App\Contracts\Capabilities\EventListingRequest;
use App\Contracts\Capabilities\EventPublisherInterface;
use App\Contracts\Capabilities\PostedEventListing;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventRegistration;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `eventPublisherInterface` contract (docs/design.md INT-5, EVT-13): a
 * publisher's own test extends it, and the publisher is accepted when it passes. It posts a listing and
 * answers the place's id for it and its address there, a different id for each listing; it changes and
 * cancels a listing it posted; it posts a listing whose words hold what a place may read as markup or a
 * mention, and a run of repeats with each of its dates; and its own test answers without throwing.
 *
 * A publisher for a place that gives a program no way in, or whose account there does not allow it, says so
 * in one place ({@see postedByHand()}): every case then holds that each call refuses, with words for an
 * admin and a code other than `unavailable`, so the listing waits for a person to post it by hand and is
 * never asked again as if the place were down.
 */
abstract class EventPublisherInterfaceConformance extends TestCase
{
    use FactCases;

    /**
     * The plugin under test, for what it says of itself.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->publisher();
    }

    /**
     * A publisher to try, ready to post.
     */
    abstract protected function publisher(): EventPublisherInterface;

    /**
     * Whether the place takes listings only by hand, so every call of the publisher refuses. A subclass for
     * such a publisher answers true.
     */
    protected function postedByHand(): bool
    {
        return false;
    }

    /**
     * The time now, which the listings' meetings are set from. A publisher's test whose outside place
     * keeps its own clock gives that clock's time.
     */
    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable;
    }

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->publisher()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail), 'It says what it found, or why it could not test.');
    }

    public function test_a_post_answers_the_place_id_and_address_and_each_listing_has_its_own_id(): void
    {
        $publisher = $this->publisher();
        if ($this->postedByHand()) {
            $this->assertWaitsForAPerson($publisher->post($this->listing('conformance-first')));

            return;
        }

        $first = $publisher->post($this->listing('conformance-first'));
        $second = $publisher->post($this->listing('conformance-second'));

        $this->assertInstanceOf(PostedEventListing::class, $first);
        $this->assertInstanceOf(PostedEventListing::class, $second);
        $this->assertNotSame('', trim($first->outsideId));
        $this->assertNotSame('', trim($first->address));
        $this->assertNotSame($first->outsideId, $second->outsideId, 'Each listing has an id of its own.');
    }

    public function test_a_listing_it_posted_is_changed(): void
    {
        $publisher = $this->publisher();
        if ($this->postedByHand()) {
            $this->assertWaitsForAPerson($publisher->change('conformance-posted-by-hand', $this->listing('conformance-change-again', 'A conformance event, moved')));

            return;
        }
        $posted = $publisher->post($this->listing('conformance-change'));
        $this->assertInstanceOf(PostedEventListing::class, $posted);

        $changed = $publisher->change($posted->outsideId, $this->listing('conformance-change-again', 'A conformance event, moved'));

        $this->assertTrue($changed);
    }

    public function test_a_listing_it_posted_is_canceled(): void
    {
        $publisher = $this->publisher();
        if ($this->postedByHand()) {
            $this->assertWaitsForAPerson($publisher->cancel('conformance-posted-by-hand', $this->listing('conformance-cancel-again')));

            return;
        }
        $posted = $publisher->post($this->listing('conformance-cancel'));
        $this->assertInstanceOf(PostedEventListing::class, $posted);

        $this->assertTrue($publisher->cancel($posted->outsideId, $this->listing('conformance-cancel-again')));
    }

    public function test_words_a_place_may_read_as_markup_or_a_mention_are_posted(): void
    {
        $listing = $this->listing('conformance-words', '<b>Solder & "sew"</b> @everyone', "Bring *nothing*: <script>alert(1)</script>\nAsk for #help at the door.");
        $answer = $this->publisher()->post($listing);

        $this->postedByHand() ? $this->assertWaitsForAPerson($answer) : $this->assertInstanceOf(PostedEventListing::class, $answer);
    }

    public function test_a_run_of_repeats_is_posted_with_each_of_its_dates(): void
    {
        $start = $this->now()->modify('+7 days');
        $meetings = [];
        foreach ([0, 7, 14] as $days) {
            $startsAt = $start->modify("+{$days} days");
            $meetings[] = new EventListingMeeting($startsAt, $startsAt->modify('+2 hours'));
        }
        $listing = new EventListingRequest('conformance-run', 'A conformance run', 'A run of three evenings.', 'https://members.example.org/events/conformance-run', $meetings, 'The workshop', EventRegistration::None);
        $answer = $this->publisher()->post($listing);

        $this->postedByHand() ? $this->assertWaitsForAPerson($answer) : $this->assertInstanceOf(PostedEventListing::class, $answer);
    }

    /**
     * That a call of a place posted by hand refused so that the listing waits for a person: with words for
     * an admin, and a code other than `unavailable`, which would have it asked again.
     *
     * @param  PostedEventListing|true|Refusal  $answer  What the call answered.
     */
    private function assertWaitsForAPerson(PostedEventListing|true|Refusal $answer): void
    {
        $this->assertInstanceOf(Refusal::class, $answer, 'A place posted by hand refuses every call.');
        $this->assertNotSame(RefusalCode::Unavailable, $answer->code, 'Unavailable is asked again; a place posted by hand waits for a person.');
        $this->assertNotSame('', trim($answer->message), 'It says why, in words for an admin.');
    }

    /**
     * A listing for the suite, of one meeting a week from now.
     *
     * @param  string  $key  Its idempotency key.
     * @param  string  $title  Its title.
     * @param  string  $text  Its text.
     */
    private function listing(string $key, string $title = 'A conformance event', string $text = 'This listing checks that the publisher posts events.'): EventListingRequest
    {
        $startsAt = $this->now()->modify('+7 days');

        return new EventListingRequest($key, $title, $text, 'https://members.example.org/events/'.$key, [new EventListingMeeting($startsAt, $startsAt->modify('+2 hours'))], 'The workshop', EventRegistration::Here);
    }
}
