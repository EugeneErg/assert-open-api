<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Http;

use EugeneErg\AssertOpenApi\EcmaPattern;
use EugeneErg\AssertOpenApi\Http\Remarks;
use EugeneErg\AssertOpenApi\Collector;
use EugeneErg\AssertHttp\Problems\Problem;
use EugeneErg\AssertHttp\Problems\Error;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Line as PatternedLine;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Line;
use EugeneErg\AssertOpenApi\Http\Access;
use EugeneErg\AssertOpenApi\Http\Document;
use EugeneErg\AssertOpenApi\Http\DocumentBuilder;
use EugeneErg\AssertOpenApi\Http\ErrorFormat;
use EugeneErg\AssertOpenApi\Http\ErrorResponses;
use EugeneErg\AssertOpenApi\Http\OperationBuilder;
use EugeneErg\AssertOpenApi\Http\Requirement;
use EugeneErg\AssertOpenApi\Http\ResponseDescription;
use EugeneErg\AssertOpenApi\Http\RouteDescription;
use EugeneErg\AssertOpenApi\SchemaBuilder;
use EugeneErg\AssertOpenApi\SchemaName;
use EugeneErg\AssertOpenApi\SchemaRegistry;
use EugeneErg\AssertOpenApi\Scope;
use EugeneErg\AssertOpenApi\Shape;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\DescribedRequest;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\CreateOrder;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\OrderView;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\RenameShop;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\ReplaceNote;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\SearchOrders;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\ShowOrder;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\PatchOrder;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\UpdateOrder;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Upload;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\CookieStyled;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Filter;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Report;
use EugeneErg\OpenApi\Exceptions\InvalidArgumentOpenapiException;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Account;
use EugeneErg\AssertOpenApi\Note;
use EugeneErg\AssertOpenApi\Unexpressed;
use EugeneErg\OpenApi\Builder;
use EugeneErg\OpenApi\Components\SecuritySchemes\AbstractSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\ApiKeySecurity\In;
use EugeneErg\OpenApi\Components\SecuritySchemes\ApiKeySecurity\Scheme as ApiKeyScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\BasicHttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\BearerHttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\HttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\MutualTlsSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\Oauth2Security\Flows;
use EugeneErg\OpenApi\Components\SecuritySchemes\Oauth2Security\Flows\ClientCredentialsFlow;
use EugeneErg\OpenApi\Components\SecuritySchemes\Oauth2Security\Flows\Scope as Oauth2Scope;
use EugeneErg\OpenApi\Components\SecuritySchemes\Oauth2Security\Flows\Scopes;
use EugeneErg\OpenApi\Components\SecuritySchemes\Oauth2Security\Scheme as Oauth2Scheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\OpenIdConnectSecurityScheme;
use EugeneErg\OpenApi\Info;
use EugeneErg\OpenApi\Servers;
use EugeneErg\OpenApi\Servers\Server;
use EugeneErg\OpenApi\Version;
use JsonException;
use LogicException;
use EugeneErg\AssertOpenApi\FieldDoc;
use EugeneErg\AssertOpenApi\Http\Docblock;
use EugeneErg\AssertOpenApi\DefaultValue;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Created;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Moved;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Listed;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Http\Queued;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The document of the routes an adapter describes, written whole and compared with the document it is meant to be:
 * the parameters by their places, the body of the fields of the body, the responses declared and the ones given
 * without declaring, who may call, the names of the operations.
 *
 * @internal
 */
#[CoversClass(DocumentBuilder::class)]
#[CoversClass(Document::class)]
#[CoversClass(OperationBuilder::class)]
#[CoversClass(ErrorResponses::class)]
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
#[CoversClass(Remarks::class)]
#[CoversClass(FieldDoc::class)]
#[UsesClass(DefaultValue::class)]
#[UsesClass(Docblock::class)]
#[CoversClass(EcmaPattern::class)]
#[CoversClass(Note::class)]
final class DocumentBuilderTest extends TestCase
{
    /**
     * @throws JsonException
     */
    #[DataProvider('provideWritesTheDocumentOfTheRoutesCases')]
    public function testWritesTheDocumentOfTheRoutes(Version $version, string $file): void
    {
        $document = (new DocumentBuilder(
            new Info('Shop', '1'),
            ['bearer' => new BearerHttpSecurityScheme()],
            $version,
            servers: new Servers(new Server('https://shop.example.com/api')),
        ))->build(self::routes());

        self::assertJsonStringEqualsJsonFile(
            __DIR__ . '/../Fixtures/Http/' . $file,
            (new Builder(...['openapi.json' => $document->openapi]))->encode()['openapi.json'] ?? '',
        );
        self::assertSame([], $document->unexpressed);
    }

