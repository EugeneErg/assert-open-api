<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Http;

use EugeneErg\AssertOpenApi\Http\Access;
use EugeneErg\AssertOpenApi\Http\ErrorFormat;
use EugeneErg\AssertOpenApi\Http\Requirement;
use EugeneErg\AssertOpenApi\Http\ResponseDescription;
use EugeneErg\AssertOpenApi\Http\RouteDescription;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\OrderView;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\ShowOrder;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\UpdateOrder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The description of a route an adapter hands to the bridge: what it holds, and what it refuses to hold.
 *
 * @internal
 */
#[CoversClass(RouteDescription::class)]
#[CoversClass(ResponseDescription::class)]
#[CoversClass(Access::class)]
#[CoversClass(Requirement::class)]
final class RouteDescriptionTest extends TestCase
{
    public function testHoldsWhatTheAdapterRead(): void
    {
        $created = new ResponseDescription(201, OrderView::class, 'application/json');
        $access = new Access([new Requirement('bearer', ['ROLE_ADMIN'])], mayDeny: true);

        $route = new RouteDescription(
            path: '/orders/{id}',
            methods: ['put', 'patch'],
            name: 'order_update',
            request: ShowOrder::class,
            consumes: ['application/json', 'multipart/form-data'],
            requirements: ['id' => '\d+'],
            responses: [$created],
            access: $access,
            errors: ErrorFormat::Laravel,
            tags: ['Orders'],
            deprecated: true,
            summary: 'Update an order.',
            description: 'All of it.',
        );

        self::assertSame('/orders/{id}', $route->path);
        self::assertSame(['put', 'patch'], $route->methods);
        self::assertSame('order_update', $route->name);
        self::assertSame(ShowOrder::class, $route->request);
        self::assertSame(['application/json', 'multipart/form-data'], $route->consumes);
        self::assertSame(['id' => '\d+'], $route->requirements);
        self::assertSame([$created], $route->responses);
        self::assertSame($access, $route->access);
        self::assertSame(ErrorFormat::Laravel, $route->errors);
        self::assertSame(['Orders'], $route->tags);
        self::assertTrue($route->deprecated);
        self::assertSame('Update an order.', $route->summary);
        self::assertSame('All of it.', $route->description);
    }

    public function testDefaultsToAnOpenRouteOfJsonAndProblems(): void
    {
        $route = new RouteDescription('/health', ['get']);

        self::assertNull($route->name);
        self::assertNull($route->request);
        self::assertSame(['application/json'], $route->consumes);
        self::assertSame([], $route->requirements);
        self::assertSame([], $route->responses);
        self::assertNull($route->access);
        self::assertSame(ErrorFormat::Problem, $route->errors);
        self::assertSame([], $route->tags);
        self::assertFalse($route->deprecated);
        self::assertNull($route->summary);
        self::assertNull($route->description);
    }

    public function testTakesEveryMethodOfAnOperation(): void
    {
        self::assertSame(RouteDescription::METHODS, (new RouteDescription('/', RouteDescription::METHODS))->methods);
    }

    /**
     * @param list<string>          $methods
     * @param null|class-string     $request
     * @param array<string, string> $requirements
     */
    #[DataProvider('provideRefusesWhatIsNotARouteOfOpenApiCases')]
    public function testRefusesWhatIsNotARouteOfOpenApi(
        string $path,
        array $methods,
        ?string $name,
        ?string $request,
        array $requirements,
        string $message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new RouteDescription($path, $methods, $name, $request, requirements: $requirements);
    }

