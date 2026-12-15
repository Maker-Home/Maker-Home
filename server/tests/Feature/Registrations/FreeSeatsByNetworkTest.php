<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

/**
 * The free seats one address is given at one session (docs/design.md SEC-13, R623): an IPv6 caller is counted
 * by its /64, as every limit counts it, so two addresses of one network share the four free seats.
 */
final class FreeSeatsByNetworkTest extends SessionPurchasesTestCase
{
    public function test_two_addresses_of_one_ipv6_network_share_the_free_seats_of_one_address(): void
    {
        $session = $this->openClass(seats: 10, nonmember: 0, member: 0);
        $network = sprintf('2001:db8:%x:%x', random_int(1, 0xFFFF), random_int(1, 0xFFFF));

        foreach (['::1', '::2', '::3', '::4'] as $host) {
            $this->withServerVariables(['REMOTE_ADDR' => $network.$host]);
            $this->buy($session, $this->nonmember())->assertStatus(201);
        }
        $this->withServerVariables(['REMOTE_ADDR' => $network.':ff::5']);

        $this->buy($session, $this->nonmember())->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }
}
