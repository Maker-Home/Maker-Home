<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessReason;
use App\Models\Access\AccessRecord;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCardFixture;
use Database\Fixtures\AccessCheckFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Areas\AreasTestCase;

/**
 * The bare answer: a key tied to a legacy reader is answered whether it was allowed and nothing else, while the
 * access record keeps the whole decision (ACC-8, ACC-21, SEC-68).
 */
final class LegacyReaderAnswerTest extends AreasTestCase
{
    /** The bare answer, but for whether it was allowed. */
    private const array BARE = ['reason' => '', 'line1' => '', 'line2' => '', 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => [], 'unlockedUntil' => null];

    public function test_a_start_allowed_a_start_refused_and_an_ask_are_bare_and_the_record_is_whole(): void
    {
        $legacy = $this->legacyReader($this->manager()['headers']);
        $states = $this->app->make(AccessCheckFixture::class);
        $member = $states->inGoodStanding();
        $lapsed = $states->lapsed();
        $key = $this->stored(IntegrationKey::class)->where('public_id', $legacy['keyId'])->sole();

        $allowed = $this->checked($legacy['key'], 'start', $this->cardOf($member));
        $this->assertSame(['allowed' => true, ...self::BARE], self::withoutTags((array) $allowed->json()));
        $this->assertRecord($key, $member, true);

        $refused = $this->checked($legacy['key'], 'start', $this->cardOf($lapsed));
        $this->assertSame(['allowed' => false, ...self::BARE], self::withoutTags((array) $refused->json()));
        $this->assertRecord($key, $lapsed, false);

        $asked = $this->checked($legacy['key'], 'ask', $this->cardOf($member));
        $this->assertSame(['allowed' => true, ...self::BARE], self::withoutTags((array) $asked->json()));
        $this->assertSame(AccessAction::Ask, $this->lastRecord($key)->action);
    }

    public function test_an_unlock_ask_is_answered_with_until_when_and_writes_its_entry(): void
    {
        $as = $this->manager()['headers'];
        $legacy = $this->legacyReader($as);
        $key = $this->stored(IntegrationKey::class)->where('public_id', $legacy['keyId'])->sole();
        $this->assertSame(['allowed' => false, ...self::BARE], self::withoutTags((array) $this->askUnlock($legacy['key'])->assertStatus(200)->json()), 'Locked, it is told nothing to hold.');
        $this->callOperationFromRead('POST', '/api/v1/hardware/'.$legacy['id'].'/unlock', ['seconds' => 600], $as)->assertStatus(200);

        $asked = $this->askUnlock($legacy['key'])->assertStatus(200);

        $this->assertRespondsAsDeclared($asked);
        $this->assertSame(['allowed' => true, ...self::BARE, 'unlockedUntil' => $asked->json('unlockedUntil')], self::withoutTags((array) $asked->json()));
        $this->assertLessThanOrEqual(5, abs(CarbonImmutable::parse((string) $asked->json('unlockedUntil'))->getTimestamp() - CarbonImmutable::now()->addMinutes(10)->getTimestamp()), 'Until the end of the unlock.');
        $this->assertSame(AccessAction::Unlock, $this->lastRecord($key)->action);
    }

    /**
     * An access card's number assigned to a person.
     *
     * @param  Person  $person  Whose it is.
     */
    private function cardOf(Person $person): string
    {
        $cards = $this->app->make(AccessCardFixture::class);
        $number = $cards->newNumber();
        $cards->assign($person, $number);

        return $number;
    }

    /**
     * The access check with a card's number.
     *
     * @param  string  $key  The key's text.
     * @param  string  $action  `start` or `ask`.
     * @param  string  $number  The card's number.
     * @return TestResponse<Response>
     */
    private function checked(string $key, string $action, string $number): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $number, 'action' => $action], $this->withKey($key))->assertStatus(200);
    }

    /**
     * The last access record a key wrote.
     *
     * @param  IntegrationKey  $key  The key.
     */
    private function lastRecord(IntegrationKey $key): AccessRecord
    {
        return $this->stored(AccessRecord::class)->where('integration_key_id', $key->id)->orderByDesc('id')->firstOrFail();
    }

    /**
     * Assert the last record a key wrote is the whole decision about a person: the person, the answer, and
     * a reason where it refused.
     *
     * @param  IntegrationKey  $key  The key.
     * @param  Person  $person  The person.
     * @param  bool  $allowed  Whether it allowed.
     */
    private function assertRecord(IntegrationKey $key, Person $person, bool $allowed): void
    {
        $record = $this->lastRecord($key);
        $this->assertSame([$person->id, $allowed, ! $allowed], [$record->person_id, $record->allowed, $record->reason instanceof AccessReason]);
    }
}
