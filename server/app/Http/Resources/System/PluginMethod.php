<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\Example;

/**
 * A method of a plugin interface (INT-19): its signature, its doc comment, the typed objects it
 * takes and answers, the refusals it may answer and the ability it needs.
 */
#[Example(['name' => 'charge', 'signature' => '(PaymentChargeRequest $request): PaymentCharge|Refusal', 'summary' => 'Charges a saved method.', 'takes' => ['PaymentChargeRequest'], 'answers' => ['PaymentCharge'], 'refusals' => ['declined'], 'ability' => null])]
final readonly class PluginMethod
{
    /**
     * @param  string  $name  Its name.
     * @param  string  $signature  Its parameters and its return type as PHP writes them, each class by its short name: `(PaymentChargeRequest $request): PaymentCharge|Refusal`.
     * @param  string  $summary  Its doc comment, as plain text, its paragraphs kept.
     * @param  list<string>  $takes  The short names of the typed objects among its parameters, as the list's objects name them.
     * @param  list<string>  $answers  The short names of the typed objects it answers, as the list's objects name them.
     * @param  list<string>  $refusals  The refusal codes its doc comment names, each once.
     * @param  ?string  $ability  The key of the ability a plugin declares for the method to be called; null where it needs none.
     */
    public function __construct(
        public string $name,
        public string $signature,
        public string $summary,
        public array $takes,
        public array $answers,
        public array $refusals,
        public ?string $ability,
    ) {}
}
