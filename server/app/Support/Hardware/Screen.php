<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\Catalogue\HardwareLayout;
use App\Support\IntegrationKeys\KeyText;

/**
 * What a piece of hardware is told to show while it waits (docs/design.md INT-14, R519, D38): the name of
 * a layout and a few named lines of words, which an admin types for it. It is the one place their shape
 * is checked, and it is for any type of hardware that has something to show.
 *
 * The layout is empty, or a letter followed by letters and digits, at most {@see LAYOUT_LENGTH}
 * characters; an empty layout with no values is nothing set, and the thing shows its own words. There
 * are at most {@see MOST_VALUES} values, each named as a layout is, and each one line of 1 to
 * {@see VALUE_LENGTH} characters with no control character, neither `<` nor `>`, and nothing that begins
 * as a secret this system makes, so that a key just made, still on the clipboard, is
 * not pasted onto a screen. Values with no layout are refused. The values keep the order they were given in.
 *
 * A type of hardware may state the layouts it draws (HW-9): for such a type the layout is one of them or
 * empty, and it takes no values ({@see faults()} given the type's layouts). Such a type may be told to show a
 * web page in place of a layout: its address, absolute, `https`, with a host, no user or password, at most
 * {@see URL_LENGTH} characters and no control character. A layout and an address are never both set, and a
 * type that states no layouts takes no address.
 *
 * For any other type the server knows no layout's name and reads no value to decide anything: the words are an admin's,
 * about the organization, and are shown to whoever stands near. Nothing of a person and nothing that is a
 * credential belongs there; a shape cannot tell those apart, so what it can show is refused here and the
 * rest is the admin's.
 */
