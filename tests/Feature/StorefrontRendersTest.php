<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontRendersTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_storefront_renders_for_guests(): void
    {
        $this->get('/')->assertOk()->assertSee('order online');
    }
}
