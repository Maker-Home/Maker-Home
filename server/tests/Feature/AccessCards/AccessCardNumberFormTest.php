<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Models\AccessCards\AccessCard;
use App\Services\AccessCards\AccessCardNumbers;
use App\Support\AccessCards\AccessCardNumber;

/**
 * A card's number is brought to one form before it is digested (docs/design.md ACC-4, ACC-6): its leading
 * zeros are dropped, one of zeros alone becoming `0`, and its letters are read as capitals, and nothing
 * else of it changes. So a number that differs from an assigned card's only by its leading zeros or the
 * case of its letters is that card: assigning it to another person, or replacing a card with it, is
 * refused as the card assigned already is. The number kept encrypted stays exactly as it was typed.
 */
final class AccessCardNumberFormTest extends AccessCardsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_leading_zeros_and_the_case_of_letters_give_one_digest_and_nothing_else_does(): void
    {
        $numbers = $this->app->make(AccessCardNumbers::class);

        $same = [
            ['0000510001', '510001'],
            ['0510001', '000000510001'],
            ['ab12', 'AB12'],
            ['00aB12', 'Ab12'],
            ['0', '0000'],
            ['00', '0'],
            [str_repeat('0', 3).str_repeat('ab', 30).'c', str_repeat('AB', 30).'C'],
        ];
        foreach ($same as $n => [$one, $other]) {
            $this->assertSame($numbers->digestOf($one), $numbers->digestOf($other), "Pair {$n} is one card.");
        }
        $different = [
            ['510001', '5100010'],
            ['510001', '5010001'],
            ['510001', ' 510001'],
            ['ab12', 'ab13'],
            ['0', ''],
            ['10', '1'],
        ];
        foreach ($different as $n => [$one, $other]) {
            $this->assertNotSame($numbers->digestOf($one), $numbers->digestOf($other), "Pair {$n} is two cards.");
        }
        $number = AccessCardNumber::parse('0000ab12');
        $this->assertNotNull($number);
        $this->assertSame($numbers->digestOf('AB12'), $numbers->digest($number), 'An assigned number is digested in the same one place.');
    }

    public function test_a_facility_code_and_card_number_is_the_facility_then_the_card_in_five_digits_as_a_reader_sends_it(): void
    {
        $numbers = $this->app->make(AccessCardNumbers::class);

        $this->assertSame('12345678', AccessCardNumber::parse('123-45678')?->text());
        $this->assertSame('12304567', AccessCardNumber::parse('123 4567')?->text());
        $this->assertSame('9900012', AccessCardNumber::parse('99-12')?->text());
        $this->assertSame($numbers->digestOf('12345678'), $numbers->digestOf('123-45678'), 'A scan that types the dash is the same card.');
        $this->assertNull(AccessCardNumber::parse('300-45678'), 'No 26-bit card has a facility code above 255.');
        $this->assertNull(AccessCardNumber::parse('99-123456'), 'No 26-bit card has a card number above 65535.');
        $this->assertNull(AccessCardNumber::parse('123-45678 '));
    }

    public function test_a_number_that_differs_only_by_leading_zeros_or_case_is_refused_to_another_person_and_as_a_replacement(): void
    {
        $admin = $this->cardAdmin();
        $base = 'q'.strtolower($this->newNumber());
        $holder = $this->people->person();
        $this->cardOf($holder, '000'.$base);
        $other = $this->people->person();
        $lost = $this->cardOf($other);

        foreach (['without its zeros' => $base, 'in capitals' => '000'.strtoupper($base), 'with more zeros' => '00000'.strtoupper($base)] as $as => $number) {
            $this->callOperation('POST', $this->cardsOf($other), ['number' => $number], $admin['headers'])
                ->assertStatus(409)->assertJsonPath('error.code', 'accessCardTaken')->assertJsonPath('error.message', 'This card is assigned already. Unassign it first, or use another card.');
            $this->callOperation('POST', $this->cardsOf($other), ['number' => $number, 'replacementFor' => $lost->public_id], $admin['headers'])
                ->assertStatus(409)->assertJsonPath('error.code', 'accessCardTaken');
            $this->assertNull($this->stored(AccessCard::class)->whereKey($lost->id)->value('unassigned_at'), "Replacing with the number {$as} unassigns nothing.");
        }
        $this->assertSame(1, $this->stored(AccessCard::class)->where('person_id', $other->id)->count(), 'Nothing was assigned to the other person.');
    }

    public function test_the_number_kept_encrypted_is_the_number_as_it_was_typed(): void
    {
        $typed = '00'.$this->newNumber();
        $card = $this->cardOf($this->people->person(), $typed);

        $this->assertSame($typed, $this->app->make(AccessCardNumbers::class)->numberOf($this->stored(AccessCard::class)->whereKey($card->id)->sole())->text());
    }
}
