<?php

declare(strict_types=1);

namespace App\Support\Dev;

use App\Support\SignIn\ReturnAddress;
use Illuminate\Contracts\Config\Repository;

/**
 * The development site as the server's configuration describes it (dev/README.md): the reference
 * frontend on HTTPS port 8191 and the server on 8192, told apart by port, and the addresses of this
 * machine the site is reached by when they are set.
 *
 * The first address comes from MH_DEV_ADDRESS, one of the two variables Docker Compose reads for
 * compose.override.yml, by way of the server's own address, which that file builds as
 * `https://<address>:8192` when it is set and `https://server.localhost:8192` when it is not. So the
 * server's configuration holds it once and nothing here reads the variable itself; outside the stack,
 * where the server's address is another, there is no address. The second, MH_DEV_SECOND_ADDRESS, is given
 * to the server's container as it is (config `app.development.second_address`). It is used only beside
 * the first and when it is another IPv4 address of this machine; the server's own address stays the
 * first. Set alone, Compose still publishes the web ports on it, and the web server refuses to start
 * (dev/webCertificate.sh), so it is refused here too, with a line that says why.
 *
 * An address is used for signing in only where the server's own rule for a return address allows it
 * ({@see ReturnAddress}, R62), which refuses a loopback IP address. The sample admin signs in with a
 * password everyone knows (D192), which is acceptable only while nothing outside the machine reaches the
 * site, so the commands a developer runs against the site say so when it does ({@see self::notices()}).
 */
