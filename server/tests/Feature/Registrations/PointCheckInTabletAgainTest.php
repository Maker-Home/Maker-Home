<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use Illuminate\Support\Facades\DB;

/**
 * Pointing a check-in tablet names the tablet in the body and takes an `Idempotency-Key` (docs/design.md section 3,
 * the ruling that each of the four adds is a POST to its collection with the id in the body): a repeat with the same
 * key answers the first and writes once, the same key with another tablet is refused, and pointing a tablet already
 * pointed here answers the tablet as it stands and writes nothing.
 */
final class PointCheckInTabletAgainTest extends CheckInTabletTestCase
{
    public function test_a_repeat_with_one_key_points_once_and_pointing_again_answers_the_tablet_as_it_stands(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf()['hardware'];
        $other = $this->hardwareOf()['hardware'];
        $path = '/api/v1/sessions/'.$at['event']->public_id.'/checkInTablets';
        $as = [...$at['teacher'], 'Idempotency-Key' => 'point-'.bin2hex(random_bytes(6))];
        $before = $this->entries($tablet->public_id);

        $first = $this->callOperationFromRead('POST', $path, ['hardwareId' => $tablet->public_id], $as)->assertStatus(200);
        $again = $this->callOperationFromRead('POST', $path, ['hardwareId' => $tablet->public_id], $as)->assertStatus(200);
        $this->callOperationFromRead('POST', $path, ['hardwareId' => $other->public_id], $as)->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');
        $later = $this->callOperationFromRead('POST', $path, ['hardwareId' => $tablet->public_id], [...$at['teacher'], 'Idempotency-Key' => 'point-'.bin2hex(random_bytes(6))])->assertStatus(200);

        $this->assertSame($first->json(), $again->json());
        $this->assertSame($first->json(), $later->json());
        $this->assertSame(1, $this->entries($tablet->public_id) - $before, 'One entry for the pointing, none for the repeat or the second pointing.');
        $this->assertSame(0, $this->entries($other->public_id));
    }

    /**
     * How many times a piece of hardware's record was changed.
     *
     * @param  string  $publicId  The hardware's id.
     */
    private function entries(string $publicId): int
    {
        return DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $publicId)->where('action', 'updated')->count();
    }
}