    /**
     * @return iterable<string, array{Version, string}>
     */
    public static function provideWritesTheDocumentOfTheRoutesCases(): iterable
    {
        yield '3.1' => [Version::V310, 'document-3.1.json'];

        // roles of a bearer are not written before 3.1: the 403 alone says them
        yield '3.0' => [Version::V304, 'document-3.0.json'];
    }

    /**
     * A request class of the path, the query and the body: its body is the fields of the body alone, and the class
     * is no schema of its own — or it would say that id and notify come in the body.
     *
     * @throws JsonException
     */
    public function testWritesTheBodyOfTheFieldsOfTheBodyAlone(): void
    {
        $json = self::json((new DocumentBuilder(new Info('Shop', '1')))->build([new RouteDescription(
            '/users/{user_id}/shops/{shop}/orders/{order}',
            ['put'],
            request: UpdateOrder::class,
        )]));

        self::assertStringContainsString(
            '"requestBody":{"content":{"application/json":{"schema":{"type":"object","properties":{"comment":'
            . '{"type":"string"}},"required":["comment"]}}},"required":true}',
            $json,
        );
        self::assertStringNotContainsString('UpdateOrder', $json);
    }

    /**
     * A class that refuses other keys says so of the body, when only some of its fields are there too.
     *
     * @throws JsonException
     */
    public function testWritesABodyOfNoOtherKeys(): void
    {
        $json = self::json((new DocumentBuilder(new Info('Shop', '1')))->build([new RouteDescription(
            '/orders/{id}',
            ['patch'],
            request: PatchOrder::class,
        )]));

        self::assertStringContainsString(
            '"requestBody":{"content":{"application/json":{"schema":{"type":"object","properties":{"comment":'
            . '{"type":"string"}},"required":["comment"],"additionalProperties":false}}},"required":true}',
            $json,
        );
    }

    /**
     * The Problem of assert-http is a class like any other; the fields it leaves out when empty are not required.
     *
     * @throws JsonException
     */
    public function testDescribesTheProblemByItsClass(): void
    {
        $json = self::json((new DocumentBuilder(new Info('Shop', '1')))->build([
            new RouteDescription('/orders', ['post'], request: CreateOrder::class),
        ]));

        self::assertStringContainsString('"required":["title","status"]},"Error":{"type":"object"', $json);
        self::assertStringContainsString(
            '"ValidationFailed":{"description":"The request breaks the rules of its fields.","content":'
            . '{"application/problem+json":{"schema":{"allOf":[{"$ref":"#/components/schemas/Problem"},'
            . '{"type":"object","required":["errors"]}]}}}}',
            $json,
        );
        // only the responses the operations give
        self::assertStringContainsString('"responses":{"BadRequest":', $json);
        self::assertStringNotContainsString('Unauthorized', $json);
    }

    /**
     * A route named by digits is still an operationId, a string.
     *
     * @throws JsonException
     */
    public function testNamesAnOperationByDigits(): void
    {
        self::assertStringContainsString(
            '"operationId":"42"',
            self::json((new DocumentBuilder(new Info('Shop', '1')))->build([new RouteDescription('/answer', ['get'], '42')])),
        );
    }

    /**
     * Without schemes nothing is secured, and an open operation needs not say it.
     *
     * @throws JsonException
     */
    public function testLeavesTheSecurityOutWithoutSchemes(): void
    {
        self::assertStringNotContainsString(
            'security',
            self::json((new DocumentBuilder(new Info('Shop', '1')))->build([new RouteDescription('/health', ['get'])])),
        );
    }

    public function testDefaultsToOpenApi31(): void
    {
        self::assertSame(
            Version::V310,
            (new DocumentBuilder(new Info('Shop', '1')))->build([])->openapi->version,
        );
    }

