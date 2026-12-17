<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Http;

use EugeneErg\AssertOpenApi\Collector;
use EugeneErg\AssertOpenApi\Http\Access;
use EugeneErg\AssertOpenApi\Http\Document;
use EugeneErg\AssertOpenApi\Http\DocumentBuilder;
use EugeneErg\AssertOpenApi\Http\DocumentMerger;
use EugeneErg\AssertOpenApi\Http\ErrorResponses;
use EugeneErg\AssertOpenApi\Http\MergedDocument;
use EugeneErg\AssertOpenApi\Http\MergeException;
use EugeneErg\AssertOpenApi\Http\OperationBuilder;
use EugeneErg\AssertOpenApi\Http\Requirement;
use EugeneErg\AssertOpenApi\Http\ResponseDescription;
use EugeneErg\AssertOpenApi\Http\RouteDescription;
use EugeneErg\AssertOpenApi\SchemaBuilder;
use EugeneErg\AssertOpenApi\SchemaName;
use EugeneErg\AssertOpenApi\SchemaRegistry;
use EugeneErg\AssertOpenApi\Scope;
use EugeneErg\AssertOpenApi\Shape;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\OrderView;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\ShowOrder;
use EugeneErg\AssertOpenApi\Unexpressed;
use EugeneErg\OpenApi\Components\SecuritySchemes\BearerHttpSecurityScheme;
use EugeneErg\OpenApi\Info;
use EugeneErg\OpenApi\Serialization\JsonDecoder;
use EugeneErg\OpenApi\Serialization\JsonEncoder;
use EugeneErg\OpenApi\Servers;
use EugeneErg\OpenApi\Servers\Server;
use EugeneErg\OpenApi\Version;
use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The document of the routes laid into an older one: what of the base it replaces, what it keeps as it is, what
 * it moves so it does not apply to the routes, and what cannot be one document.
 *
 * @internal
 */
