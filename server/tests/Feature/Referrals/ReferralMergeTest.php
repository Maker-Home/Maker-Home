<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Contracts\People\PersonMerger;
use App\Enums\Referrals\ReferralSettlement;
use App\Models\People\Person;
use App\Models\Referrals\Referral;
use App\Models\Referrals\ReferralCode;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * A merge of two people's referrals and codes (docs/design.md MEM-14, REF-1): the referrals each made and the
 * one each joined by move to the person kept; one whose two people become one is removed unless it was
 * settled; of two referrals of the one person left, the settled one is kept, or else the earlier; and the
 * person kept keeps their own code, or takes the merged person's where they had none.
 */
final class ReferralMergeTest extends MembershipsTestCase
{
    public function test_the_referrals_each_made_and_was_referred_by_move_to_the_person_kept(): void
    {
        [$kept, $merged, $referrer, $joiner] = [$this->people->person(), $this->people->person(), $this->people->person(), $this->people->person()];
        $made = $this->referral($merged, $joiner);
        $joinedBy = $this->referral($referrer, $merged);

        $this->merge($kept, $merged);

        $this->assertSame([$kept->id, $joiner->id], $this->peopleOf($made));
        $this->assertSame([$referrer->id, $kept->id], $this->peopleOf($joinedBy));
    }

    public function test_a_referral_whose_two_people_become_one_is_removed_unless_it_was_settled(): void
    {
        [$kept, $merged] = [$this->people->person(), $this->people->person()];
        $pending = $this->referral($merged, $kept);
        [$keptToo, $mergedToo] = [$this->people->person(), $this->people->person()];
        $settled = $this->referral($keptToo, $mergedToo, true);

        $this->merge($kept, $merged);
        $this->merge($keptToo, $mergedToo);

        $this->assertFalse($this->stored(Referral::class)->whereKey($pending->id)->exists());
        $this->assertSame([$keptToo->id, $keptToo->id], $this->peopleOf($settled), 'One settled stays, since its reward was given.');
    }

    public function test_of_two_referrals_of_the_one_person_left_the_settled_one_is_kept_or_else_the_earlier(): void
    {
        [$kept, $merged] = [$this->people->person(), $this->people->person()];
        $earlier = $this->referral($this->people->person(), $kept);
        $later = $this->referral($this->people->person(), $merged);
        [$keptToo, $mergedToo] = [$this->people->person(), $this->people->person()];
        $pending = $this->referral($this->people->person(), $keptToo);
        $settled = $this->referral($this->people->person(), $mergedToo, true);

        $this->merge($kept, $merged);
        $this->merge($keptToo, $mergedToo);

        $this->assertSame([$earlier->id], $this->stored(Referral::class)->where('referred_person_id', $kept->id)->pluck('id')->all());
        $this->assertFalse($this->stored(Referral::class)->whereKey($later->id)->exists());
        $this->assertSame([$settled->id], $this->stored(Referral::class)->where('referred_person_id', $keptToo->id)->pluck('id')->all());
        $this->assertFalse($this->stored(Referral::class)->whereKey($pending->id)->exists());
    }

    public function test_the_person_kept_keeps_their_own_code_or_takes_the_merged_persons(): void
    {
        [$kept, $merged] = [$this->people->person(), $this->people->person()];
        $keptCode = $this->code($kept);
        $mergedCode = $this->code($merged);
        [$bare, $giving] = [$this->people->person(), $this->people->person()];
        $given = $this->code($giving);

        $this->merge($kept, $merged);
        $this->merge($bare, $giving);

        $this->assertSame([$keptCode->id], $this->stored(ReferralCode::class)->where('person_id', $kept->id)->pluck('id')->all());
        $this->assertFalse($this->stored(ReferralCode::class)->whereKey($mergedCode->id)->exists());
        $this->assertSame([$given->id], $this->stored(ReferralCode::class)->where('person_id', $bare->id)->pluck('id')->all());
    }

    /**
     * A referral of one person by another, as placing writes one, settled where asked.
     *
     * @param  Person  $referrer  The member whose code was used.
     * @param  Person  $referred  The person who joined.
     * @param  bool  $settled  Whether it was settled with a reward.
     */
    private function referral(Person $referrer, Person $referred, bool $settled = false): Referral
    {
        $referral = new Referral([
            'referrer_person_id' => $referrer->id,
            'referred_person_id' => $referred->id,
            'membership_id' => $this->fixture->inGoodStanding()->id,
            'code' => 'AB'.strtoupper(bin2hex(random_bytes(3))),
            'settled_at' => $settled ? now() : null,
            'settlement' => $settled ? ReferralSettlement::Rewarded : null,
        ]);
        DB::transaction(static fn (): bool => $referral->save());

        return $referral;
    }

    /**
     * A code of a person's own.
     *
     * @param  Person  $person  The person.
     */
    private function code(Person $person): ReferralCode
    {
        $code = new ReferralCode(['person_id' => $person->id, 'code' => strtoupper(bin2hex(random_bytes(4)))]);
        DB::transaction(static fn (): bool => $code->save());

        return $code;
    }

    /**
     * Merge one person into another.
     *
     * @param  Person  $kept  The person kept.
     * @param  Person  $merged  The person merged into them.
     */
    private function merge(Person $kept, Person $merged): void
    {
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
    }

    /**
     * The referrer and the person referred of a referral, as stored now.
     *
     * @param  Referral  $referral  The referral.
     * @return list<int>
     */
    private function peopleOf(Referral $referral): array
    {
        $stored = $this->stored(Referral::class)->whereKey($referral->id)->sole();

        return [$stored->referrer_person_id, $stored->referred_person_id];
    }
}
