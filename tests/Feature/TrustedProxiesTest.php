<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

// Rate limiters key on the client's IP. X-Forwarded-For is believed only from a proxy on a
// private network, never from a client that connects from a public address.
class TrustedProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/__test-client-ip', fn (Request $r) => $r->ip());
    }

    public function test_forged_forwarded_for_from_a_public_address_is_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('http://localhost/__test-client-ip', ['X-Forwarded-For' => '1.2.3.4'])
            ->assertOk()
            ->assertSeeText('203.0.113.9');
    }

    public function test_forwarded_for_from_the_private_proxy_network_is_honoured(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.7'])
            ->get('http://localhost/__test-client-ip', ['X-Forwarded-For' => '198.51.100.20'])
            ->assertOk()
            ->assertSeeText('198.51.100.20');
    }

    public function test_client_cannot_prepend_a_spoofed_hop_through_the_proxy(): void
    {
        // The proxy appends the real peer address; anything the client sent sits to the left.
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('http://localhost/__test-client-ip', ['X-Forwarded-For' => '1.2.3.4, 198.51.100.20'])
            ->assertOk()
            ->assertSeeText('198.51.100.20');
    }
}