#[CoversClass(DocumentMerger::class)]
#[CoversClass(MergedDocument::class)]
#[CoversClass(MergeException::class)]
#[UsesClass(Document::class)]
#[UsesClass(DocumentBuilder::class)]
#[UsesClass(OperationBuilder::class)]
#[UsesClass(ErrorResponses::class)]
#[UsesClass(RouteDescription::class)]
#[UsesClass(ResponseDescription::class)]
#[UsesClass(Access::class)]
#[UsesClass(Requirement::class)]
#[UsesClass(SchemaRegistry::class)]
#[UsesClass(SchemaName::class)]
#[UsesClass(Collector::class)]
#[UsesClass(SchemaBuilder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(Shape::class)]
#[UsesClass(Unexpressed::class)]
final class DocumentMergerTest extends TestCase
{
    /**
     * The whole of a migration step: GET /orders/{order} moved to Assert, DELETE still of the base.
     *
     * @throws JsonException
     * @throws MergeException
     */
    public function testLaysTheRoutesIntoTheBase(): void
    {
        $merged = self::merge(self::routes(), [
            'openapi' => '3.1.1',
            'info' => ['title' => 'Legacy', 'version' => '1'],
            'servers' => [['url' => 'https://legacy.example.com'], ['url' => 'https://shop.example.com']],
            'security' => [['key' => []]],
            'tags' => [['name' => 'Orders', 'description' => 'The orders.'], ['name' => 'Users']],
            'paths' => [
                '/orders/{order}' => [
                    'summary' => 'An order.',
                    'parameters' => [
                        ['name' => 'X-Tenant', 'in' => 'header', 'schema' => ['type' => 'string']],
                        ['$ref' => '#/components/parameters/Order'],
                    ],
                    'servers' => [['url' => 'https://orders.example.com']],
                    'get' => [
                        'operationId' => 'legacyShow',
                        'responses' => ['200' => self::json('OrderView')],
                    ],
                    'delete' => [
                        'operationId' => 'legacyDelete',
                        'parameters' => [['name' => 'order', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                        'servers' => [['url' => 'https://delete.example.com']],
                        'responses' => ['204' => ['description' => 'Gone.']],
                    ],
                ],
                '/users' => ['get' => [
                    'operationId' => 'users',
                    'security' => [],
                    'responses' => ['200' => self::json('User')],
                ]],
                '/health' => ['get' => ['operationId' => 'health', 'responses' => ['200' => ['description' => 'Up.']]]],
            ],
            'webhooks' => ['ordered' => ['post' => ['responses' => ['200' => self::json('Event')]]]],
            'components' => [
                'schemas' => [
                    'OrderView' => ['type' => 'object', 'properties' => ['legacy' => ['type' => 'string']]],
                    'User' => ['type' => 'object', 'properties' => ['pet' => ['$ref' => '#/components/schemas/Pet']]],
                    'Pet' => ['type' => 'object'],
                    'Event' => ['type' => 'object'],
                    'Unused' => ['type' => 'object', 'properties' => ['line' => ['$ref' => '#/components/schemas/Line']]],
                    'Line' => ['type' => 'object'],
                ],
                'parameters' => ['Order' => ['name' => 'order', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                'securitySchemes' => ['key' => ['type' => 'apiKey', 'name' => 'X-Key', 'in' => 'header']],
            ],
            'x-generator' => 'legacy',
        ], servers: new Servers(new Server('https://shop.example.com'), new Server('https://api.example.com')));

        self::assertSame(
            ['GET /orders/{order}', 'GET /health', 'components.parameters.Order', 'components.schemas.OrderView'],
            $merged->replaced,
        );
        self::assertSame([
            'The routes have /orders/{id} where the base has /orders/{order}: while the base keeps DELETE there, the '
            . 'operations of the routes stand under its path, their variables named as the base names them.',
        ], $merged->warnings);
        self::assertJsonStringEqualsJsonFile(__DIR__ . '/../Fixtures/Http/merged.json', $merged->encode(new JsonEncoder()));
        self::assertSame(
            file_get_contents(__DIR__ . '/../Fixtures/Http/merged.json'),
            $merged->encode(new JsonEncoder()),
        );
    }

    /**
     * A path whose operations all move takes the variables of the routes; one the routes do not have stays.
     *
     * @throws JsonException
     * @throws MergeException
     */
    public function testTakesAPathWhoseOperationsAllMove(): void
    {
        $merged = self::merge(self::routes(), self::base(['/orders/{order}' => [
            'summary' => 'Of the base.',
            'get' => ['operationId' => 'legacyShow', 'responses' => ['200' => ['description' => 'Old.']]],
        ]]));

        self::assertSame(['GET /orders/{order}'], $merged->replaced);
        self::assertSame([], $merged->warnings);
        self::assertSame(['/orders/{id}', '/health'], self::keys($merged->document, 'paths'));
        self::assertStringNotContainsString('Of the base.', $merged->encode(new JsonEncoder()));
    }

    /**
     * Nothing of the routes there: the paths of the base and of the routes, side by side.
     *
     * @throws JsonException
     * @throws MergeException
     */
    public function testAppendsThePathsTheBaseHasNot(): void
    {
        $merged = self::merge(self::routes(), self::base(['/users' => ['get' => [
            'responses' => ['200' => ['description' => 'Users.']],
        ]]]));

        self::assertSame(['/users', '/orders/{id}', '/health'], self::keys($merged->document, 'paths'));
        self::assertSame([], $merged->replaced);
        self::assertFalse(isset($merged->document->servers));
        self::assertEquals([(object) ['name' => 'Orders']], $merged->document->tags);
    }

    /**
     * Routes that name no servers leave the base its own.
     *
     * @throws JsonException
     * @throws MergeException
     */
    public function testKeepsTheServersOfTheBase(): void
    {
        $base = self::base(['/users' => ['get' => ['responses' => ['200' => ['description' => 'Users.']]]]]);
        $base['servers'] = [['url' => 'https://legacy.example.com']];

        $merged = self::merge(self::routes(), $base);

        self::assertEquals([(object) ['url' => 'https://legacy.example.com']], $merged->document->servers);
    }

    /**
     * What the path of the base says of all its operations now says it of each one it keeps,
     * and an operation that says it itself keeps its own word.
     *
     * @throws JsonException
     * @throws MergeException
     */
    public function testGivesTheWordsOfAPathToTheOperationsItKeeps(): void
    {
        $merged = self::merge(self::routes(), self::base(['/orders/{order}' => [
            'servers' => [['url' => 'https://orders.example.com']],
            'parameters' => [
                ['$ref' => '#/components/parameters/Order'],
                ['name' => 'X-Tenant', 'in' => 'header', 'schema' => ['type' => 'string']],
            ],
            'get' => ['responses' => ['200' => ['description' => 'Old.']]],
            'put' => [
                'parameters' => [['name' => 'order', 'in' => 'path', 'required' => true, 'description' => 'Own.', 'schema' => ['type' => 'integer']]],
                'responses' => ['200' => ['description' => 'Put.']],
            ],
            'patch' => [
                'servers' => [['url' => 'https://patch.example.com']],
                'parameters' => [['$ref' => '#/components/parameters/Tenant']],
                'responses' => ['200' => ['description' => 'Patched.']],
            ],
        ]], [
            'parameters' => [
                'Order' => ['name' => 'order', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                'Tenant' => ['name' => 'X-Tenant', 'in' => 'header', 'description' => 'Own.', 'schema' => ['type' => 'string']],
            ],
        ]));

        $put = self::at($merged->document, 'paths', '/orders/{order}', 'put');
        $patch = self::at($merged->document, 'paths', '/orders/{order}', 'patch');

        self::assertNull(self::at($merged->document, 'paths', '/orders/{order}', 'parameters'));
        self::assertNull(self::at($merged->document, 'paths', '/orders/{order}', 'servers'));
        self::assertEquals([(object) ['url' => 'https://orders.example.com']], self::at($put, 'servers'));
        self::assertEquals([
            (object) ['name' => 'X-Tenant', 'in' => 'header', 'schema' => (object) ['type' => 'string']],
            (object) ['name' => 'order', 'in' => 'path', 'required' => true, 'description' => 'Own.', 'schema' => (object) ['type' => 'integer']],
        ], self::at($put, 'parameters'));
        self::assertEquals([(object) ['url' => 'https://patch.example.com']], self::at($patch, 'servers'));
        self::assertEquals([
            (object) ['$ref' => '#/components/parameters/Order'],
            (object) ['$ref' => '#/components/parameters/Tenant'],
        ], self::at($patch, 'parameters'));
        self::assertNotNull(self::at($merged->document, 'components', 'parameters', 'Order'));
        self::assertSame(['GET /orders/{order}'], $merged->replaced);
    }

    /**
     * Every way one part of a document names a component keeps that component, and what that one names in turn.
     *
     * @param array<string, mixed> $kept the operation the base keeps
     *
     * @throws JsonException
     * @throws MergeException
     */
    #[DataProvider('provideKeepsWhatTheBaseStillNeedsCases')]
    public function testKeepsWhatTheBaseStillNeeds(array $kept, string $kind, string $name): void
    {
        $merged = self::merge(self::routes(), self::base(
            [
                '/orders/{order}' => ['get' => ['responses' => ['200' => [
                    'description' => 'Old.',
                    'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Gone']]],
                ]]]],
                '/kept' => ['get' => $kept],
            ],
            [
                'schemas' => [
                    'Gone' => ['allOf' => [['$ref' => '#/components/schemas/Target'], ['$ref' => '#/components/schemas/Cat']]],
                    'Target' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
                    'Cat' => ['type' => 'object'],
                    'Dog' => ['type' => 'object'],
                    'Holder' => ['type' => 'object', 'properties' => ['target' => ['$ref' => '#/components/schemas/Target']]],
                ],
                'securitySchemes' => ['key' => ['type' => 'apiKey', 'name' => 'X-Key', 'in' => 'header']],
                'links' => ['Next' => ['operationId' => 'health']],
                'responses' => ['Plain' => ['description' => 'Plain.']],
            ],
        ));

        self::assertNotNull(self::at($merged->document, 'components', $kind, $name));
        self::assertContains('components.schemas.Gone', $merged->replaced);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function provideKeepsWhatTheBaseStillNeedsCases(): iterable
    {
        $answer = static fn(array $response): array => ['operationId' => 'kept', 'responses' => ['200' => $response]];

        yield 'a reference' => [$answer(['$ref' => '#/components/responses/Plain']), 'responses', 'Plain'];

        yield 'what a component refers to' => [
            $answer(['description' => 'Held.', 'content' => ['application/json' => ['schema' => [
                '$ref' => '#/components/schemas/Holder',
            ]]]]),
            'schemas',
            'Target',
        ];

        yield 'a requirement of a security scheme' => [
            ['operationId' => 'kept', 'security' => [['key' => []]], 'responses' => ['204' => ['description' => 'Done.']]],
            'securitySchemes',
            'key',
        ];

        yield 'a schema of a mapping by its name' => [
            $answer(['description' => 'Pets.', 'content' => ['application/json' => ['schema' => [
                'oneOf' => [['$ref' => '#/components/schemas/Dog']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => 'Cat']],
            ]]]]),
            'schemas',
            'Cat',
        ];

        yield 'a schema of a mapping by its reference' => [
            $answer(['description' => 'Pets.', 'content' => ['application/json' => ['schema' => [
                'oneOf' => [['$ref' => '#/components/schemas/Dog']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => '#/components/schemas/Cat']],
            ]]]]),
            'schemas',
            'Cat',
        ];

        yield 'the default of a mapping' => [
            $answer(['description' => 'Pets.', 'content' => ['application/json' => ['schema' => [
                'oneOf' => [['$ref' => '#/components/schemas/Dog']],
                'discriminator' => ['propertyName' => 'kind', 'defaultMapping' => 'Cat'],
            ]]]]),
            'schemas',
            'Cat',
        ];

        yield 'a link' => [
            $answer(['description' => 'Linked.', 'links' => ['next' => ['$ref' => '#/components/links/Next']]]),
            'links',
            'Next',
        ];

        yield 'a callback' => [
            [
                'operationId' => 'kept',
                'callbacks' => ['done' => ['{$request.body#/url}' => ['post' => [
                    'responses' => ['200' => ['$ref' => '#/components/responses/Plain']],
                ]]]],
                'responses' => ['204' => ['description' => 'Done.']],
            ],
            'responses',
            'Plain',
        ];
    }

    /**
     * A component of the base nothing needs once its operation moves is left out, with what only it needed.
     *
     * @throws JsonException
     * @throws MergeException
     */
    public function testLeavesOutWhatOnlyTheReplacedOperationsNeeded(): void
    {
        $merged = self::merge(self::routes(), self::base(
            ['/orders/{order}' => ['get' => [
                'security' => [['key' => []]],
                'responses' => ['200' => [
                    'description' => 'Old.',
                    'content' => ['application/json' => ['schema' => [
                        'oneOf' => [['$ref' => '#/components/schemas/Gone']],
                        'discriminator' => ['propertyName' => 'kind', 'mapping' => ['cat' => 'Cat']],
                    ]]],
                ]],
            ]]],
            [
                'schemas' => [
                    'Gone' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
                    'Cat' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]],
                ],
                'securitySchemes' => ['key' => ['type' => 'apiKey', 'name' => 'X-Key', 'in' => 'header']],
            ],
        ));