    /**
     * @throws JsonException
     */
    public function testNamesTheSchemasByTheNamer(): void
    {
        $document = (new DocumentBuilder(
            new Info('Shop', '1'),
            namer: static fn(string $class): string => 'Shop.' . Collector::name($class),
        ))->build([new RouteDescription('/orders', ['post'], request: CreateOrder::class)]);

        $json = self::json($document);

        self::assertStringContainsString('"$ref":"#/components/schemas/Shop.CreateOrder"', $json);
        self::assertStringContainsString('"$ref":"#/components/schemas/Shop.Problem"', $json);
    }

    public function testTellsTheClassOfEachSchema(): void
    {
        $document = (new DocumentBuilder(
            new Info('Shop', '1'),
            namer: static fn(string $class): string => 'Shop.' . Collector::name($class),
        ))->build([new RouteDescription('/orders', ['post'], request: CreateOrder::class)]);

        self::assertSame([
            'Shop.Problem' => Problem::class,
            'Shop.Error' => Error::class,
            'Shop.CreateOrder' => CreateOrder::class,
            'Shop.Line' => Line::class,
        ], $document->classes);
    }

    /**
     * The requirement of a route is a whole pattern of PCRE, as the router matches it; what ECMA-262 cannot say leaves
     * the variable a string of any value, and what is worth a second look is noted.
     *
     * @throws JsonException
     */
    public function testWritesTheRequirementsOfARoute(): void
    {
        $document = (new DocumentBuilder(new Info('Shop', '1')))->build([
            new RouteDescription('/a/{id}/{slug}/{code}', ['get'], requirements: [
                'id' => '{^(?:\d+)$}sDu',
                'slug' => '{^(?:(?R))$}sD',
                'code' => '{^(?:(a+)+)$}sD',
            ], responses: [new ResponseDescription(200, PatternedLine::class, 'application/json')]),
        ]);

        /** @var array{'openapi.json': array{paths: array{'/a/{id}/{slug}/{code}': array{get: array{parameters: list<array{name: string, schema: array{pattern?: string}}>}}}}} $json */
        $json = json_decode(self::json($document), true, flags: JSON_THROW_ON_ERROR);
        $patterns = [];

        foreach ($json['openapi.json']['paths']['/a/{id}/{slug}/{code}']['get']['parameters'] as $parameter) {
            $patterns[$parameter['name']] = $parameter['schema']['pattern'] ?? null;
        }

        self::assertSame(['id' => '^(?:\p{Nd}+)$', 'slug' => null, 'code' => '^(?:(a+)+)$'], $patterns);
        self::assertSame(
            [['path.slug', 'requirement', 'a pattern ECMA-262 has no equivalent for: (?R) at 4: ECMA-262 has no recursion or subroutine calls']],
            array_map(static fn(Unexpressed $item): array => [$item->path, $item->rule, $item->reason], $document->unexpressed),
        );
        self::assertSame(
            [['Line.sku', 'regex'], ['path.code', 'requirement']],
            array_map(static fn(Note $note): array => [$note->path, $note->rule], $document->notes),
        );
    }

    /**
     * A variable the request class describes keeps its schema, and the pattern the route requires stands beside it
     * in a part without a type: the router answers 404 to anything else before the class sees it.
     *
     * @throws JsonException
     */
    public function testWritesTheRequirementBesideTheClass(): void
    {
        $document = (new DocumentBuilder(new Info('Shop', '1')))->build([
            new RouteDescription('/orders/{id}', ['get'], request: ShowOrder::class, requirements: ['id' => '{^(?:\d+)$}sD']),
            new RouteDescription('/carts/{id}', ['get'], request: ShowOrder::class),
        ]);

        self::assertStringContainsString(
            '"parameters":[{"required":true,"schema":{"allOf":[{"type":"integer"},{"pattern":"^(?:\\\d+)$"}]},"name":"id","in":"path"}]}},"/carts/{id}"',
            self::json($document),
        );
        self::assertStringContainsString(
            '"parameters":[{"required":true,"schema":{"type":"integer"},"name":"id","in":"path"}]}}},"components"',
            self::json($document),
        );
    }