    /**
     * @return iterable<string, array{string, list<string>, ?string, null|class-string, array<string, string>, string}>
     */
    public static function provideRefusesWhatIsNotARouteOfOpenApiCases(): iterable
    {
        yield 'a relative path' => [
            'orders',
            ['get'],
            null,
            null,
            [],
            'The path "orders" starts with "/".',
        ];

        yield 'an optional segment' => [
            '/orders/{id?}',
            ['get'],
            null,
            null,
            [],
            'The path "/orders/{id?}" is a template of the router, not of OpenAPI: take out the requirements and '
            . 'make an optional segment into two routes.',
        ];

        yield 'a requirement in the template' => [
            '/pages/{slug<.+>}',
            ['get'],
            null,
            null,
            [],
            'The path "/pages/{slug<.+>}" is a template of the router',
        ];

        yield 'no method' => [
            '/orders',
            [],
            null,
            null,
            [],
            'A route names its methods: one that takes any method has no description.',
        ];

        yield 'a method in capitals' => [
            '/orders',
            ['GET'],
            null,
            null,
            [],
            '"GET" is not a method of an operation; the methods are get, put, post, delete, options, head, patch, '
            . 'trace, query, in small letters.',
        ];

        yield 'a method twice' => [
            '/orders',
            ['get', 'post', 'get'],
            null,
            null,
            [],
            'The methods get, post, get repeat.',
        ];

        yield 'an empty name' => [
            '/orders',
            ['get'],
            '',
            null,
            [],
            'Route "/orders" has a name or none, not an empty one.',
        ];

        yield 'a request class without #[FromRequest]' => [
            '/orders',
            ['post'],
            null,
            OrderView::class,
            [],
            'The request class ' . OrderView::class . ' has no #[FromRequest].',
        ];

        // @phpstan-ignore generator.valueType, argument.type (a class there is not is what is checked)
        yield 'a request class there is not' => [
            '/orders',
            ['post'],
            null,
            'App\NoSuchRequest',
            [],
            'There is no request class App\NoSuchRequest.',
        ];

        yield 'a field of the path named by its attribute' => [
            '/users/{user_id}/shops/{shop}/orders/{id}',
            ['put'],
            null,
            UpdateOrder::class,
            [],
            'The path "/users/{user_id}/shops/{shop}/orders/{id}" has no variable "order" for '
            . UpdateOrder::class . '::$id.',
        ];

        yield 'a field of the path named by its key' => [
            '/users/{user}/shops/{shop}/orders/{order}',
            ['put'],
            null,
            UpdateOrder::class,
            [],
            'The path "/users/{user}/shops/{shop}/orders/{order}" has no variable "user_id" for '
            . UpdateOrder::class . '::$user.',
        ];

        yield 'a field of the path named by its property' => [
            '/users/{user_id}/orders/{order}',
            ['put'],
            null,
            UpdateOrder::class,
            [],
            'The path "/users/{user_id}/orders/{order}" has no variable "shop" for ' . UpdateOrder::class . '::$shop.',
        ];

        yield 'a requirement of a variable the path does not have' => [
            '/orders/{id}',
            ['get'],
            null,
            null,
            ['id' => '\d+', 'slug' => '.+'],
            'The path "/orders/{id}" has no variable "slug" to require a pattern of.',
        ];
    }

    /**
     * Each field of the path has its variable, whatever names it; a field of the query is not in the path.
     */
    public function testTakesARequestWhoseFieldsThePathGives(): void
    {
        $route = new RouteDescription('/users/{user_id}/shops/{shop}/orders/{order}', ['put'], request: UpdateOrder::class);

        self::assertSame(UpdateOrder::class, $route->request);
    }