        self::assertSame(
            ['GET /orders/{order}', 'components.securitySchemes.key', 'components.schemas.Gone', 'components.schemas.Cat'],
            $merged->replaced,
        );
        self::assertNull(self::at($merged->document, 'components', 'securitySchemes', 'key'));
    }

    /**
     * A component of the same name and the same content is one component.
     *
     * @throws JsonException
     * @throws MergeException
     */
    public function testKeepsOneOfTwoEqualComponents(): void
    {
        $merged = self::merge(self::routes(), self::base(
            ['/users' => ['get' => ['responses' => ['200' => self::json('OrderView')]]]],
            ['schemas' => ['OrderView' => ['required' => ['id'], 'properties' => ['id' => ['type' => 'integer']], 'type' => 'object']]],
        ));

        self::assertSame(['required', 'properties', 'type'], self::keys($merged->document, 'components', 'schemas', 'OrderView'));
    }

    /**
     * @param array<string, mixed> $base
     *
     * @throws JsonException
     * @throws MergeException
     */
    #[DataProvider('provideRefusesWhatCannotBeOneDocumentCases')]
    public function testRefusesWhatCannotBeOneDocument(array $base, string $message): void
    {
        $this->expectException(MergeException::class);
        $this->expectExceptionMessage($message);

        self::merge(self::routes(), $base);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideRefusesWhatCannotBeOneDocumentCases(): iterable
    {
        yield 'a base of Swagger 2' => [
            ['swagger' => '2.0', 'info' => ['title' => 'Old', 'version' => '1'], 'paths' => []],
            'base.openapi: The base is no document of OpenAPI 3 this package reads.',
        ];

        yield 'a base of another version' => [
            ['openapi' => '3.0.3'] + self::base([]),
            'base.openapi: The base is of OpenAPI 3.0.3 and the routes of 3.1.0: convert the base, or write the '
            . 'routes in its version.',
        ];

        yield 'a dialect of its own' => [
            ['jsonSchemaDialect' => 'https://example.com/dialect'] + self::base([]),
            'base.jsonSchemaDialect: The base reads its schemas in a dialect of its own',
        ];

        yield 'a dialect that is no string' => [
            ['jsonSchemaDialect' => 7] + self::base([]),
            'base.jsonSchemaDialect',
        ];

        yield 'an operationId the base keeps' => [
            self::base(['/health/deep' => ['get' => ['operationId' => 'health', 'responses' => ['200' => ['description' => 'Up.']]]]]),
            'paths./health.get: The operationId "health" is also of GET /health/deep, which the base keeps: rename the '
            . 'route, or move that operation too.',
        ];

        yield 'an operationId of a callback the base keeps' => [
            self::base(['/hooks' => ['post' => [
                'callbacks' => ['done' => ['{$url}' => ['post' => [
                    'operationId' => 'health',
                    'responses' => ['200' => ['description' => 'Done.']],
                ]]]],
                'responses' => ['200' => ['description' => 'Hooked.']],
            ]]]),
            'The operationId "health" is also of POST /hooks',
        ];

        yield 'a schema the base still needs' => [
            self::base(
                ['/users' => ['get' => ['responses' => ['200' => self::json('OrderView')]]], '/admins' => ['get' => ['responses' => ['200' => self::json('OrderView')]]]],
                ['schemas' => ['OrderView' => ['type' => 'object', 'properties' => ['legacy' => ['type' => 'string']]]]],
            ),
            'components.schemas.OrderView: The base keeps another schemas "OrderView" for GET /users, GET /admins, and '
            . 'the routes bring their own from ' . OrderView::class . ': name it otherwise with #[SchemaName] on '
            . OrderView::class . ', or move those operations too.',
        ];

        yield 'a schema nothing of the base names' => [
            self::base([], ['schemas' => ['OrderView' => ['type' => 'string']]]),
            'The base keeps another schemas "OrderView", and the routes bring their own from',
        ];

        yield 'another component of a name' => [
            self::base([], ['responses' => ['ValidationFailed' => ['description' => 'Bad.']]]),
            'components.responses.ValidationFailed: The base keeps another responses "ValidationFailed", and the '
            . 'routes bring their own: rename one of them.',
        ];

        yield 'a reference the merge breaks' => [
            self::base(['/users' => ['get' => ['responses' => ['200' => [
                'description' => 'Users.',
                'links' => ['order' => ['operationId' => 'legacyShow']],
            ]]]], '/orders/{order}' => ['get' => ['operationId' => 'legacyShow', 'responses' => ['200' => ['description' => 'Old.']]]]]),
            'merged document: ',
        ];
    }

    /**
     * @throws MergeException
     */
    public function testRefusesABaseItCannotRead(): void
    {
        $this->expectException(MergeException::class);
        $this->expectExceptionMessage('base: ');

        (new DocumentMerger())->merge(self::routes(), '{"openapi":', new JsonDecoder());
    }

    /**
     * The routes of a test: GET /orders/{id} and GET /health.
     */
    private static function routes(?Servers $servers = null): Document
    {
        return (new DocumentBuilder(new Info('Shop', '2'), ['bearer' => new BearerHttpSecurityScheme()], Version::V310, servers: $servers))->build([
            new RouteDescription(
                '/orders/{id}',
                ['get'],
                'order_show',
                ShowOrder::class,
                consumes: [],
                responses: [new ResponseDescription(200, OrderView::class, 'application/json')],
                access: new Access([new Requirement('bearer')]),
                tags: ['Orders'],
            ),
            new RouteDescription('/health', ['get'], 'health'),
        ]);
    }

    /**
     * @param array<string, mixed> $paths
     * @param array<string, mixed> $components
     *
     * @return array<string, mixed>
     */
    private static function base(array $paths, array $components = []): array
    {
        return array_filter([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Legacy', 'version' => '1'],
            'paths' => $paths === [] ? new stdClass() : $paths,
            'components' => $components,
        ], static fn(mixed $value): bool => $value !== []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $schema): array
    {
        return [
            'description' => 'A ' . $schema . '.',
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' . $schema]]],
        ];
    }

    /**
     * @param array<string, mixed> $base
     *
     * @throws JsonException
     * @throws MergeException
     */
    private static function merge(Document $document, array $base, ?Servers $servers = null): MergedDocument
    {
        if ($servers !== null) {
            $document = self::routes($servers);
        }

        return (new DocumentMerger())->merge($document, json_encode($base, JSON_THROW_ON_ERROR), new JsonDecoder());
    }

    private static function at(mixed $node, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $node = $node instanceof stdClass ? $node->{$key} ?? null : null;
        }

        return $node;
    }

    /**
     * @return list<string>
     */
    private static function keys(mixed $node, string ...$keys): array
    {
        $node = self::at($node, ...$keys);

        return $node instanceof stdClass ? array_map(strval(...), array_keys(get_object_vars($node))) : [];
    }
}
