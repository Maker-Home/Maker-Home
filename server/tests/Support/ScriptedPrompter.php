<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\Front\Prompter;

/**
 * A prompter that answers with the choices a test lined up, and records what it was asked.
 */
final class ScriptedPrompter implements Prompter
{
    /** @var list<array{label: string, options: array<string, string>}> */
    private array $asked = [];

    /**
     * @param  list<string>  $answers  The values to choose, in order.
     */
    public function __construct(private array $answers) {}

    /**
     * Record the question and choose the next lined-up value.
     *
     * @param  string  $label  The question.
     * @param  array<string, string>  $options  The value to return, to the line shown.
     *
     * @throws \LogicException When the test lined up no answer, or one that is not offered.
     */
    #[\Override]
    public function select(string $label, array $options): string
    {
        $this->asked[] = ['label' => $label, 'options' => $options];
        $answer = array_shift($this->answers) ?? throw new \LogicException("Nothing was lined up to answer '{$label}'.");
        if (! array_key_exists($answer, $options)) {
            throw new \LogicException("'{$answer}' is not offered by '{$label}'.");
        }

        return $answer;
    }

    /**
     * Every question asked, in order.
     *
     * @return list<array{label: string, options: array<string, string>}>
     */
    public function asked(): array
    {
        return $this->asked;
    }
}
