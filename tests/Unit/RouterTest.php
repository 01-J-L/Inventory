<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Exceptions\HttpException;
use App\Middleware\CsrfMiddleware;
use App\Middleware\MiddlewareInterface;
use Tests\TestCase;

/** Records the order middleware runs in. */
final class TraceMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    public static array $trace = [];

    public function __construct(private string $label = 'x')
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        self::$trace[] = $this->label;
        return $next($request);
    }
}

final class RouterTest extends TestCase
{
    private Router $router;

    public function setUp(): void
    {
        $_SESSION = [];
        Session::start();
        TraceMiddleware::$trace = [];

        $this->router = new Router();
        $this->router->aliasMiddleware('csrf', CsrfMiddleware::class);
        $this->router->aliasMiddleware('trace', TraceMiddleware::class);
        $this->router->globalMiddleware('csrf');

        $this->router->get('/', fn () => 'home')->name('home');
        $this->router->get('/products/{id:\d+}', fn (Request $r) => 'product ' . $r->param('id'))->name('products.show');
        $this->router->post('/products', fn () => 'created')->name('products.store');
        $this->router->group(['prefix' => '/admin', 'middleware' => ['trace:group']], function (Router $r): void {
            $r->get('/users/{name}', fn (Request $q) => 'user ' . $q->param('name'))
                ->name('admin.users.show')->middleware('trace:route');
        });
    }

    private function request(string $method, string $path, array $body = []): Request
    {
        return new Request($method, Request::normalizePath($path), [], $body);
    }

    public function testMatchesStaticAndParameterRoutes(): void
    {
        $this->assertSame('home', $this->router->dispatch($this->request('GET', '/'))->body());
        $this->assertSame('product 42', $this->router->dispatch($this->request('GET', '/products/42'))->body());
    }

    public function testRegexConstraintRejectsNonNumericId(): void
    {
        $e = $this->assertThrows(HttpException::class, fn () => $this->router->dispatch($this->request('GET', '/products/abc')));
        $this->assertSame(404, $e->status());
    }

    public function testUnknownPathIs404(): void
    {
        $e = $this->assertThrows(HttpException::class, fn () => $this->router->dispatch($this->request('GET', '/nope')));
        $this->assertSame(404, $e->status());
    }

    public function testWrongMethodIs405WithAllowHeader(): void
    {
        $e = $this->assertThrows(HttpException::class, fn () => $this->router->dispatch($this->request('DELETE', '/products/1')));
        $this->assertSame(405, $e->status());
        $this->assertSame('GET, HEAD', $e->headers()['Allow']);
    }

    public function testTrailingAndDoubleSlashesAreNormalised(): void
    {
        $this->assertSame('product 7', $this->router->dispatch($this->request('GET', '//products//7/'))->body());
    }

    public function testNamedRouteBuildsPathAndQuery(): void
    {
        $this->assertSame('/products/15', $this->router->pathFor('products.show', ['id' => 15]));
        $this->assertSame('/admin/users/ana%20cruz?tab=log', $this->router->pathFor('admin.users.show', ['name' => 'ana cruz', 'tab' => 'log']));
    }

    public function testGroupPrefixAndMiddlewareOrder(): void
    {
        $response = $this->router->dispatch($this->request('GET', '/admin/users/mj'));
        $this->assertSame('user mj', $response->body());
        $this->assertSame(['group', 'route'], TraceMiddleware::$trace);
    }

    public function testPostWithoutCsrfTokenIsRejectedWith419(): void
    {
        $e = $this->assertThrows(HttpException::class, fn () => $this->router->dispatch($this->request('POST', '/products')));
        $this->assertSame(419, $e->status());
    }

    public function testPostWithWrongCsrfTokenIsRejected(): void
    {
        Csrf::token();
        $e = $this->assertThrows(HttpException::class, fn () => $this->router->dispatch(
            $this->request('POST', '/products', [Csrf::FIELD => str_repeat('a', 64)])
        ));
        $this->assertSame(419, $e->status());
    }

    public function testPostWithValidCsrfTokenPasses(): void
    {
        $token = Csrf::token();
        $response = $this->router->dispatch($this->request('POST', '/products', [Csrf::FIELD => $token]));
        $this->assertSame('created', $response->body());
    }

    public function testDuplicateRouteNameIsRefused(): void
    {
        $this->assertThrows(\LogicException::class, fn () => $this->router->get('/x', fn () => 'x')->name('home'));
    }

    public function testConstraintsMayContainBracesAndAreCheckedWhenBuilding(): void
    {
        $this->router->get('/reset/{token:[0-9a-f]{8}}', fn (Request $r) => 'token ' . $r->param('token'))->name('reset');
        $this->assertSame('token deadbeef', $this->router->dispatch($this->request('GET', '/reset/deadbeef'))->body());
        $e = $this->assertThrows(HttpException::class, fn () => $this->router->dispatch($this->request('GET', '/reset/deadbee')));
        $this->assertSame(404, $e->status(), '7 characters do not match {8}');
        $this->assertSame('/reset/deadbeef', $this->router->pathFor('reset', ['token' => 'deadbeef']));
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->router->pathFor('reset', ['token' => 'nothex!!']));
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->router->get('/bad/{oops', fn () => 'x'));
    }

    public function testLiteralCharactersInPathsAreNotTreatedAsRegex(): void
    {
        $this->router->get('/report.csv', fn () => 'csv');
        $e = $this->assertThrows(HttpException::class, fn () => $this->router->dispatch($this->request('GET', '/reportXcsv')));
        $this->assertSame(404, $e->status(), 'the dot must be literal');
    }
}