    /**
     * Asked for, a pattern of a string gets an example: `examples` from 3.1, `example` before.
     *
     * @throws JsonException
     */
    public function testWritesAnExampleOfAPatternWhenAsked(): void
    {
        $routes = [new RouteDescription('/lines', ['get'], responses: [new ResponseDescription(200, PatternedLine::class, 'application/json')])];

        self::assertStringContainsString(
            '"sku":{"type":"string","examples":["A"],"pattern":"^[A-Z0-9\\\-]+(?=\\\n?$)"}',
            self::json((new DocumentBuilder(new Info('Shop', '1'), examples: true))->build($routes)),
        );
        self::assertStringContainsString(
            '"sku":{"type":"string","example":"A","pattern":"^[A-Z0-9\\\-]+(?=\\\n?$)"}',
            self::json((new DocumentBuilder(new Info('Shop', '1'), version: Version::V304, examples: true))->build($routes)),
        );
        self::assertStringNotContainsString('"example', self::json((new DocumentBuilder(new Info('Shop', '1')))->build($routes)));
    }

    /**
     * The PHPDoc of a field is the description of its parameter, or of the body the field is the whole of.
     *
     * @throws JsonException
     */
    public function testDescribesTheParametersAndTheBody(): void
    {
        $json = self::json((new DocumentBuilder(new Info('Shop', '1')))->build([
            new RouteDescription('/orders/{id}', ['put'], request: DescribedRequest::class),
        ]));

        foreach ([
            '"description":"The shop.","schema":{"type":"string"},"name":"X-Shop"',
            '"description":"The visit.","schema":{"type":"string"},"explode":false,"name":"visit"',
            '"description":"The order.","schema":{"type":"integer"},"name":"id"',
            '"description":"The page.","schema":{"type":"integer"},"name":"page"',
            '"schema":{"$ref":"#/components/schemas/Line"}}},"required":true,"description":"The line to add."}',
        ] as $part) {
            self::assertStringContainsString($part, $json);
        }

    }

