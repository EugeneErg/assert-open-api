<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Http;

use ArrayObject;
use Closure;
use EugeneErg\AssertHttp\Problems\Problem;
use EugeneErg\AssertOpenApi\Http\Access;
use EugeneErg\AssertOpenApi\Http\ActionDescription;
use EugeneErg\AssertOpenApi\Http\Described;
use EugeneErg\AssertOpenApi\Http\Docblock;
use EugeneErg\AssertOpenApi\Http\ErrorFormat;
use EugeneErg\AssertOpenApi\Http\Requirement;
use EugeneErg\AssertOpenApi\Http\ResponseDescription;
use EugeneErg\AssertOpenApi\Http\RouteDescription;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Controller;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\OrderController;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\OrderView;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Ping;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\ShowOrder;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Upload;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;

/**
 * What an adapter need not read by itself: all a route says that is of its action.
 *
 * @internal
 */
#[CoversClass(ActionDescription::class)]
#[CoversClass(Described::class)]
#[UsesClass(Access::class)]
#[UsesClass(Docblock::class)]
#[UsesClass(Requirement::class)]
#[UsesClass(ResponseDescription::class)]
#[UsesClass(RouteDescription::class)]
final class ActionDescriptionTest extends TestCase
{
    private const array CONSUMES = ['multipart/form-data', 'application/json', 'application/x-www-form-urlencoded'];

    /**
     * @throws ReflectionException
     */
    public function testARouteForEachPath(): void
    {
        $access = new Access([new Requirement('bearer')]);
        $routes = self::action('show')?->routes(
            ['/orders/{id}/{page}', '/orders/{id}'],
            ['head', 'get', 'post'],
            'orders.show',
            ['id' => '{^(?:\d+)$}sDu', 'page' => '{^(?:[a-z]+)$}sDu', 'i' => '{^(?:x)$}sDu', 'd' => '{^(?:y)$}sDu'],
            $access,
            ErrorFormat::Laravel,
            ['Open to addresses inside.', 'And to others.'],
        );
        $route = static fn(string $path, array $requirements): RouteDescription => new RouteDescription(
            $path,
            ['get', 'post'],
            'orders.show',
            ShowOrder::class,
            ['application/json', 'application/x-www-form-urlencoded'],
            $requirements,
            [
                new ResponseDescription(200, OrderView::class, 'application/json'),
                new ResponseDescription(404, Problem::class, 'application/problem+json'),
                new ResponseDescription(409, Problem::class, 'application/problem+json'),
            ],
            $access,
            ErrorFormat::Laravel,
            ['Order'],
            summary: 'Shows an order.',
            description: "Only of the customer signed in.\n\nOpen to addresses inside.\n\nAnd to others.",
        );

        self::assertEquals([
            $route('/orders/{id}/{page}', ['id' => '{^(?:\d+)$}sDu', 'page' => '{^(?:[a-z]+)$}sDu']),
            $route('/orders/{id}', ['id' => '{^(?:\d+)$}sDu']),
        ], $routes);
        self::assertSame(['get', 'post'], $routes[0]->methods ?? null);
        self::assertSame(['application/json', 'application/x-www-form-urlencoded'], $routes[0]->consumes ?? null);
    }

    /**
     * @throws ReflectionException
     */
    public function testARequestWithAFile(): void
    {
        $action = self::action('upload');

        self::assertNotNull($action);
        self::assertSame(Upload::class, $action->request);
        self::assertSame(['multipart/form-data'], $action->consumes);
        self::assertEquals(
            [new ResponseDescription(201, OrderView::class, 'application/json'), new ResponseDescription(202)],
            $action->responses,
        );
    }

    /**
     * @throws ReflectionException
     */
    public function testNoneOfWhatIsNotThere(): void
    {
        $routes = self::action('delete')?->routes(['/orders'], ['head'], null, [], null) ?? [];

        self::assertEquals([new RouteDescription(
            '/orders',
            ['head'],
            consumes: ['application/json', 'application/x-www-form-urlencoded'],
            responses: [new ResponseDescription(204)],
            tags: ['Order'],
        )], $routes);
        self::assertEquals(new Described($routes), new Described($routes, []));
    }

    /**
     * @throws ReflectionException
     */
    public function testARemarkIsTheDescriptionWhereThePhpDocHasNone(): void
    {
        $routes = self::action('delete')?->routes(['/orders'], ['delete'], null, [], null, remarks: ['Inside only.']);

        self::assertSame('Inside only.', $routes[0]->description ?? null);
    }

    /**
     * @param Closure(): (null|ActionDescription) $action
     * @param list<string>                        $tags
     */
    #[DataProvider('provideTagsCases')]
    public function testTags(Closure $action, array $tags): void
    {
        self::assertSame($tags, $action()?->tags);
    }

    /**
     * @return iterable<string, array{Closure(): (null|ActionDescription), list<string>}>
     */
    public static function provideTagsCases(): iterable
    {
        yield 'a controller' => [static fn(): ?ActionDescription => self::action('delete'), ['Order']];

        yield 'a controller named otherwise' => [
            static fn(): ?ActionDescription => ActionDescription::of(new ReflectionMethod(Ping::class, '__invoke'), [], [], 'text/plain'),
            ['Ping'],
        ];

        yield 'nothing but "Controller"' => [
            static fn(): ?ActionDescription => ActionDescription::of(new ReflectionMethod(Controller::class, 'ping'), [], [], 'text/plain'),
            ['Controller'],
        ];

        yield 'a closure' => [
            static fn(): ?ActionDescription => ActionDescription::of(new ReflectionFunction(static function (): void {}), [], [], 'text/plain'),
            [],
        ];
    }

    /**
     * @throws ReflectionException
     */
    public function testAnActionOfAnotherIsNotDescribed(): void
    {
        self::assertNull(self::action('undeclared'));
        self::assertNull(self::action('legacy'));
        self::assertNotNull(self::action('legacy', []));
    }

    /**
     * @throws ReflectionException
     */
    #[DataProvider('provideRefusedCases')]
    public function testRefused(string $method, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        self::action($method);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRefusedCases(): iterable
    {
        yield 'an answer that may be null' => ['nullable', 'OrderController::nullable may return null'];

        yield 'a failure without its status' => ['statusless', 'Statusless has the status it is answered with'];
    }

    /**
     * @param list<class-string> $replies
     *
     * @throws ReflectionException
     */
    private static function action(string $method, array $replies = [ArrayObject::class]): ?ActionDescription
    {
        return ActionDescription::of(new ReflectionMethod(OrderController::class, $method), $replies, self::CONSUMES, 'application/json');
    }
}