    public function testRefusesABodyThatComesInNoMediaType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The route "/users/{user_id}/shops/{shop}/orders/{order}" reads a body into ' . UpdateOrder::class
            . '::$comment, and consumes no media type to read it from.',
        );

        new RouteDescription(
            '/users/{user_id}/shops/{shop}/orders/{order}',
            ['put'],
            request: UpdateOrder::class,
            consumes: [],
        );
    }

    public function testConsumesNothingForARequestWithoutBody(): void
    {
        self::assertSame([], (new RouteDescription('/orders/{id}', ['get'], request: ShowOrder::class, consumes: []))->consumes);
    }

    /**
     * Bodies of one status are one of them; the same body in another type or of another status is another response.
     */
    public function testTakesResponsesThatDifferInOneThing(): void
    {
        $responses = [
            new ResponseDescription(200, OrderView::class, 'application/json'),
            new ResponseDescription(200, ShowOrder::class, 'application/json'),
            new ResponseDescription(200, OrderView::class, 'application/xml'),
            new ResponseDescription(201, OrderView::class, 'application/json'),
            new ResponseDescription(204),
        ];

        self::assertSame($responses, (new RouteDescription('/orders', ['post'], responses: $responses))->responses);
    }

    #[DataProvider('provideRefusesTheSameResponseTwiceCases')]
    public function testRefusesTheSameResponseTwice(ResponseDescription $response, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new RouteDescription('/orders', ['post'], responses: [$response, new ResponseDescription(202), $response]);
    }

    /**
     * @return iterable<string, array{ResponseDescription, string}>
     */
    public static function provideRefusesTheSameResponseTwiceCases(): iterable
    {
        yield 'with a body' => [
            new ResponseDescription(200, OrderView::class, 'application/json'),
            'The route "/orders" declares the response 200 ' . OrderView::class . ' twice.',
        ];

        yield 'without a body' => [
            new ResponseDescription(204),
            'The route "/orders" declares the response 204 without a body twice.',
        ];
    }

    public function testRefusesAnEmptySummary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route "/orders" has a summary and a description or none, not empty ones.');

        new RouteDescription('/orders', ['get'], summary: '');
    }

    public function testRefusesAnEmptyDescription(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route "/orders" has a summary and a description or none, not empty ones.');

        new RouteDescription('/orders', ['get'], summary: 'Orders.', description: '');
    }

    public function testTakesAVariableAfterAnother(): void
    {
        $route = new RouteDescription('/users/{user}/orders/{id}', ['get'], requirements: ['id' => '\d+']);

        self::assertSame(['id' => '\d+'], $route->requirements);
    }

    public function testDescribesAResponseWithoutBody(): void
    {
        $response = new ResponseDescription(204);

        self::assertSame(204, $response->status);
        self::assertNull($response->class);
        self::assertNull($response->mediaType);
    }

    public function testTellsWhetherAResponseHasABody(): void
    {
        self::assertTrue((new ResponseDescription(200, OrderView::class, 'application/json'))->hasBody());
        self::assertFalse((new ResponseDescription(204))->hasBody());
    }

    public function testTakesTheFirstAndTheLastStatus(): void
    {
        self::assertSame(100, (new ResponseDescription(100))->status);
        self::assertSame(599, (new ResponseDescription(599))->status);
    }

    /**
     * @param null|class-string $class
     */
    #[DataProvider('provideRefusesAResponseItCannotDescribeCases')]
    public function testRefusesAResponseItCannotDescribe(
        int $status,
        ?string $class,
        ?string $mediaType,
        string $message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new ResponseDescription($status, $class, $mediaType);
    }

    /**
     * @return iterable<string, array{int, null|class-string, ?string, string}>
     */
    public static function provideRefusesAResponseItCannotDescribeCases(): iterable
    {
        yield 'below the statuses' => [99, null, null, '99 is not an HTTP status.'];

        yield 'above the statuses' => [600, null, null, '600 is not an HTTP status.'];

        // @phpstan-ignore generator.valueType, argument.type (a class there is not is what is checked)
        yield 'a class there is not' => [
            200,
            'App\NoSuchView',
            'application/json',
            'There is no class App\NoSuchView for the body of response 200.',
        ];

        yield 'a body without its media type' => [
            200,
            OrderView::class,
            null,
            'The response 200 names both the class of its body and its media type, or neither.',
        ];

        yield 'a media type without a body' => [
            200,
            null,
            'application/json',
            'The response 200 names both the class of its body and its media type, or neither.',
        ];
    }

    public function testForbidsByARole(): void
    {
        $access = new Access([new Requirement('session'), new Requirement('bearer', ['ROLE_ADMIN'])]);

        self::assertTrue($access->canForbid());
        self::assertFalse($access->mayDeny);
    }

    public function testForbidsByWhatTheDescriptionCannotSee(): void
    {
        self::assertTrue((new Access([new Requirement('session')], mayDeny: true))->canForbid());
    }

    public function testOnlyAuthenticatesWithoutRolesOrChecks(): void
    {
        $session = new Requirement('session');
        $bearer = new Requirement('bearer');
        $access = new Access([$session, $bearer]);

        self::assertFalse($access->canForbid());
        self::assertSame([$session, $bearer], $access->requirements);
        self::assertSame([], $bearer->roles);
        self::assertSame('bearer', $bearer->scheme);
    }

    public function testRefusesAccessWithoutRequirements(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Access names at least one requirement; an open route has none.');

        // @phpstan-ignore argument.type (an empty list is what is checked)
        new Access([]);
    }

    public function testRefusesARequirementWithoutScheme(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A requirement names its security scheme.');

        new Requirement('');
    }

    public function testRefusesAnEmptyRole(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A role of scheme "bearer" is an empty string.');

        new Requirement('bearer', ['ROLE_USER', '']);
    }
}
