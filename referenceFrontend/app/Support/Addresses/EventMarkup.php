<?php

declare(strict_types=1);

namespace App\Support\Addresses;

use App\ApiClient\Money;
use App\ApiClient\Organization;
use App\ApiClient\PostalAddress;
use App\ApiClient\PricingLevel;
use App\ApiClient\ProgramAudience;
use App\ApiClient\Session;
use App\ApiClient\SessionPlaceType;
use App\ApiClient\SessionRegistration;
use App\ApiClient\SessionSeatsStatus;
use App\Support\Admin\MoneyAmount;
use App\Support\Kit\PictureUrl;
use App\Support\Sessions\PricingLevelChoices;
use Illuminate\Support\HtmlString;

/**
 * A session's Event markup (docs/design.md POR-24; docs/codingStandards.md, Pages, the page shell), the
 * schema.org Event that a search engine reads from the session's own page, built as Google's guidance for
 * events lists its properties (docs/design.md section 21).
 *
 * Only a session anyone may come to has it: one answered whole, for everyone, not private, at a place, where
 * people register here or simply come. A session for members, which needs a membership before a seat is
 * bought, is not eligible, nor is one held online, since the guidance takes only events at a physical place.
 *
 * Its properties: the name; the start and the end in the organization's time zone with their offset from UTC; the status, scheduled or
 * canceled, a canceled session keeping its start; the place, the organization's name and its postal address
 * for a session in one of its areas, or the place the session names; the description as plain text; the
 * picture where it has one; the offer, its price as the least a visitor pays for a seat with its materials,
 * nothing for a session people simply come to, its currency, the session's canonical address and whether
 * seats are left; and the organizer, the organization's name and the frontend's home.
 */
final class EventMarkup
{
    /** The vocabulary the markup is written in. */
    private const string SCHEMA = 'https://schema.org';

    /**
     * The markup, or null where the session is not eligible.
     *
     * @param  Session  $session  The session, as readSession answers a visitor.
     * @param  Organization|null  $organization  The organization, as readOrganization answers it; null where it could not be read, when the session has no markup.
     * @param  string  $url  The session's canonical address.
     * @param  string  $home  The frontend's home, whole, which a picture's path is joined to.
     * @return array<string, mixed>|null
     */
    public static function of(Session $session, ?Organization $organization, string $url, string $home): ?array
    {
        $location = $organization === null ? null : self::location($session, $organization);
        if (! self::eligible($session) || $organization === null || $location === null) {
            return null;
        }
        $zone = self::zone($organization);
        $picture = PictureUrl::of($session->picture?->url, true);
        $description = trim($session->descriptionText ?? '');

        return array_filter([
            '@context' => self::SCHEMA,
            '@type' => 'Event',
            'name' => $session->title,
            'startDate' => $session->startsAt->setTimezone($zone)->format(\DateTimeInterface::ATOM),
            'endDate' => $session->endsAt->setTimezone($zone)->format(\DateTimeInterface::ATOM),
            'eventStatus' => self::SCHEMA.'/'.($session->cancellation === null ? 'EventScheduled' : 'EventCancelled'),
            'eventAttendanceMode' => self::SCHEMA.'/OfflineEventAttendanceMode',
            'location' => $location,
            'description' => $description === '' ? null : $description,
            'image' => $picture === null ? null : [rtrim($home, '/').$picture],
            'offers' => [
                '@type' => 'Offer',
                ...self::price($session, $organization),
                'url' => $url,
                'availability' => self::SCHEMA.'/'.(self::full($session) ? 'SoldOut' : 'InStock'),
            ],
            'organizer' => ['@type' => 'Organization', 'name' => $organization->name, 'url' => $home],
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The markup as the one JSON-LD block's text, which no character of the session's own can end or break
     * out of: every `<`, `>`, `&` and quote is written as its escape.
     *
     * @param  array<string, mixed>  $markup  The markup.
     */
    public static function json(array $markup): HtmlString
    {
        return new HtmlString(json_encode($markup, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR));
    }

    /**
     * Whether anyone may come: answered whole, for everyone, not private, and registering here or simply coming.
     *
     * @param  Session  $session  The session.
     */
    private static function eligible(Session $session): bool
    {
        return $session->whole
            && $session->private !== true
            && $session->whoCanCome->audience === ProgramAudience::Everyone
            && in_array($session->registration, [SessionRegistration::Here, SessionRegistration::None], true);
    }

    /**
     * The place: the organization's for a session in one of its areas, the session's own where it is held
     * elsewhere, its words alone standing as the address where it has no structured one; null for one held online or
     * with no place.
     *
     * @param  Session  $session  The session.
     * @param  Organization  $organization  The organization.
     * @return array<string, mixed>|null
     */
    private static function location(Session $session, Organization $organization): ?array
    {
        $place = $session->place;
        if ($place === null || $place->type === SessionPlaceType::Online) {
            return null;
        }
        if ($place->type === SessionPlaceType::Elsewhere) {
            if ($place->address === null) {
                return $place->words === null ? null : ['@type' => 'Place', 'name' => $place->words, 'address' => ['@type' => 'PostalAddress', 'streetAddress' => $place->words]];
            }

            return ['@type' => 'Place', 'name' => $place->words ?? $place->address->lines[0] ?? $organization->name, 'address' => self::address($place->address)];
        }
        $lines = array_values(array_filter($organization->postalAddress, static fn (string $line): bool => trim($line) !== ''));

        return $lines === [] ? null : ['@type' => 'Place', 'name' => $organization->name, 'address' => ['@type' => 'PostalAddress', 'streetAddress' => implode(', ', $lines)]];
    }

    /**
     * A postal address with its parts.
     *
     * @param  PostalAddress  $address  The address.
     * @return array<string, string>
     */
    private static function address(PostalAddress $address): array
    {
        return array_filter([
            '@type' => 'PostalAddress',
            'streetAddress' => implode(', ', $address->lines),
            'addressLocality' => $address->city,
            'addressRegion' => $address->region,
            'postalCode' => $address->postalCode,
            'addressCountry' => $address->country,
        ], static fn (string $part): bool => $part !== '');
    }

    /**
     * The price and its currency: the least a visitor pays for a seat with its materials, or nothing for a
     * session people simply come to.
     *
     * @param  Session  $session  The session.
     * @param  Organization  $organization  The organization, whose currency a free session is counted in.
     * @return array{price: string, priceCurrency: string}
     */
    private static function price(Session $session, Organization $organization): array
    {
        $money = $session->registration === SessionRegistration::None ? null : ($session->lowestPrice ?? PricingLevelChoices::first($session)?->nonmemberPrice);
        $money ??= new Money(0, $organization->currency);

        return ['price' => MoneyAmount::typed($money->amount, $money->currency), 'priceCurrency' => $money->currency];
    }

    /**
     * Whether no seat is left: the seats say it is full, or every level is sold out.
     *
     * @param  Session  $session  The session.
     */
    private static function full(Session $session): bool
    {
        $offered = PricingLevelChoices::offered($session);

        return $session->seats?->status === SessionSeatsStatus::Full
            || ($offered !== [] && array_all($offered, static fn (PricingLevel $level): bool => $level->soldOut === true));
    }

    /**
     * The organization's time zone, or UTC where its name is not one.
     *
     * @param  Organization  $organization  The organization.
     */
    private static function zone(Organization $organization): \DateTimeZone
    {
        try {
            return new \DateTimeZone($organization->timeZone);
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }
}
