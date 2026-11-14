<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Contracts\SettingsReader;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * The security contact, published at the address the standard for it names, `/.well-known/security.txt`
 * (docs/design.md SEC-31, RFC 9116): where a person who finds a problem with the system's security
 * reports it, from the setting `securityContact`. Not an operation of the API.
 *
 * The file is made from the setting each time it is asked for, so it says `Expires` a fixed time ahead
 * of the moment it is read, and a changed contact is published at once. While no contact is set the
 * address is not found: a file with no contact is not one the standard allows.
 */
final readonly class SecurityContactFile
{
    /** Where the file is served. */
    public const string ADDRESS = '/.well-known/security.txt';

    /** How far ahead of the moment it is read the file says it expires, in days: well inside the year the standard allows. */
    private const int EXPIRES_AFTER_DAYS = 30;

    /**
     * @param  SettingsReader  $settings  The contact.
     * @param  ClockInterface  $clock  The time.
     */
    public function __construct(
        private SettingsReader $settings,
        private ClockInterface $clock,
    ) {}

    /**
     * The file, or not found while no contact is set.
     */
    public function __invoke(): Response
    {
        $contact = SystemSettings::contactAddress($this->settings->text(SystemSettings::SECURITY_CONTACT));
        if ($contact === null) {
            return new Response("No security contact is published.\n", 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $expires = CarbonImmutable::instance($this->clock->now())->utc()->addDays(self::EXPIRES_AFTER_DAYS)->startOfSecond();

        return new Response("Contact: {$contact}\nExpires: {$expires->format('Y-m-d\TH:i:s\Z')}\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
