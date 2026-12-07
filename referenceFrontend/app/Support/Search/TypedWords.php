<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * The words typed into a search box, as the field `search` of the page's address carries them, or of the
 * body of a POST that the kit's combobox sends as a person types (<x-combobox>), with the spaces around
 * them taken off. Fewer than two characters are too few to ask the server about, as
 * the server's own bound says, and the page says so without asking. What is longer than the server
 * takes is sent, and the server's refusal says what to change.
 */
final readonly class TypedWords
{
    /** The field of the address that carries the words, as the API names it. */
    public const string FIELD = 'search';

    /** The fewest characters a search is asked with. */
    public const int FEWEST = 2;

    /**
     * @param  string  $text  The words, trimmed; empty where none were typed.
     */
    public function __construct(public string $text) {}

    /**
     * The words a request carries.
     *
     * @param  Request  $request  The request.
     */
    public static function from(Request $request): self
    {
        return new self(trim(FormInput::query($request, self::FIELD) ?? ''));
    }

    /**
     * The words a request carries in its address, or in its body where it is a POST.
     *
     * @param  Request  $request  The request.
     */
    public static function sent(Request $request): self
    {
        return $request->isMethod('POST') ? new self(trim(FormInput::text($request, self::FIELD))) : self::from($request);
    }

    /**
     * Whether nothing was typed.
     */
    public function none(): bool
    {
        return $this->text === '';
    }

    /**
     * Whether something was typed, but too little to search for.
     */
    public function tooShort(): bool
    {
        return ! $this->none() && mb_strlen($this->text, 'UTF-8') < self::FEWEST;
    }

    /**
     * Whether the words are enough to ask the server about.
     */
    public function askable(): bool
    {
        return mb_strlen($this->text, 'UTF-8') >= self::FEWEST;
    }
}
