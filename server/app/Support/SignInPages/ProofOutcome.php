<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Models\SignIn\FreshProof;
use App\Services\SignInPages\ProofGiving;
use App\Support\Refusal;

/**
 * What a step of giving a fresh proof answers (docs/design.md SEC-59, R270), from {@see ProofGiving}:
 * the proof, still waiting or now given, or the refusal that says why it was not given; and beside it
 * the address the server's page sends the browser to next. The page goes to the address, back to its own
 * form with the refusal's words where the outcome says so; an operation answers the proof or the refusal
 * and reads no address.
 */
final readonly class ProofOutcome
{
    /**
     * @param  FreshProof|Refusal  $answer  The proof, waiting or given, or why it was not given.
     * @param  ?string  $next  Where the server's page sends the browser; null where a page draws itself, or
     *                         where a proof given has no address to go back to.
     * @param  bool  $back  Whether the page sends the browser back to its form with the refusal's words.
     */
    private function __construct(
        public FreshProof|Refusal $answer,
        public ?string $next,
        public bool $back,
    ) {}

    /**
     * A proof that waits to be given here.
     *
     * @param  FreshProof  $proof  The proof.
     * @param  ?string  $next  Where the page goes on to; null where it draws itself.
     */
    public static function waiting(FreshProof $proof, ?string $next = null): self
    {
        return new self($proof, $next, false);
    }

    /**
     * A proof given, now or by a press moments ago.
     *
     * @param  FreshProof  $proof  The proof, given.
     * @param  ?string  $next  The client's address with its state; null for a proof asked with none.
     */
    public static function given(FreshProof $proof, ?string $next): self
    {
        return new self($proof, $next, false);
    }

    /**
     * A refusal on which the page goes on to another address: the step, the client, or the page that
     * says a link does not work.
     *
     * @param  Refusal  $refusal  Why nothing was given.
     * @param  string  $next  Where the page goes.
     */
    public static function onTo(Refusal $refusal, string $next): self
    {
        return new self($refusal, $next, false);
    }

    /**
     * A refusal of what was typed, on which the page goes back to its form with the refusal's words.
     *
     * @param  Refusal  $refusal  What was wrong, by field.
     * @param  string  $form  The form's page.
     */
    public static function back(Refusal $refusal, string $form): self
    {
        return new self($refusal, $form, true);
    }

    /**
     * Whether the proof is given.
     */
    public function isGiven(): bool
    {
        return $this->answer instanceof FreshProof && $this->answer->given_at !== null;
    }
}