final readonly class Screen
{
    /** The most characters a layout's name, or a value's name, has. */
    public const int LAYOUT_LENGTH = 32;

    /** The most values a screen has. */
    public const int MOST_VALUES = 8;

    /** The most characters a value has. */
    public const int VALUE_LENGTH = 100;

    /** What is wrong with a line that is not 1 to {@see VALUE_LENGTH} characters of text. */
    private const string LINE_LENGTH_FAULT = 'A line is 1 to 100 characters of text.';

    /** What is wrong with a layout that is not one of the type's own. */
    public const string NOT_ONE_OF_THE_TYPES = 'Choose one of this type\'s screens.';

    /** What is wrong with values sent for a type that states its layouts. */
    public const string TAKES_NO_WORDS = 'This screen takes no words.';

    /** The most characters a web page address has. */
    public const int URL_LENGTH = 2048;

    /** What is wrong with a layout and a web page address sent together. */
    public const string NOT_BOTH = 'Choose a screen or give a web page address, not both.';

    /** What is wrong with a web page address that is not `https`. */
    public const string NOT_HTTPS = 'A web page address begins with https://.';

    /** A layout's name, or a value's name: a letter followed by letters and digits. */
    private const string NAME_PATTERN = '/\A[A-Za-z][A-Za-z0-9]{0,31}\z/';

    /** One line of text with no control character, neither `<` nor `>`. */
    private const string VALUE_PATTERN = '/\A[^\p{Cc}<>]*\z/u';

    /**
     * How the texts this system makes as secrets begin: an integration key's. A value that begins so, in
     * any case and after any spaces, is refused.
     */
    private const array SECRET_STARTS = [KeyText::PREFIX];

    /**
     * @param  string  $layout  The layout's name; empty for none.
     * @param  array<string, string>  $values  Each value by its name, in the order given.
     * @param  ?string  $url  The web page address to show in place of a layout; null for none.
     *
     * @throws \InvalidArgumentException When they are not of the shape {@see faults()} holds them to.
     */
    public function __construct(
        public string $layout,
        public array $values,
        public ?string $url = null,
    ) {
        if (self::faults($layout, $values) !== [] || ($url !== null && ($layout !== '' || $values !== [] || self::urlFault($url) !== null))) {
            throw new \InvalidArgumentException('A screen is of the shape its check holds it to.');
        }
    }

    /**
     * Nothing set: no layout, no values and no web page.
     */
    public static function none(): self
    {
        return new self('', []);
    }

    /**
     * Whether a text is of the shape a layout's name has, not empty: a letter followed by letters and
     * digits, at most {@see LAYOUT_LENGTH} of them.
     *
     * @param  string  $name  The text.
     */
    public static function isName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * Whether nothing is set.
     */
    public function isNone(): bool
    {
        return $this->layout === '' && $this->values === [] && $this->url === null;
    }

    /**
     * What is wrong with a layout, its values and a web page address, each fault by the field it is about:
     * `layout`, `values`, `values.<name>` for the one value of that name, or `url`. Empty where nothing is.
     * For a type that states its layouts, the layout is one of them or empty, there are no values, and an
     * address is given only with no layout. A type that states none takes no address.
     *
     * @param  string  $layout  The layout's name as sent.
     * @param  array<array-key, mixed>  $values  The values as sent, by name.
     * @param  ?list<HardwareLayout>  $layouts  The layouts the hardware's type states; null for a type
     *                                          that states none.
     * @param  ?string  $url  The web page address as sent; null for none.
     * @return array<string, string> The faults in plain words, by field.
     */
    public static function faults(string $layout, array $values, ?array $layouts = null, ?string $url = null): array
    {
        if ($layouts !== null) {
            $faults = self::faultsAmong($layout, $values, $layouts);
            $urlFault = $url === null ? null : ($layout !== '' ? self::NOT_BOTH : self::urlFault($url));
            if ($urlFault !== null) {
                $faults['url'] = $urlFault;
            }

            return $faults;
        }
        $faults = $url === null ? [] : ['url' => 'This type of hardware shows no web page.'];
        if ($layout !== '' && preg_match(self::NAME_PATTERN, $layout) !== 1) {
            $faults['layout'] = 'A screen\'s name is a letter followed by letters and digits, at most '.self::LAYOUT_LENGTH.' of them.';
        }
        if ($values !== [] && $layout === '') {
            $faults['values'] = 'Words are shown on a named screen: give the screen\'s name, or send no words.';
        } elseif (count($values) > self::MOST_VALUES) {
            $faults['values'] = 'A screen shows at most '.self::MOST_VALUES.' lines.';
        }
        foreach ($values as $name => $value) {
            $fault = is_string($value) ? self::valueFault((string) $name, $value) : self::LINE_LENGTH_FAULT;
            if ($fault !== null) {
                $faults['values.'.$name] = $fault;
            }
        }

        return $faults;
    }

    /**
     * What is wrong with a layout and its values for a type that states its layouts.
     *
     * @param  string  $layout  The layout's name as sent.
     * @param  array<array-key, mixed>  $values  The values as sent.
     * @param  list<HardwareLayout>  $layouts  The layouts the type states.
     * @return array<string, string> The faults in plain words, by field.
     */
    private static function faultsAmong(string $layout, array $values, array $layouts): array
    {
        $faults = [];
        if ($layout !== '' && ! in_array(HardwareLayout::tryFrom($layout), $layouts, true)) {
            $faults['layout'] = self::NOT_ONE_OF_THE_TYPES;
        }
        if ($values !== []) {
            $faults['values'] = self::TAKES_NO_WORDS;
        }

        return $faults;
    }

    /**
     * What is wrong with a web page address; null where nothing is. It is absolute and parses as a URL, its
     * scheme is `https`, it has a host and no user or password, it is at most {@see URL_LENGTH} characters,
     * and it holds no control character.
     *
     * @param  string  $url  The address as sent.
     */
    public static function urlFault(string $url): ?string
    {
        if (mb_strlen($url) > self::URL_LENGTH) {
            return 'A web page address is at most 2,048 characters.';
        }
        if (preg_match('/\p{Cc}/u', $url) === 1 || preg_match('//u', $url) !== 1) {
            return 'A web page address is one line, with no control character.';
        }
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'])) {
            return 'A web page address is a whole address, such as https://example.org/news.';
        }
        if (strtolower($parts['scheme']) !== 'https') {
            return self::NOT_HTTPS;
        }
        if (($parts['host'] ?? '') === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return 'A web page address is a whole address, such as https://example.org/news.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'A web page address carries no user name or password.';
        }

        return null;
    }

    /**
     * What is wrong with one named value of text; null where nothing is.
     *
     * @param  string  $name  Its name.
     * @param  string  $value  It, as sent.
     */
    private static function valueFault(string $name, string $value): ?string
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            return 'A line\'s name is a letter followed by letters and digits, at most '.self::LAYOUT_LENGTH.' of them.';
        }
        if ($value === '' || mb_strlen($value) > self::VALUE_LENGTH) {
            return self::LINE_LENGTH_FAULT;
        }
        if (preg_match(self::VALUE_PATTERN, $value) !== 1) {
            return 'A line is one line of plain text, with no < or >.';
        }
        $start = strtolower(ltrim($value));
        foreach (self::SECRET_STARTS as $secretStart) {
            if (str_starts_with($start, $secretStart)) {
                return 'This looks like a key or a code, which never belongs on a screen.';
            }
        }

        return null;
    }
}
