<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Core\Response;
use App\Core\View;
use InvalidArgumentException;
use Tests\TestCase;

final class OutputTest extends TestCase
{
    public function testEscapeHelperNeutralisesHtml(): void
    {
        $this->assertSame('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', e('<script>alert("x")</script>'));
        $this->assertSame('O&apos;Brien &amp; Co', e("O'Brien & Co"));
        $this->assertSame('', e(null));
    }

    public function testViewNamesCannotTraverseDirectories(): void
    {
        $this->assertThrows(InvalidArgumentException::class, fn () => View::render('../../.env', [], null));
        $this->assertThrows(InvalidArgumentException::class, fn () => View::render('home/../../config/database', [], null));
    }

    public function testErrorPageEscapesMessage(): void
    {
        App::setBasePath('');
        $html = View::render('errors/404', ['status' => 404, 'title' => 'Page not found', 'message' => '<img src=x onerror=alert(1)>', 'detail' => null], 'layouts/minimal');
        $this->assertContains('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertNotContains('<img src=x', $html);
    }

    public function testPesoFormatting(): void
    {
        $this->assertSame('₱377,278.58', peso('377278.58'));
        $this->assertSame('−₱485,181.42', peso(-485181.42));
        $this->assertSame('₱0.00', peso(null));
        $this->assertSame('₱1,000.01', peso('1000.005'));
    }

    public function testUtcToManilaConversion(): void
    {
        $this->assertSame('2026-11-27 23:07', local_datetime('2026-11-27 15:07:00', 'Y-m-d H:i'));
        $this->assertSame('2026-03-05 08:00', local_datetime('2026-03-05 00:00:00', 'Y-m-d H:i'));
    }

    public function testResponseBlocksHeaderInjection(): void
    {
        $this->assertThrows(InvalidArgumentException::class, fn () => (new Response())->header('X-Test', "a\r\nSet-Cookie: x=1"));
    }

    public function testRedirectToForeignHostIsReplacedWithHome(): void
    {
        App::setBasePath('/naturganic-pos/public');
        $this->assertSame('/naturganic-pos/public/', Response::redirect('https://evil.example/phish')->getHeader('Location'));
        $this->assertSame('/naturganic-pos/public/', Response::redirect('//evil.example')->getHeader('Location'));
        $this->assertSame('/naturganic-pos/public/health', Response::redirect(url('/health'))->getHeader('Location'));
        App::setBasePath('');
    }

    public function testSecurityHeadersAreSentByDefault(): void
    {
        $headers = Response::html('x')->defaultSecurityHeaders();
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('DENY', $headers['X-Frame-Options']);
        $this->assertContains("frame-ancestors 'none'", $headers['Content-Security-Policy']);
    }

    public function testSafeNextOnlyAllowsInAppPaths(): void
    {
        $this->assertSame('/account', safe_next('/account'));
        $this->assertSame('/products?page=2', safe_next('/products?page=2'));
        foreach (['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)', "/x\r\nSet-Cookie: a=1", '', null, ['/x']] as $bad) {
            $this->assertSame('/', safe_next($bad), 'rejected: ' . json_encode($bad));
        }
    }
}