final readonly class DevelopmentSite
{
    /** The reference frontend's name on this machine. */
    public const string FRONTEND_HOST = 'frontend.localhost';

    /** The reference frontend's HTTPS port, on the host and in the web server's container. */
    public const int FRONTEND_PORT = 8191;

    /** The server's HTTPS port, on the host and in the web server's container. */
    public const int SERVER_PORT = 8192;

    /** The path on a frontend its sign-in comes back to. */
    public const string SIGN_IN_RETURN_PATH = '/signIn/return';

    /** The variable that names the first address. */
    private const string FIRST = 'MH_DEV_ADDRESS';

    /** The variable that names the second address. */
    private const string SECOND = 'MH_DEV_SECOND_ADDRESS';

    /**
     * @param  Repository  $config  The server's own address, and the second address given.
     */
    public function __construct(private Repository $config) {}

    /**
     * The first address the site is reached by: the host of the server's own address, where that is an
     * IPv4 address.
     *
     * @return ?string Null when the server's address is a name, or not an address at all.
     */
    public function address(): ?string
    {
        $address = $this->config->get('app.url');
        $host = is_string($address) ? parse_url($address, PHP_URL_HOST) : null;

        return is_string($host) && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $host : null;
    }

    /**
     * The second address the web ports are published on: the one given, where the first is set and it is
     * another IPv4 address of this machine.
     *
     * @return ?string Null when none is given, it is given alone, it is not such an address, or it is the
     *                 first again.
     */
    public function secondAddress(): ?string
    {
        $second = $this->givenSecondAddress();
        $first = $this->address();

        return $second !== null && $first !== null && self::isAddress($second) && $second !== $first ? $second : null;
    }

    /**
     * The first address, where a sign-in can return to it: one the server's rule for a return address
     * allows.
     *
     * @return ?string Null when there is no address, or it is a loopback one.
     */
    public function signInAddress(): ?string
    {
        return self::signInAllowed($this->address());
    }

    /**
     * Every address a sign-in can return to, the first before the second: those the samples register the
     * development frontend's return addresses at.
     *
     * @return list<string> Empty when no address is set, or none can be signed in at.
     */
    public function signInAddresses(): array
    {
        return array_values(array_filter([$this->signInAddress(), self::signInAllowed($this->secondAddress())], static fn (?string $address): bool => $address !== null));
    }

    /**
     * The frontend's origin a sign-in is walked from first: at the first address where one can be signed
     * in at, at its name on this machine otherwise.
     */
    public function frontendOrigin(): string
    {
        return self::frontendOriginAt($this->signInAddress() ?? self::FRONTEND_HOST);
    }

    /**
     * Each frontend origin a sign-in can be walked from: {@see self::frontendOrigin()}, then the second
     * address where one can be signed in at.
     *
     * @return non-empty-list<string>
     */
    public function frontendOrigins(): array
    {
        $second = self::signInAllowed($this->secondAddress());

        return $second === null ? [$this->frontendOrigin()] : [$this->frontendOrigin(), self::frontendOriginAt($second)];
    }

    /**
     * The frontend's origin at a host: its HTTPS port there.
     *
     * @param  string  $host  A name or an IPv4 address.
     */
    public static function frontendOriginAt(string $host): string
    {
        return 'https://'.$host.':'.self::FRONTEND_PORT;
    }

    /**
     * The address the frontend's sign-in comes back to at a host.
     *
     * @param  string  $host  A name or an IPv4 address.
     */
    public static function frontendReturnAddress(string $host): string
    {
        return self::frontendOriginAt($host).self::SIGN_IN_RETURN_PATH;
    }

    /**
     * The lines a command against the development site prints about the addresses, each one warning: that
     * the site is reached from other machines with the sample admin's password known to everyone, naming
     * each address it is reached by; that an address is a loopback one, which cannot be used for signing
     * in; and that the second is given alone or is not an address, so the web server does not start.
     *
     * @return list<string> Empty when no address is set.
     */
    public function notices(): array
    {
        $first = $this->address();
        $given = $this->givenSecondAddress();
        $second = $this->secondAddress();
        $reached = array_filter([self::FIRST => $this->signInAddress(), self::SECOND => self::signInAllowed($second)], static fn (?string $address): bool => $address !== null);
        $lines = [];
        if ($reached !== []) {
            $named = implode(' and ', array_map(static fn (string $name, string $address): string => "{$name} is {$address}", array_keys($reached), $reached));
            $lines[] = "The development site is reached from other machines ({$named}), and the sample admin's password is known to everyone.";
        }
        if ($first !== null && $this->signInAddress() === null) {
            $lines[] = self::loopback(self::FIRST, $first);
        }
        if ($given !== null && $first === null) {
            $lines[] = self::SECOND." is {$given}, but it is used only beside ".self::FIRST.', which is not set, so the web server does not start: set '.self::FIRST.' too, or take '.self::SECOND.' out.';
        } elseif ($given !== null && ! self::isAddress($given)) {
            $lines[] = self::SECOND." is an IPv4 address of this machine, such as 192.0.2.1, not \"{$given}\", so the web server does not start.";
        } elseif ($second !== null && self::signInAllowed($second) === null) {
            $lines[] = self::loopback(self::SECOND, $second);
        }

        return $lines;
    }

    /**
     * The second address as it is given, without space around it.
     *
     * @return ?string Null when it is not given, or empty.
     */
    private function givenSecondAddress(): ?string
    {
        $given = $this->config->get('app.development.second_address');
        $given = is_string($given) ? trim($given) : '';

        return $given === '' ? null : $given;
    }

    /**
     * Whether a value is an IPv4 address the web ports can be published on, as the web server's
     * certificate script holds it: dotted, and not every address.
     *
     * @param  string  $value  The value given.
     */
    private static function isAddress(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $value !== '0.0.0.0';
    }

    /**
     * An address, where a sign-in can return to it.
     *
     * @param  ?string  $address  An IPv4 address, or null.
     * @return ?string Null when it is null or the server's rule for a return address refuses it.
     */
    private static function signInAllowed(?string $address): ?string
    {
        return $address !== null && ReturnAddress::refusal(self::frontendReturnAddress($address)) === null ? $address : null;
    }

    /**
     * The line that says an address is a loopback one.
     *
     * @param  string  $variable  The variable that names it.
     * @param  string  $address  The address.
     */
    private static function loopback(string $variable, string $address): string
    {
        return "{$variable} is {$address}, a loopback address, which cannot be used for signing in.";
    }
}
