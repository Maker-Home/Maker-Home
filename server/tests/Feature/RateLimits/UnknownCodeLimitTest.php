<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;

/**
 * The cap on scanned codes that belong to nobody, as the limiter keeps it (docs/design.md ACC-25, EVT-9,
 * SEC-7, SEC-28): asking the cap counts nothing; a code counted is counted by the hour and by the day for
 * the person who scanned it; the code that reaches a cap alerts the admins once, naming the caller and the
 * cap; past either cap the refusal carries the caller's words and the time to wait, and is counted as a
 * security event; another person is not touched; and a class that caps no codes, or
 * a caller who is neither a person nor a key, is a fault.
 */
final class UnknownCodeLimitTest extends RateLimitsTestCase
{
    public function test_asking_counts_nothing_and_past_either_cap_the_refusal_carries_its_words_and_the_time_to_wait(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::unknownCodesPerHour(RateLimitClass::CheckIn), 2);
        $settings->set(RateLimitSettings::unknownCodesPerDay(RateLimitClass::CheckIn), 3);
        $limiter = $this->app->make(SourceLimiter::class);
        [$one, $two] = [$this->caller(), $this->caller()];

        foreach ([1, 2, 3] as $ask) {
            $this->assertNull($limiter->limitUnknownCode(RateLimitClass::CheckIn, $one, 'Paused.'), 'Asking counts nothing.');
        }
        $limiter->countUnknownCode(RateLimitClass::CheckIn, $one);
        $limiter->countUnknownCode(RateLimitClass::CheckIn, $one);
        $refused = $limiter->limitUnknownCode(RateLimitClass::CheckIn, $one, 'Paused.');

        $this->assertInstanceOf(RefusalResponse::class, $refused);
        $this->assertSame([429, 'overLimit', 'Paused.'], [$refused->getStatusCode(), $refused->refusal->codeText(), $refused->refusal->message]);
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(3_600, (int) $refused->headers->get('Retry-After'));
        $this->assertSame(1, $this->overLimitEvents($one));
        $this->assertNull($limiter->limitUnknownCode(RateLimitClass::CheckIn, $two, 'Paused.'), 'Another person is not touched.');

        $this->travel(61)->minutes();
        $this->assertNull($limiter->limitUnknownCode(RateLimitClass::CheckIn, $one, 'Paused.'), 'The hour is up.');
        $limiter->countUnknownCode(RateLimitClass::CheckIn, $one);
        $this->assertInstanceOf(RefusalResponse::class, $limiter->limitUnknownCode(RateLimitClass::CheckIn, $one, 'Paused.'), 'The day\'s cap holds.');
    }

    public function test_the_code_that_reaches_a_cap_alerts_the_admins_once_naming_the_caller_and_the_cap(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::unknownCodesPerHour(RateLimitClass::CheckIn), 2);
        $settings->set(RateLimitSettings::unknownCodesPerDay(RateLimitClass::CheckIn), 3);
        $limiter = $this->app->make(SourceLimiter::class);
        $one = $this->caller();
        $this->assertInstanceOf(PublicId::class, $one->personId);
        $hour = 'person '.$one->personId->value.' per hour';

        $limiter->countUnknownCode(RateLimitClass::CheckIn, $one);
        $this->assertSame(0, $this->capReachedEvents($hour), 'Under the cap nothing is told.');
        $limiter->countUnknownCode(RateLimitClass::CheckIn, $one);

        $this->assertSame(1, $this->capReachedEvents($hour), 'The code that reaches the cap is counted once.');
        $this->assertNotNull($this->app->make(SecurityAlerts::class)->itemId(SecurityEventType::UnknownCodesCapReached, null, null, $hour), 'It is an item for the admins at once.');

        foreach ([1, 2, 3] as $refused) {
            $this->assertInstanceOf(RefusalResponse::class, $limiter->limitUnknownCode(RateLimitClass::CheckIn, $one, 'Paused.'));
        }
        $this->assertSame(1, $this->capReachedEvents($hour), 'The refusals that follow add nothing of the type.');
        $this->assertSame(3, $this->overLimitEvents($one), 'Each refusal is still counted as over the class\'s limit.');

        $this->travel(61)->minutes();
        $limiter->countUnknownCode(RateLimitClass::CheckIn, $one);
        $this->assertSame(1, $this->capReachedEvents('person '.$one->personId->value.' per day'), 'The day\'s cap is told by its own name.');
    }

    public function test_a_class_that_caps_no_codes_or_a_caller_who_is_nobody_is_a_fault(): void
    {
        $limiter = $this->app->make(SourceLimiter::class);

        $this->assertThrows(fn (): ?RefusalResponse => $limiter->limitUnknownCode(RateLimitClass::SignedInMember, $this->caller(), 'Paused.'), \LogicException::class);
        $this->assertThrows(fn (): null => $limiter->countUnknownCode(RateLimitClass::CheckIn, Caller::nobody()), \LogicException::class);
    }

    /**
     * A person signed in, of a new id.
     */
    private function caller(): Caller
    {
        $ids = $this->app->make(PublicIdGenerator::class);

        return new Caller(CredentialType::Token, $ids->next(), $ids->next(), [TokenScope::Everything]);
    }

    /**
     * How many times the security events count a cap on codes that belong to nobody reached, for one
     * caller and cap.
     *
     * @param  string  $subject  The caller and the cap, as the event names them.
     */
    private function capReachedEvents(string $subject): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::UnknownCodesCapReached->value)->where('subject', $subject)->sum('count');
    }

    /**
     * How many refusals over the class's limits a person's security events count.
     *
     * @param  Caller  $caller  The person.
     */
    private function overLimitEvents(Caller $caller): int
    {
        $this->assertInstanceOf(PublicId::class, $caller->personId);

        return (int) DB::table('security_events')->where('type', 'overLimit')->where('rate_limit_class', RateLimitClass::CheckIn->value)
            ->where('counted_by', 'person')->where('subject', $caller->personId->value)->sum('count');
    }
}
