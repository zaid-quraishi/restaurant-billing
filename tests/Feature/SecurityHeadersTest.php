<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

// Each security header is sent exactly once, on ordinary pages and in the panel.
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private function headerValues(Response $response, string $name): array
    {
        return $response->headers->all()[strtolower($name)] ?? [];
    }

    public function test_middleware_sets_exactly_one_x_frame_options_header_with_sameorigin(): void
    {
        $middleware = new SecurityHeaders;
        $response = $middleware->handle(Request::create('/'), fn () => new Response('ok'));

        $this->assertSame(['SAMEORIGIN'], $this->headerValues($response, 'X-Frame-Options'));
    }

    public function test_middleware_sets_each_security_header_exactly_once_with_no_duplicates(): void
    {
        $middleware = new SecurityHeaders;
        $response = $middleware->handle(Request::create('/'), fn () => new Response('ok'));

        $this->assertSame(['nosniff'], $this->headerValues($response, 'X-Content-Type-Options'));
        $this->assertSame(['strict-origin-when-cross-origin'], $this->headerValues($response, 'Referrer-Policy'));
        $this->assertSame(["frame-ancestors 'self'"], $this->headerValues($response, 'Content-Security-Policy'));
    }

    public function test_hsts_is_set_once_only_on_a_secure_request(): void
    {
        $middleware = new SecurityHeaders;

        $insecure = $middleware->handle(Request::create('http://example.com/'), fn () => new Response('ok'));
        $this->assertSame([], $this->headerValues($insecure, 'Strict-Transport-Security'));

        $secure = $middleware->handle(Request::create('https://example.com/'), fn () => new Response('ok'));
        $this->assertSame(['max-age=31536000; includeSubDomains'], $this->headerValues($secure, 'Strict-Transport-Security'));
    }

    // The panel builds its own middleware stack instead of using the web group.
    public function test_the_panel_includes_security_headers_middleware(): void
    {
        $adminPanel = (new AdminPanelProvider($this->app))->panel(Panel::make());
        $this->assertContains(SecurityHeaders::class, $adminPanel->getMiddleware());
    }

    // Through the real HTTP kernel, so registering the middleware twice would show up here.
    public function test_a_real_request_through_the_full_http_kernel_gets_each_security_header_exactly_once(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $this->assertSame(['SAMEORIGIN'], $this->headerValues($response->baseResponse, 'X-Frame-Options'));
        $this->assertSame(['nosniff'], $this->headerValues($response->baseResponse, 'X-Content-Type-Options'));
        $this->assertSame(['strict-origin-when-cross-origin'], $this->headerValues($response->baseResponse, 'Referrer-Policy'));
        $this->assertSame(["frame-ancestors 'self'"], $this->headerValues($response->baseResponse, 'Content-Security-Policy'));
    }
}
