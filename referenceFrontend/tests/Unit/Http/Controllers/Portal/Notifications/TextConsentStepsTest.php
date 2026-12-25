<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controllers\Portal\Notifications;

use App\Http\Controllers\Portal\Notifications\TextConsentSteps;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * The steps of the text consent form, read from what the session keeps: the first step with nothing kept, a code sent,
 * a number confirmed, a number changed on the record since, and a step kept in a shape it does not know.
 */
final class TextConsentStepsTest extends TestCase
{
    /** The number on the record. */
    private const string PHONE = '+15555550100';

    /** The browser's session. */
    private Store $session;

    /** The steps, over that session. */
    private TextConsentSteps $steps;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Store('test', new ArraySessionHandler(10));
        $this->steps = new TextConsentSteps($this->session);
    }

    public function test_with_nothing_kept_the_form_is_at_its_first_step(): void
    {
        $this->assertSame(TextConsentSteps::START, $this->steps->stepFor(self::PHONE));
        $this->assertNull($this->steps->textedTo(self::PHONE));
    }

    public function test_a_code_sent_asks_for_it_and_names_the_number_it_went_to(): void
    {
        $this->steps->codeSent(self::PHONE, '+1 555 555 0100');

        $this->assertSame(TextConsentSteps::CODE, $this->steps->stepFor(self::PHONE));
        $this->assertSame('+1 555 555 0100', $this->steps->textedTo(self::PHONE));
    }

    public function test_a_number_confirmed_goes_on_to_the_wording(): void
    {
        $this->steps->codeSent(self::PHONE, self::PHONE);
        $this->steps->confirmed(self::PHONE);

        $this->assertSame(TextConsentSteps::WORDING, $this->steps->stepFor(self::PHONE));
    }

    public function test_a_number_changed_on_the_record_since_starts_again(): void
    {
        $this->steps->confirmed(self::PHONE);

        $this->assertSame(TextConsentSteps::START, $this->steps->stepFor('+15555550111'));
        $this->assertNull($this->steps->textedTo('+15555550111'));
    }

    public function test_forgotten_the_form_starts_again(): void
    {
        $this->steps->codeSent(self::PHONE, self::PHONE);
        $this->steps->forget();

        $this->assertSame(TextConsentSteps::START, $this->steps->stepFor(self::PHONE));
    }

    public function test_a_step_kept_in_a_shape_it_does_not_know_is_the_first(): void
    {
        $this->session->put('portal.textConsent', ['phone' => self::PHONE, 'step' => 'other']);

        $this->assertSame(TextConsentSteps::START, $this->steps->stepFor(self::PHONE));
    }
}
