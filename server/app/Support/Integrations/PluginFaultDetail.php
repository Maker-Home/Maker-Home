<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Services\Integrations\PluginFaults;
use App\Support\Database\DatabaseFailure;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;

/**
 * The technical detail of a plugin fault (INT-11, LOG-3): the throw behind it, one fact on each line, with
 * every address stripped of its query string and fragment and every secret masked.
 *
 * The lines are the throw's class and message, each cause down its chain with its class and its message
 * where that differs from the line above, the method and address of the call out a cause names, and the
 * time limit the call had. Only a request's method and address are read, never a header or a body. A
 * database failure's message is the description {@see DatabaseFailure} gives, which holds no value. An id
 * of a record at the outside system in an address's path is kept, as LOG-3 keeps an id; a query string,
 * where a filter would name a person, goes whole.
 */
final class PluginFaultDetail
{
    /** How many causes down the chain are written. */
    private const int CAUSE_LIMIT = 5;

    /** What a masked value is written as. */
    private const string MASK = '***';

    /** An address: a scheme, `://`, and what follows up to whitespace, a quote or a closing bracket. */
    private const string ADDRESS = '~\b[a-z][a-z0-9+.\-]*://[^\s"\'<>)\]}]*~i';

    /** The words that make a key's value a secret, case aside. */
    private const string SECRET_KEY = '(?<![\w.\-])[\w.\-]*?(?:token|secret|password|passwd|apikey|api_key|api-key|authorization|credential|signature|cookie|session)[\w.\-]*';

    /** A key's value: up to the next `&`, whitespace, comma, quote or closing bracket. */
    private const string VALUE = '[^&\s,"\')\]}]+';

    /**
     * The detail of a throw.
     *
     * @param  int  $limitSeconds  The time limit the call had, in seconds.
     * @return string At most {@see PluginFaults::DETAIL_MAX_LENGTH} characters.
     */
    public static function of(\Throwable $thrown, int $limitSeconds): string
    {
        $message = self::message($thrown);
        $lines = [self::line($thrown::class, $message)];
        $call = self::call($thrown);
        $cause = $thrown->getPrevious();
        for ($causes = 0; $cause !== null && $causes < self::CAUSE_LIMIT; $causes++) {
            $own = self::message($cause);
            $lines[] = 'Caused by '.($own === $message ? $cause::class : self::line($cause::class, $own));
            $call ??= self::call($cause);
            $message = $own;
            $cause = $cause->getPrevious();
        }
        if ($call !== null) {
            $lines[] = 'Call: '.$call;
        }
        $lines[] = 'Limit: '.$limitSeconds.($limitSeconds === 1 ? ' second' : ' seconds');

        return mb_substr(implode("\n", $lines), 0, PluginFaults::DETAIL_MAX_LENGTH);
    }

    /**
     * A text with every address stripped of its query string and fragment and its userinfo masked, every
     * credential and secret masked, and every control character but a newline made a space.
     */
    public static function stripped(string $text): string
    {
        $text = (string) preg_replace_callback(self::ADDRESS, static function (array $address): string {
            $kept = (string) preg_replace('~[?#].*$~s', '', $address[0]);

            return (string) preg_replace('~^([a-z][a-z0-9+.\-]*://)[^/@]*@~i', '$1'.self::MASK.'@', $kept);
        }, $text);
        $text = (string) preg_replace('~\b(Authorization:)\s*(?:(?:Bearer|Basic)\s+)?[^\s"\']+~i', '$1 '.self::MASK, $text);
        $text = (string) preg_replace('~\b(Bearer|Basic)\s+(?!\*\*\*)[^\s"\']+~i', '$1 '.self::MASK, $text);
        $key = self::SECRET_KEY;
        $value = self::VALUE;
        $text = (string) preg_replace('~("'.$key.'"\s*:\s*")[^"]*"~i', '$1'.self::MASK.'"', $text);
        $text = (string) preg_replace('~('.$key.'\s*=>\s*["\']?)'.$value.'~i', '$1'.self::MASK, $text);
        $text = (string) preg_replace('~('.$key.'=(?!>)["\']?)'.$value.'~i', '$1'.self::MASK, $text);
        $text = (string) preg_replace('~('.$key.'"?\s*:\s*["\']?)'.$value.'~i', '$1'.self::MASK, $text);

        return (string) preg_replace('~[^\P{Cc}\n]+~u', ' ', $text);
    }

    /** A throw's message, stripped: a database failure's as {@see DatabaseFailure} describes it. */
    private static function message(\Throwable $thrown): string
    {
        return self::stripped(DatabaseFailure::describe($thrown));
    }

    /** A line of a class and its message; the class alone where the message is empty. */
    private static function line(string $class, string $message): string
    {
        return $message === '' ? $class : $class.': '.$message;
    }

    /** The method and stripped address of the request a throw was for; null where it names none. */
    private static function call(\Throwable $thrown): ?string
    {
        if (! $thrown instanceof RequestExceptionInterface && ! $thrown instanceof NetworkExceptionInterface) {
            return null;
        }
        $request = $thrown->getRequest();

        return $request->getMethod().' '.self::stripped((string) $request->getUri());
    }
}
