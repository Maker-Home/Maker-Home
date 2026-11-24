<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of a block from registering, of a no-show's appeal, and of a no-show's excuse and acknowledgment
 * take their record's tag (docs/design.md API-26, EVT-21, EVT-22), the clock stopped: a block's, an appeal's,
 * and the registration's for its excuse and its acknowledgment. Each is refused from a tag another's change
 * moved past, with nothing written and no audit entry, and taken from the current one, answering the record
 * with its new tag. A no-show's step on its person's ladder, worked out from their other no-shows, leaves the
 * registration's tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class NoShowTagsTest extends NoShowAppealsTestCase
{
    use GuardedWrites;

    /** What the admin who makes each write holds. */
    private const array ADMIN = [
        Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView, Permission::EventsEventRegistrationView,
        Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView,
    ];

    public function test_each_write_of_a_block_an_appeal_and_a_no_show_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertStaleRefusedAndCurrentTakenAsSent($this->writes(), $as);
    }

    public function test_a_no_shows_step_is_worked_out_from_its_persons_other_no_shows_and_leaves_the_registrations_tag(): void
    {
        $this->freezeTime();
        [, , $missed] = $this->waitingBlock();
        [, $as] = $this->signedIn(self::ADMIN);
        $read = '/api/v1/eventRegistrations/'.$missed[1]->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$missed[0]->public_id.'/excuseNoShow', ['reason' => 'The class moved.'], $as)->assertStatus(200);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertSame([2, 1], [$before->json('noShow.step'), $after->json('noShow.step')], 'The no-show before it was excused.');
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }

    /**
     * Each guarded write, on a record of its own, made by an admin signed in once it is made, since making it
     * moves the clock past an earlier sign-in's powers.
     *
     * @return array<string, \Closure(): array{method: string, uri: string, body: ?array<string, mixed>, meanwhile: \Closure(): void, stored: \Closure(): mixed, as?: array<string, string>}>
     */
    private function writes(): array
    {
        $ofBlock = function (string $suffix, ?array $body, bool $approved = false): \Closure {
            return function () use ($suffix, $body, $approved): array {
                [$person, $block] = $this->waitingBlock();
                [, $as] = $this->signedIn(self::ADMIN);
                if ($approved) {
                    $this->approve($block, $as)->assertStatus(200);
                }

                return [
                    'method' => $suffix === '/end' ? 'PUT' : 'POST',
                    'uri' => '/api/v1/registrationBlocks/'.$block->public_id.$suffix,
                    'body' => $body,
                    'meanwhile' => function () use ($person): void {
                        $this->rename($person);
                    },
                    'stored' => static fn (): mixed => DB::table('registration_blocks')->where('id', $block->id)->first(),
                    'as' => $as,
                ];
            };
        };
        $ofNoShow = fn (string $method, string $suffix, ?array $body, bool $excused = false, bool $byPerson = false): \Closure => function () use ($method, $suffix, $body, $excused, $byPerson): array {
            [$person, $registration] = $this->missedOne();
            [, $as] = $this->signedIn(self::ADMIN);
            if ($excused) {
                $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/excuseNoShow', ['reason' => 'The class moved.'], $as)->assertStatus(200);
            }

            return [
                'method' => $method,
                'uri' => '/api/v1/eventRegistrations/'.$registration->public_id.$suffix,
                'body' => $body,
                'meanwhile' => function () use ($person): void {
                    $this->rename($person);
                },
                'stored' => static fn (): mixed => DB::table('event_registrations')->where('id', $registration->id)->first(),
                'as' => $byPerson ? $this->signedIn(person: $person)[1] : $as,
            ];
        };

        return [
            'approveRegistrationBlock' => $ofBlock('/approval', null),
            'declineRegistrationBlock' => $ofBlock('/decline', ['reason' => 'The classes were moved.']),
            'endRegistrationBlock' => $ofBlock('/end', ['reason' => 'They wrote to us.'], true),
            'excuseNoShow' => $ofNoShow('POST', '/excuseNoShow', ['reason' => 'The class moved.']),
            'clearNoShowExcuse' => $ofNoShow('POST', '/clearNoShowExcuse', null, true),
            'acknowledgeNoShow' => $ofNoShow('POST', '/acknowledgeNoShow', null, byPerson: true),
            'declineNoShowAppeal' => function (): array {
                [$person, $registration] = $this->missedOne();
                $this->appeal($registration, $this->signedIn(person: $person)[1])->assertStatus(201);
                $appeal = $this->appealOf($registration);
                [, $as] = $this->signedIn(self::ADMIN);

                return [
                    'method' => 'POST',
                    'uri' => '/api/v1/noShowAppeals/'.$appeal->public_id.'/decline',
                    'body' => ['reason' => 'Nothing on record backs it.'],
                    'meanwhile' => function () use ($person): void {
                        $this->rename($person);
                    },
                    'stored' => static fn (): mixed => DB::table('no_show_appeals')->where('id', $appeal->id)->first(),
                    'as' => $as,
                ];
            },
        ];
    }

    /**
     * Rename a person, as another admin would, so the records that name them move their tags.
     *
     * @param  Person  $person  The person.
     */
    private function rename(Person $person): void
    {
        DB::transaction(function () use ($person): void {
            $stored = $this->stored(Person::class)->whereKey($person->id)->firstOrFail();
            $stored->display_name = 'Renamed '.bin2hex(random_bytes(3));
            $stored->save();
        });
    }
}
