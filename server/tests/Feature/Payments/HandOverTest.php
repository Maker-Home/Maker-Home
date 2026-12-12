<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Enums\Payments\PaymentsRemovalState;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Services\Payments\PaymentMethods;
use App\Support\Payments\HandOverOrdered;
use Psr\Clock\ClockInterface;

/**
 * Saved methods handed over between payment companies (docs/design.md PAY-9, PAY-46, PAY-48): a pair
 * becomes the saved method only where the receiving company holds the same card, so a mapping shifted
 * by a row charges nobody's renewal to another's card; a new token given twice in a call, or already kept
 * at the receiving plugin, is answered as unmatched; a pair given again with another token takes the
 * place of the one waiting, and the same pair given again records nothing more; and a hand-over given up
 * because its person removed the method meanwhile removes the card at the receiving company too.
 */
final class HandOverTest extends PaymentsTestCase
{
    public function test_a_mapping_shifted_by_a_row_hands_nobody_s_method_to_another_s_card(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $first = $this->people->person();
        $second = $this->people->person();
        $firstMethod = $this->payments->savedMethod($first, $old, $this->card('1111', 4));
        $secondMethod = $this->payments->savedMethod($second, $old, $this->card('2222', 9));
        $firstNew = $this->held('1111', 4);
        $secondNew = $this->held('2222', 9);

        $ordered = $this->methods()->orderHandOver($receiving, [
            ['oldToken' => $this->methods()->tokenOf($firstMethod), 'newToken' => $secondNew],
            ['oldToken' => $this->methods()->tokenOf($secondMethod), 'newToken' => $firstNew],
        ]);
        $this->assertInstanceOf(HandOverOrdered::class, $ordered);
        $this->assertSame(2, $ordered->ordered, 'Each pair names a saved method, so each waits for the receiving company.');
        $this->work();

        $this->assertSame($firstMethod->id, $this->methods()->savedFor($first)?->id, 'The first person keeps their own card.');
        $this->assertSame($secondMethod->id, $this->methods()->savedFor($second)?->id, 'The second person keeps their own card.');
        foreach ([$firstMethod, $secondMethod] as $method) {
            $waiting = $this->stored(PaymentMethod::class)->where('handed_over_from_id', $method->id)->sole();
            $this->assertSame(PaymentsMethodEnd::NotMatched, $waiting->end_reason);
            $this->assertSame(0, $this->stored(MethodRemoval::class)->where('payment_method_id', $waiting->id)->count(), 'Another person\'s card at the receiving company is never removed.');
        }
    }

    public function test_a_card_held_with_the_same_hints_where_the_company_gives_none_is_handed_over(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->payments->savedMethod($person, $old, $this->card('3333', 2));
        $newToken = $this->held(null, null, PaymentMethodType::Card);

        $this->methods()->orderHandOver($receiving, [['oldToken' => $this->methods()->tokenOf($method), 'newToken' => $newToken]]);
        $this->work();

        $saved = $this->methods()->savedFor($person);
        $this->assertSame([$receiving->recordId, $method->id], [$saved?->plugin_id, $saved?->handed_over_from_id], 'A hint the receiving company does not give is not compared.');
    }

    public function test_a_new_token_given_twice_in_a_call_or_kept_at_the_receiving_plugin_already_is_unmatched(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $first = $this->payments->savedMethod($this->people->person(), $old, $this->card('1111', 4));
        $second = $this->payments->savedMethod($this->people->person(), $old, $this->card('1111', 4));
        $third = $this->payments->savedMethod($this->people->person(), $old, $this->card('1111', 4));
        $twice = $this->held('1111', 4);
        $keptThere = $this->payments->savedMethod($this->people->person(), $receiving, $this->card('1111', 4));
        $jobs = $this->waiting();

        $ordered = $this->methods()->orderHandOver($receiving, [
            ['oldToken' => $this->methods()->tokenOf($first), 'newToken' => $twice],
            ['oldToken' => $this->methods()->tokenOf($second), 'newToken' => $twice],
            ['oldToken' => $this->methods()->tokenOf($third), 'newToken' => $this->methods()->tokenOf($keptThere)],
        ]);

        $this->assertInstanceOf(HandOverOrdered::class, $ordered);
        $this->assertSame([0, [0, 1, 2]], [$ordered->ordered, $ordered->unmatched]);
        $this->assertSame(0, $this->stored(PaymentMethod::class)->whereIn('handed_over_from_id', [$first->id, $second->id, $third->id])->count());
        $this->assertSame($jobs, $this->waiting(), 'Nothing was pushed.');
    }

