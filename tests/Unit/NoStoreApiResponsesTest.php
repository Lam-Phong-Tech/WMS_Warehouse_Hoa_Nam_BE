<?php

namespace Tests\Unit;

use App\Http\Middleware\NoStoreApiResponses;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

class NoStoreApiResponsesTest extends TestCase
{
    public function test_api_response_is_forced_to_no_store(): void
    {
        $request = Request::create('/api/v1/warehouses', 'GET');
        $middleware = new NoStoreApiResponses;

        $response = $middleware->handle(
            $request,
            static fn () => new Response('ok', 200, [
                'Cache-Control' => 'public, max-age=600',
            ]),
        );

        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
        $this->assertSame('0', $response->headers->get('Expires'));
    }

    public function test_api_response_merges_authenticated_vary_dimensions(): void
    {
        $request = Request::create('/api/v1/mini-app/documents', 'GET', server: [
            'HTTP_AUTHORIZATION' => 'Bearer test-token',
        ]);
        $middleware = new NoStoreApiResponses;

        $response = $middleware->handle(
            $request,
            static fn () => new Response('ok', 200, ['Vary' => 'Origin']),
        );

        $vary = array_map('strtolower', array_map('trim', explode(',', (string) $response->headers->get('Vary'))));
        $this->assertContains('authorization', $vary);
        $this->assertContains('origin', $vary);
    }

    public function test_non_api_response_keeps_existing_cache_policy(): void
    {
        $request = Request::create('/docs', 'GET');
        $middleware = new NoStoreApiResponses;

        $response = $middleware->handle(
            $request,
            static fn () => new Response('ok', 200, [
                'Cache-Control' => 'public, max-age=600',
            ]),
        );

        // Symfony ResponseHeaderBag chuẩn hoá lại Cache-Control (sắp xếp directive theo
        // alphabet: 'max-age=600, public'), nên KHÔNG assert nguyên văn chuỗi — điều cần
        // bảo đảm là middleware giữ nguyên CHÍNH SÁCH cache của route không phải /api/*,
        // không ép no-store như nhánh /api/*.
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=600', $cacheControl);
        $this->assertStringNotContainsString('no-store', $cacheControl);
        $this->assertNull($response->headers->get('Pragma'));
    }

    public function test_multiple_vary_header_lines_are_merged_without_losing_opt_in_dimensions(): void
    {
        $response = new Response('ok');
        $response->setVary('X-History-Evidence-Contract', false);
        $response->setVary('X-History-Status-Contract', false);
        $response->setVary('authorization, Origin', false);
        $result = (new NoStoreApiResponses)->handle(Request::create('/api/v1/mini-app/history/records'), static fn () => $response);
        $vary = array_map('strtolower', $result->getVary());
        foreach (['x-history-evidence-contract', 'x-history-status-contract', 'authorization', 'origin'] as $token) {
            $this->assertContains($token, $vary);
        }
        $this->assertSame(4, count($vary));
    }
}
