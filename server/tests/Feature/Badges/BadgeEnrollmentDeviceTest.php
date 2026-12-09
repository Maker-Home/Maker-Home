<?php

declare(strict_types=1);

namespace Tests\Feature\Badges;

use App\Enums\Catalogue\HookName;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Badges\BadgeSettings;
use App\Support\Refusal;
use Tests\Support\Badges\PhoneKey;

/**
 * A phone that sets its badge up again replaces its own earlier enrollment (docs/design.md ACC-26,
 * NTF-9): a client names the device it enrolls for, and the person's own live enrollment under the same
 * device id is revoked as the new one is made, before the count against the limit. A revoked one and
 * another person's are never touched, an enrollment with no device id replaces nothing, a refusal
 * revokes nothing, and the hook names the enrollment replaced.
 */
final class BadgeEnrollmentDeviceTest extends BadgesTestCase
{
    /** A device id as a client names it. */
    private const string DEVICE = 'q7Lm2Xc9Rt4Vb8Nk3Hs6Wd';

    /** Another device's id. */
    private const string OTHER_DEVICE = 'Zp3Kx8Wq1Rm5Tn7Vb2Lc4H';

    public function test_a_device_id_replaces_the_persons_live_enrollment_under_it_and_never_a_revoked_one(): void
    {
        $person = $this->people->person();
        $revoked = $this->enroll($person, self::DEVICE);
        $this->app->make(BadgeEnrollments::class)->revoke($revoked);
        $revokedAt = $this->stored(BadgeEnrollment::class)->whereKey($revoked->id)->value('revoked_at');
        $other = $this->enroll($person, self::OTHER_DEVICE);

        $first = $this->enroll($person, self::DEVICE);
        $second = $this->enroll($person, self::DEVICE);

        $this->assertEquals($revokedAt, $this->stored(BadgeEnrollment::class)->whereKey($revoked->id)->value('revoked_at'), 'A revoked enrollment is left as it is.');
        $this->assertNotNull($this->stored(BadgeEnrollment::class)->whereKey($first->id)->value('revoked_at'));
        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($second->id)->value('revoked_at'));
        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($other->id)->value('revoked_at'), 'Another device\'s enrollment is left.');
        $this->assertSame(self::DEVICE, $this->stored(BadgeEnrollment::class)->whereKey($second->id)->value('device_id'));
        $this->assertSame([
            ['personId' => $person->public_id, 'badgeEnrollmentId' => $first->public_id, 'replacedBadgeEnrollmentId' => null],
            ['personId' => $person->public_id, 'badgeEnrollmentId' => $second->public_id, 'replacedBadgeEnrollmentId' => $first->public_id],
        ], array_slice($this->announced(HookName::BadgeEnrollmentCreated), -2));
    }

    public function test_another_persons_enrollment_under_the_same_device_id_is_never_touched(): void
    {
        $owner = $this->people->person();
        $stranger = $this->people->person();
        $owners = $this->enroll($owner, self::DEVICE);

        $strangers = $this->enroll($stranger, self::DEVICE);

        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($owners->id)->value('revoked_at'));
        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($strangers->id)->value('revoked_at'));
        $this->assertSame(['personId' => $stranger->public_id, 'badgeEnrollmentId' => $strangers->public_id, 'replacedBadgeEnrollmentId' => null], $this->announced(HookName::BadgeEnrollmentCreated)[1] ?? null);
    }

    public function test_at_the_limit_a_replacement_is_made_and_a_new_device_is_refused(): void
    {
        $this->settings->set(BadgeSettings::ENROLLMENT_LIMIT, 2);
        $person = $this->people->person();
        $first = $this->enroll($person, self::DEVICE);
        $this->enroll($person, self::OTHER_DEVICE);

        $replacement = $this->enroll($person, self::DEVICE);
        $refused = $this->app->make(BadgeEnrollments::class)->enroll($person, PhoneKey::make()->publicKey(), 'Sample phone', 'Nw6Yh2Pq9Ks4Lt8Rd3Fx7B');

        $this->assertNotNull($this->stored(BadgeEnrollment::class)->whereKey($first->id)->value('revoked_at'));
        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($replacement->id)->value('revoked_at'));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('badgeEnrollmentLimitReached', $refused->code->value);
        $this->assertSame(2, $this->stored(BadgeEnrollment::class)->where('person_id', $person->id)->whereNull('revoked_at')->count());
    }

    public function test_a_refused_enrollment_revokes_nothing(): void
    {
        $person = $this->people->person();
        $first = $this->enroll($person, self::DEVICE);
        $this->enroll($person, self::OTHER_DEVICE);
        $this->settings->set(BadgeSettings::ENROLLMENT_LIMIT, 1);

        $refused = $this->app->make(BadgeEnrollments::class)->enroll($person, PhoneKey::make()->publicKey(), 'Sample phone', self::DEVICE);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($first->id)->value('revoked_at'), 'The earlier enrollment works on while the new one is refused.');
    }

    public function test_an_enrollment_with_no_device_id_replaces_nothing(): void
    {
        $person = $this->people->person();
        $named = $this->enroll($person, self::DEVICE);
        $unnamed = $this->enroll($person, null);

        $again = $this->enroll($person, null);

        $this->assertSame(0, $this->stored(BadgeEnrollment::class)->whereKey([$named->id, $unnamed->id, $again->id])->whereNotNull('revoked_at')->count());
        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($again->id)->value('device_id'));
        $this->assertSame(['personId' => $person->public_id, 'badgeEnrollmentId' => $again->public_id, 'replacedBadgeEnrollmentId' => null], $this->announced(HookName::BadgeEnrollmentCreated)[2] ?? null);
    }

    public function test_through_the_api_a_device_id_is_kept_and_the_replaced_phone_is_listed_revoked_and_refused_at_the_reader(): void
    {
        $reader = $this->reader();
        $member = $this->callers->signedIn($this->states->inGoodStanding());
        $person = $member['person'];
        $path = $this->enrollmentsOf($person);
        $oldKey = PhoneKey::make();
        $oldId = (string) $this->callOperation('POST', $path, ['publicKey' => $oldKey->publicKey(), 'deviceId' => self::DEVICE], $member['headers'])->assertStatus(201)->json('id');

        $newId = (string) $this->callOperation('POST', $path, ['publicKey' => PhoneKey::make()->publicKey(), 'deviceId' => self::DEVICE], $member['headers'])->assertStatus(201)->json('id');

        $list = $this->callOperation('GET', $path, headers: $member['headers'])->assertStatus(200);
        $this->assertSame([$newId, $oldId], array_column((array) $list->json('items'), 'id'));
        $list->assertJsonPath('items.0.revokedAt', null);
        $this->assertNotNull($list->json('items.1.revokedAt'));
        $this->assertSame(self::DEVICE, $this->stored(BadgeEnrollment::class)->where('public_id', $newId)->value('device_id'));
        $this->assertStringNotContainsString(self::DEVICE, (string) $list->getContent(), 'No answer gives the device id back.');
        $code = $oldKey->code($person->public_id, $oldId, now()->getTimestamp() - 1);
        $this->check($code, $reader)->assertJsonPath('reason', 'enrollmentRevoked');
    }

    public function test_a_device_id_sent_under_another_persons_path_is_refused_and_their_phone_left_working(): void
    {
        $owner = $this->callers->signedIn();
        $other = $this->callers->signedIn();
        $owners = $this->enroll($owner['person'], self::DEVICE);

        $toOwner = $this->callOperation('POST', $this->enrollmentsOf($owner['person']), ['publicKey' => PhoneKey::make()->publicKey(), 'deviceId' => self::DEVICE], $other['headers']);
        $toNobody = $this->callOperation('POST', $this->enrollmentsOf($this->ids->next()->value), ['publicKey' => PhoneKey::make()->publicKey(), 'deviceId' => self::DEVICE], $other['headers']);

        $toOwner->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame([$toNobody->getStatusCode(), $toNobody->json('error.code')], [$toOwner->getStatusCode(), $toOwner->json('error.code')]);
        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($owners->id)->value('revoked_at'));
    }

    public function test_a_device_id_of_another_shape_is_refused(): void
    {
        $member = $this->callers->signedIn();
        $path = $this->enrollmentsOf($member['person']);

        foreach (['', str_repeat('a', 101), 'has space', 'dot.ted', "trailing\n", 7, null] as $deviceId) {
            $this->callOperation('POST', $path, ['publicKey' => PhoneKey::make()->publicKey(), 'deviceId' => $deviceId], $member['headers'])
                ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['deviceId']]]);
        }
        $this->callOperation('POST', $path, ['publicKey' => PhoneKey::make()->publicKey(), 'deviceId' => str_repeat('a_-9', 25)], $member['headers'])->assertStatus(201);
        $this->assertSame(1, $this->stored(BadgeEnrollment::class)->where('person_id', $member['person']->id)->count());
    }

    /**
     * An enrollment made for a person through the part's service, under a device id.
     *
     * @param  Person  $person  Whose it is.
     * @param  ?string  $deviceId  The device id; null for none.
     */
    private function enroll(Person $person, ?string $deviceId): BadgeEnrollment
    {
        $made = $this->app->make(BadgeEnrollments::class)->enroll($person, PhoneKey::make()->publicKey(), 'Sample phone', $deviceId);
        $this->assertInstanceOf(BadgeEnrollment::class, $made);

        return $made;
    }
}