    public function test_a_pair_given_again_with_another_token_takes_the_place_of_the_one_waiting(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->payments->savedMethod($person, $old, $this->card('4444', 7));
        $oldToken = $this->methods()->tokenOf($method);
        $wrong = 'fake-pm-succeeded-wrong'.bin2hex(random_bytes(3));
        $right = $this->held('4444', 7);

        $first = $this->methods()->orderHandOver($receiving, [['oldToken' => $oldToken, 'newToken' => $wrong]]);
        $again = $this->methods()->orderHandOver($receiving, [['oldToken' => $oldToken, 'newToken' => $wrong]]);
        $corrected = $this->methods()->orderHandOver($receiving, [['oldToken' => $oldToken, 'newToken' => $right]]);

        foreach ([$first, $again, $corrected] as $answer) {
            $this->assertInstanceOf(HandOverOrdered::class, $answer);
            $this->assertSame([1, []], [$answer->ordered, $answer->unmatched]);
        }
        $rows = $this->stored(PaymentMethod::class)->where('handed_over_from_id', $method->id)->orderBy('id')->get()->all();
        $this->assertCount(2, $rows, 'The same pair given again records nothing more.');
        $this->assertSame([PaymentsMethodEnd::Corrected, null], [$rows[0]->end_reason, $rows[1]->end_reason]);
        $this->assertSame($right, $this->methods()->tokenOf($rows[1]));
        $this->work();

        $saved = $this->methods()->savedFor($person);
        $this->assertSame([$rows[1]->id, '4444'], [$saved?->id, $saved?->last_four], 'The corrected token is the one used.');
    }

    public function test_a_hand_over_given_up_because_the_method_was_removed_meanwhile_removes_the_card_at_the_receiving_company(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $person = $this->people->person();
        $method = $this->payments->savedMethod($person, $old, $this->card('5555', 3));
        $newToken = $this->held('5555', 3);
        $this->provider->methods[$newToken] = $this->provider->handedOver[$newToken];
        $this->methods()->orderHandOver($receiving, [['oldToken' => $this->methods()->tokenOf($method), 'newToken' => $newToken]]);
        $this->methods()->remove($method);

        $this->work();

        $waiting = $this->stored(PaymentMethod::class)->where('handed_over_from_id', $method->id)->sole();
        $this->assertNotNull($waiting->ended_at);
        $this->assertNull($this->methods()->savedFor($person), 'The person removed their method, and no handed-over one takes its place.');
        $this->assertSame(PaymentsRemovalState::Done, $this->stored(MethodRemoval::class)->where('payment_method_id', $waiting->id)->sole()->state);
        $this->assertArrayNotHasKey($newToken, $this->provider->methods, 'The receiving company no longer holds the card.');
    }

    /**
     * A card the old company holds, whose charges succeed.
     *
     * @param  string  $lastFour  Its last four digits.
     * @param  int  $expiryMonth  The month it expires.
     */
    private function card(string $lastFour, int $expiryMonth): SavedPaymentMethod
    {
        $token = 'fake-pm-succeeded-'.bin2hex(random_bytes(4));

        return $this->provider->methods[$token] = new SavedPaymentMethod($token, PaymentMethodType::Card, 'Fake', $lastFour, $expiryMonth, $this->expiryYear());
    }

    /**
     * A new token the receiving company says it holds, with the hints it gives.
     *
     * @param  ?string  $lastFour  Its last four digits; null where the company gives none.
     * @param  ?int  $expiryMonth  The month it expires; null where the company gives none, and then no year either.
     * @param  PaymentMethodType  $type  Its type.
     */
    private function held(?string $lastFour, ?int $expiryMonth, PaymentMethodType $type = PaymentMethodType::Card): string
    {
        $token = 'fake-pm-succeeded-new'.bin2hex(random_bytes(4));
        $this->provider->handedOver[$token] = new SavedPaymentMethod($token, $type, 'Other', $lastFour, $expiryMonth, $expiryMonth === null ? null : $this->expiryYear());

        return $token;
    }

    /**
     * The year the test's cards expire: three years on.
     */
    private function expiryYear(): int
    {
        return (int) $this->app->make(ClockInterface::class)->now()->format('Y') + 3;
    }

    /**
     * The saved methods.
     */
    private function methods(): PaymentMethods
    {
        return $this->app->make(PaymentMethods::class);
    }
}
