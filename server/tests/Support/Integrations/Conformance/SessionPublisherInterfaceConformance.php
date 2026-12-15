<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\PublishedSessionListing;
use App\Contracts\Capabilities\SessionListingDate;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Sessions\SessionRegistration;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `sessionPublisherInterface` contract (docs/design.md INT-5, EVT-13): a
 * publisher's own test extends it, and the publisher is accepted when it passes. It publishes a listing
 * and answers the place's id for it and its url there, a different id for each listing; it updates and
 * unpublishes a listing it published; it publishes a listing whose words hold what a place may read as
 * markup or a mention, and a run of repeats with each of its dates; and its own test answers without
 * throwing.
 *
 * A publisher for a place that gives a program no way in, or whose account there does not allow it, says so
 * in one place ({@see postedByHand()}): every case then holds that each call refuses, with words for an
 * admin and a code other than `unavailable`, so the listing waits for a person to post it by hand and is
 * never asked again as if the place were down.
 */
abstract class SessionPublisherInterfaceConformance extends TestCase
{
    use DetailCases;

    /**
     * The plugin under test, for what it says of itself.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->publisher();
    }

    /**
     * A publisher to try, ready to publish.
     */
    abstract protected function publisher(): SessionPublisherInterface;

    /**
     * Whether the place takes listings only by hand, so every call of the publisher refuses. A subclass for
     * such a publisher answers true.
     */
    protected function postedByHand(): bool
    {
        return false;
    }

    /**
     * The time now, which the listings' dates are set from. A publisher's test whose outside place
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

    public function test_a_publish_answers_the_place_id_and_url_and_each_listing_has_its_own_id(): void
    {
        $publisher = $this->publisher();
        if ($this->postedByHand()) {
            $this->assertWaitsForAPerson($publisher->publish($this->listing('conformance-first')));

            return;
        }

        $first = $publisher->publish($this->listing('conformance-first'));
        $second = $publisher->publish($this->listing('conformance-second'));

        $this->assertInstanceOf(PublishedSessionListing::class, $first);
        $this->assertInstanceOf(PublishedSessionListing::class, $second);
        $this->assertNotSame('', trim($first->externalId));
        $this->assertNotSame('', trim($first->url));
        $this->assertNotSame($first->externalId, $second->externalId, 'Each listing has an id of its own.');
    }

    public function test_a_listing_it_published_is_updated(): void
    {
        $publisher = $this->publisher();
        if ($this->postedByHand()) {
            $this->assertWaitsForAPerson($publisher->update('conformance-posted-by-hand', $this->listing('conformance-change-again', 'A conformance event, moved')));

            return;
        }
        $published = $publisher->publish($this->listing('conformance-change'));
        $this->assertInstanceOf(PublishedSessionListing::class, $published);

        $updated = $publisher->update($published->externalId, $this->listing('conformance-change-again', 'A conformance event, moved'));

        $this->assertTrue($updated);
    }

    public function test_a_listing_it_published_is_unpublished(): void
    {
        $publisher = $this->publisher();
        if ($this->postedByHand()) {
            $this->assertWaitsForAPerson($publisher->unpublish('conformance-posted-by-hand', $this->listing('conformance-cancel-again')));

            return;
        }
        $published = $publisher->publish($this->listing('conformance-cancel'));
        $this->assertInstanceOf(PublishedSessionListing::class, $published);

        $this->assertTrue($publisher->unpublish($published->externalId, $this->listing('conformance-cancel-again')));
    }

    public function test_words_a_place_may_read_as_markup_or_a_mention_are_published(): void
    {
        $listing = $this->listing('conformance-words', '<b>Solder & "sew"</b> @everyone', "Bring *nothing*: <script>alert(1)</script>\nAsk for #help at the door.");
        $result = $this->publisher()->publish($listing);

        $this->postedByHand() ? $this->assertWaitsForAPerson($result) : $this->assertInstanceOf(PublishedSessionListing::class, $result);
    }

    public function test_a_run_of_repeats_is_published_with_each_of_its_dates(): void
    {
        $start = $this->now()->modify('+7 days');
        $dates = [];
        foreach ([0, 7, 14] as $days) {
            $startsAt = $start->modify("+{$days} days");
            $dates[] = new SessionListingDate($startsAt, $startsAt->modify('+2 hours'));
        }
        $listing = new SessionListingRequest('conformance-run', 'A conformance run', 'A run of three evenings.', 'https://members.example.org/sessions/conformance-run', $dates, 'The workshop', SessionRegistration::None);
        $result = $this->publisher()->publish($listing);

        $this->postedByHand() ? $this->assertWaitsForAPerson($result) : $this->assertInstanceOf(PublishedSessionListing::class, $result);
    }

    /**
     * That a call of a place posted by hand refused so that the listing waits for a person: with words for
     * an admin, and a code other than `unavailable`, which would have it asked again.
     *
     * @param  PublishedSessionListing|true|Refusal  $result  What the call answered.
     */
    private function assertWaitsForAPerson(PublishedSessionListing|true|Refusal $result): void
    {
        $this->assertInstanceOf(Refusal::class, $result, 'A place posted by hand refuses every call.');
        $this->assertNotSame(RefusalCode::Unavailable, $result->code, 'Unavailable is asked again; a place posted by hand waits for a person.');
        $this->assertNotSame('', trim($result->message), 'It says why, in words for an admin.');
    }

    /**
     * A listing for the suite, of one date a week from now.
     *
     * @param  string  $key  Its idempotency key.
     * @param  string  $title  Its title.
     * @param  string  $text  Its text.
     */
    private function listing(string $key, string $title = 'A conformance event', string $text = 'This listing checks that the publisher posts events.'): SessionListingRequest
    {
        $startsAt = $this->now()->modify('+7 days');

        return new SessionListingRequest($key, $title, $text, 'https://members.example.org/sessions/'.$key, [new SessionListingDate($startsAt, $startsAt->modify('+2 hours'))], 'The workshop', SessionRegistration::Here);
    }
}
