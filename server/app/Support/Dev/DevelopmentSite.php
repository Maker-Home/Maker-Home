<?php

declare(strict_types=1);

namespace App\Support\Dev;

use App\Support\SignIn\ReturnAddress;
use Illuminate\Contracts\Config\Repository;

/**
 * The development site as the server's configuration describes it (dev/README.md): the reference
 * frontend on HTTPS port 8191 and the server on 8192, told apart by port, and the address of this machine
 * the site is reached by when one is set.
 *
 * The address comes from the one variable Docker Compose reads for compose.override.yml, MH_DEV_ADDRESS,
 * by way of the server's own address, which that file builds as `https://<address>:8192` when it is set
 * and `https://server.localhost:8192` when it is not. So the server's configuration holds it once and
 * nothing here reads the variable itself; outside the stack, where the server's address is another,
 * there is no address.
 *
 * An address is used for signing in only where the server's own rule for a return address allows it
 * ({@see ReturnAddress}, R62), which refuses a loopback IP address. The sample admin signs in with a
 * password everyone knows (D192), which is acceptable only while nothing outside the machine reaches the
 * site, so the commands a developer runs against the site say so when it does ({@see self::notice()}).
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

    /**
     * @param  Repository  $config  The server's own address.
     */
    public function __construct(private Repository $config) {}

    /**
     * The address the site is reached by: the host of the server's own address, where that is an IPv4
     * address.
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
     * The address the site is reached by, where a sign-in can return to it: one the server's rule for a
     * return address allows.
     *
     * @return ?string Null when there is no address, or it is a loopback one.
     */
    public function signInAddress(): ?string
    {
        $address = $this->address();

        return $address !== null && ReturnAddress::refusal(self::frontendReturnAddress($address)) === null ? $address : null;
    }

    /**
     * The frontend's origin a sign-in is walked from: at the address where one can be signed in at, at
     * its name on this machine otherwise.
     */
    public function frontendOrigin(): string
    {
        return self::frontendOriginAt($this->signInAddress() ?? self::FRONTEND_HOST);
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
     * The one line a command against the development site prints about the address: that the site is
     * reached from other machines with the sample admin's password known to everyone, or that a loopback
     * address cannot be used for signing in.
     *
     * @return ?string Null when no address is set.
     */
    public function notice(): ?string
    {
        $address = $this->address();
        if ($address === null) {
            return null;
        }
        if ($this->signInAddress() === null) {
            return "MH_DEV_ADDRESS is {$address}, a loopback address, which cannot be used for signing in.";
        }

        return "The development site is reached from other machines (MH_DEV_ADDRESS is {$address}), and the sample admin's password is known to everyone.";
    }
}