    /**
     * A field of a header or a cookie of a response is written there, not into its body, and the document says so:
     * a header is required unless its field may be null, whatever default it has.
     *
     * @throws JsonException
     */
    public function testWritesTheHeadersOfAResponse(): void
    {
        self::assertSame(
            [
                'description' => 'Created',
                'headers' => [
                    'Location' => [
                        'required' => true,
                        'description' => 'Where the order is.',
                        'schema' => ['type' => 'string'],
                    ],
                    'Retry-After' => [
                        'schema' => [
                            'type' => ['integer', 'null'],
                        ],
                    ],
                    'X-Versions' => [
                        'required' => true,
                        'schema' => [
                            'type' => 'array',
                            'default' => [],
                            'items' => ['type' => 'integer'],
                        ],
                        'explode' => true,
                    ],
                    'etag' => [
                        'required' => true,
                        'schema' => ['type' => 'string', 'default' => ''],
                    ],
                    'Set-Cookie' => [
                        'description' => 'Sets the cookies: session, seen.',
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer'],
                                'note' => ['type' => 'string', 'default' => ''],
                            ],
                            'required' => ['id'],
                        ],
                    ],
                ],
            ],
            self::responses([new ResponseDescription(201, Created::class, 'application/json')])[201] ?? null,
        );
    }

    /**
     * A response of headers alone has no body.
     *
     * @throws JsonException
     */
    public function testWritesAResponseOfHeadersAlone(): void
    {
        self::assertSame(
            [
                'description' => 'Moved Permanently',
                'headers' => [
                    'Location' => [
                        'required' => true,
                        'description' => 'Where it is now.',
                        'schema' => ['type' => 'string'],
                    ],
                ],
            ],
            self::responses([new ResponseDescription(301, Moved::class, 'application/json')])[301] ?? null,
        );
    }

    /**
     * The field of #[Body] is the whole body; a class it holds is written there with all its fields.
     *
     * @throws JsonException
     */
    public function testWritesTheWholeBodyOfAResponse(): void
    {
        self::assertSame(
            [
                'description' => 'OK',
                'headers' => [
                    'X-Total' => [
                        'required' => true,
                        'schema' => ['type' => 'integer'],
                    ],
                ],
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'array',
                            'items' => ['$ref' => '#/components/schemas/Moved'],
                        ],
                    ],
                ],
            ],
            self::responses([new ResponseDescription(200, Listed::class, 'application/json')])[200] ?? null,
        );
    }

    /**
     * A header one of the classes of a response has not is not required; one of several has a schema of each.
     *
     * @throws JsonException
     */
    public function testWritesTheHeadersOfSeveralClasses(): void
    {
        self::assertSame(
            [
                'description' => 'OK',
                'headers' => [
                    'Location' => [
                        'required' => true,
                        'description' => 'Where the order is.',
                        'schema' => ['type' => 'string'],
                    ],
                    'Retry-After' => [
                        'description' => 'A date, or seconds.',
                        'schema' => [
                            'anyOf' => [
                                [
                                    'type' => ['integer', 'null'],
                                ],
                                ['type' => 'string'],
                            ],
                        ],
                    ],
                    'X-Versions' => [
                        'schema' => [
                            'type' => 'array',
                            'default' => [],
                            'items' => ['type' => 'integer'],
                        ],
                        'explode' => true,
                    ],
                    'etag' => [
                        'schema' => ['type' => 'string', 'default' => ''],
                    ],
                    'X-Trace' => ['schema' => []],
                    'Set-Cookie' => [
                        'description' => 'Sets the cookies: session, seen.',
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer'],
                                'note' => ['type' => 'string', 'default' => ''],
                            ],
                            'required' => ['id'],
                        ],
                    ],
                    'application/xml' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'integer'],
                                'note' => ['type' => 'string', 'default' => ''],
                            ],
                            'required' => ['id'],
                        ],
                    ],
                ],
            ],
            self::responses([
                new ResponseDescription(200, Created::class, 'application/json'),
                new ResponseDescription(200, Created::class, 'application/xml'),
                new ResponseDescription(200, Queued::class, 'application/json'),
            ])[200] ?? null,
        );
    }

    /**
     * A class of headers alone adds no body to those of the others, in its media type or another.
     *
     * @throws JsonException
     */
    public function testWritesTheHeadersOfClassesWithoutABody(): void
    {
        self::assertSame(
            [
                'description' => 'OK',
                'headers' => [
                    'Location' => ['description' => 'Where it is now.', 'schema' => ['type' => 'string']],
                    'Retry-After' => ['description' => 'A date, or seconds.', 'schema' => ['type' => 'string']],
                    'X-Trace' => ['schema' => []],
                ],
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Line']]],
            ],
            self::responses([
                new ResponseDescription(200, Moved::class, 'application/json'),
                new ResponseDescription(200, Line::class, 'application/json'),
                new ResponseDescription(200, Queued::class, 'application/xml'),
            ])[200] ?? null,
        );
    }

    /**
     * The schemas of components have no class whose response is not all its body, but one another class holds.
     */
    public function testLeavesAResponseOfHeadersOutOfTheSchemas(): void
    {
        $document = (new DocumentBuilder(new Info('Shop', '1')))->build([new RouteDescription('/x', ['get'], responses: [
            new ResponseDescription(200, Listed::class, 'application/json'),
            new ResponseDescription(201, Created::class, 'application/json'),
            new ResponseDescription(301, Moved::class, 'application/json'),
        ])]);

        self::assertSame(['Moved'], array_keys(array_diff_key($document->openapi->components->schemas->items ?? [], ['Problem' => 0, 'Error' => 0])));
    }

    public function testListsWhatTheSchemasCouldNotSay(): void
    {
        $document = (new DocumentBuilder(new Info('Shop', '1')))->build([
            new RouteDescription('/accounts', ['get'], responses: [new ResponseDescription(200, Account::class, 'application/json')]),
        ]);

        self::assertSame(['iban'], array_map(static fn(Unexpressed $item): string => $item->rule, $document->unexpressed));
    }

    /**
     * @throws JsonException
     */
    #[DataProvider('provideWritesTheRolesOfEachSchemeCases')]
    public function testWritesTheRolesOfEachScheme(AbstractSecurityScheme $scheme, Version $version, string $security): void
    {
        $document = (new DocumentBuilder(new Info('Shop', '1'), ['it' => $scheme], $version))->build([
            new RouteDescription('/orders', ['get'], access: new Access([new Requirement('it', ['orders:read'])])),
        ]);

        self::assertStringContainsString('"security":' . $security, self::json($document));
    }

    /**
     * @return iterable<string, array{AbstractSecurityScheme, Version, string}>
     */
    public static function provideWritesTheRolesOfEachSchemeCases(): iterable
    {
        $oauth2 = new Oauth2Scheme(Flows::createClientCredentials(
            new ClientCredentialsFlow('https://example.com/token', new Scopes(...['orders:read' => new Oauth2Scope('Read orders')])),
            null,
        ));
        $roles = '[{"it":["orders:read"]}]';
        $none = '[{"it":[]}]';

        yield 'api key' => [new ApiKeyScheme('X-Key', In::Header), Version::V310, $roles];

        yield 'http' => [new HttpSecurityScheme('digest'), Version::V310, $roles];

        yield 'basic' => [new BasicHttpSecurityScheme(), Version::V310, $roles];

        yield 'bearer' => [new BearerHttpSecurityScheme(), Version::V310, $roles];

        yield 'mutual tls' => [new MutualTlsSecurityScheme(), Version::V310, $roles];

        yield 'a role before 3.1' => [new BearerHttpSecurityScheme(), Version::V304, $none];

        // scopes are a word of every version
        yield 'oauth2 before 3.1' => [$oauth2, Version::V304, $roles];

        yield 'openid connect before 3.1' => [
            new OpenIdConnectSecurityScheme('https://example.com/.well-known/openid-configuration'),
            Version::V304,
            $roles,
        ];
    }

    public function testRefusesASchemeItIsNotGiven(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('There is no security scheme "session"; the schemes are bearer, key.');

        (new DocumentBuilder(new Info('Shop', '1'), [
            'bearer' => new BearerHttpSecurityScheme(),
            'key' => new ApiKeyScheme('X-Key', In::Header),
        ]))->build([new RouteDescription('/orders', ['get'], access: new Access([new Requirement('session')]))]);
    }

    public function testRefusesARoleOfASchemeItDoesNotKnow(): void
    {
        $scheme = new readonly class ('custom') extends AbstractSecurityScheme {};

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($scheme::class . ' is no security scheme of OpenAPI.');

        (new DocumentBuilder(new Info('Shop', '1'), ['custom' => $scheme]))->build([
            new RouteDescription('/orders', ['get'], access: new Access([new Requirement('custom', ['admin'])])),
        ]);
    }

    /**
     * The style of a cookie of 3.2 has no word before it: the document is refused, not written wrong.
     */
    public function testRefusesTheCookieStyleBefore32(): void
    {
        $document = (new DocumentBuilder(new Info('Shop', '1')))->build([
            new RouteDescription('/theme', ['get'], request: CookieStyled::class, consumes: []),
        ]);

        $this->expectException(InvalidArgumentOpenapiException::class);
        $this->expectExceptionMessage('The cookie style is only available since OpenAPI 3.2, got 3.1.0.');

        (new Builder(...['openapi.json' => $document->openapi]))->prepareToSave();
    }

    /**
     * @throws JsonException
     */
    public function testWritesTheCookieStyleOf32(): void
    {
        $json = self::json((new DocumentBuilder(new Info('Shop', '1'), version: Version::V320))->build([
            new RouteDescription('/theme', ['get'], request: CookieStyled::class, consumes: []),
        ]));

        self::assertStringContainsString('"explode":false,"style":"cookie","name":"theme","in":"cookie"', $json);
    }

    public function testRefusesARequestClassAnotherClassHolds(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'The request class ' . Filter::class . ' is also a field of another class, where it would be a schema '
            . 'with the fields of the path and the query in it: give that field a class of its own.',
        );

        (new DocumentBuilder(new Info('Shop', '1')))->build([new RouteDescription(
            '/reports',
            ['get'],
            request: Filter::class,
            consumes: [],
            responses: [new ResponseDescription(200, Report::class, 'application/json')],
        )]);
    }

    public function testRefusesASchemeWhenThereAreNone(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('There is no security scheme "session"; the schemes are none.');

        (new DocumentBuilder(new Info('Shop', '1')))->build([
            new RouteDescription('/orders', ['get'], access: new Access([new Requirement('session')])),
        ]);
    }

    public function testRefusesTwoRoutesOfOneOperation(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Two routes are GET /orders.');

        (new DocumentBuilder(new Info('Shop', '1')))->build([
            new RouteDescription('/orders', ['post', 'get']),
            new RouteDescription('/orders', ['get']),
        ]);
    }

    /**
     * @throws JsonException
     */
    public function testDescribesAStatusByItsReason(): void
    {
        $statuses = [200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content', 301 => 'Moved Permanently',
            302 => 'Found', 304 => 'Not Modified', 400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden',
            404 => 'Not Found', 409 => 'Conflict', 410 => 'Gone', 422 => 'Unprocessable Content',
            429 => 'Too Many Requests', 418 => 'Status 418'];
        $json = self::json((new DocumentBuilder(new Info('Shop', '1')))->build([new RouteDescription(
            '/teapot',
            ['get'],
            responses: array_map(static fn(int $status): ResponseDescription => new ResponseDescription($status), array_keys($statuses)),
        )]));

        foreach ($statuses as $status => $reason) {
            self::assertStringContainsString(\sprintf('"%d":{"description":"%s"}', $status, $reason), $json);
        }

        // in the order of the statuses, not of the declarations
        self::assertStringContainsString('"410":{"description":"Gone"},"418":{"description":"Status 418"}', $json);
    }

    /**
     * @return list<RouteDescription>
     */
    private static function routes(): array
    {
        $json = 'application/json';

        return [
            new RouteDescription(
                '/orders',
                ['get'],
                'orders',
                SearchOrders::class,
                consumes: [],
                responses: [new ResponseDescription(200, OrderView::class, $json)],
                tags: ['Orders'],
                summary: 'Find orders.',
                description: 'By their status, a page at a time.',
            ),
            new RouteDescription(
                '/orders',
                ['post'],
                'orders',
                CreateOrder::class,
                responses: [new ResponseDescription(201, OrderView::class, $json)],
                access: new Access([new Requirement('bearer', ['ROLE_ADMIN'])]),
                tags: ['Orders'],
            ),
            new RouteDescription(
                '/users/{user_id}/shops/{shop}/orders/{order}',
                ['put', 'patch'],
                'order_update',
                UpdateOrder::class,
                responses: [
                    new ResponseDescription(200, OrderView::class, $json),
                    new ResponseDescription(200, Line::class, $json),
                    new ResponseDescription(200, OrderView::class, 'application/xml'),
                    new ResponseDescription(204),
                ],
                access: new Access([new Requirement('bearer')], mayDeny: true),
                errors: ErrorFormat::Laravel,
                deprecated: true,
            ),
            new RouteDescription('/notes/{id}', ['put'], null, ReplaceNote::class, consumes: ['text/plain']),
            new RouteDescription(
                '/orders/{id}',
                ['delete'],
                'order_delete',
                ShowOrder::class,
                consumes: [],
                responses: [new ResponseDescription(404), new ResponseDescription(204)],
            ),
            new RouteDescription(
                '/shops/{shop}',
                ['patch'],
                'shop_rename',
                RenameShop::class,
                responses: [new ResponseDescription(200, OrderView::class, $json), new ResponseDescription(200)],
            ),
            // variables no request class describes: strings, of the pattern the route requires
            new RouteDescription('/blog/{page}.{_format}', ['get'], 'blog', requirements: ['page' => '{^(?:\d+)$}sD']),
            new RouteDescription(
                '/uploads',
                ['post'],
                'upload',
                Upload::class,
                consumes: ['multipart/form-data'],
                responses: [new ResponseDescription(204)],
                errors: ErrorFormat::Laravel,
            ),
            new RouteDescription('/health', ['get'], 'health'),
            new RouteDescription('/ping', ['get', 'head'], 'ping'),
            new RouteDescription('/a', ['get'], 'twice'),
            new RouteDescription('/b', ['get'], 'twice'),
        ];
    }

    /**
     * @throws JsonException
     */
    private static function json(Document $document): string
    {
        return json_encode(
            (new Builder(...['openapi.json' => $document->openapi]))->prepareToSave(),
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * The responses of a route as the document has them, by their statuses.
     *
     * @param list<ResponseDescription> $responses
     *
     * @return array<array-key, mixed>
     *
     * @throws JsonException
     */
    private static function responses(array $responses): array
    {
        /** @var array{'openapi.json': array{paths: array{'/x': array{get: array{responses: array<array-key, mixed>}}}}} $json */
        $json = json_decode(self::json((new DocumentBuilder(new Info('Shop', '1')))->build([
            new RouteDescription('/x', ['get'], responses: $responses),
        ])), true, flags: JSON_THROW_ON_ERROR);

        return $json['openapi.json']['paths']['/x']['get']['responses'];
    }
}
