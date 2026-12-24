<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use EugeneErg\AssertOpenApi\Note;
use EugeneErg\AssertOpenApi\EcmaPattern;
use Closure;
use Countable;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Attributes\Date;
use EugeneErg\Assert\Attributes\DateTime as DateTimeOf;
use EugeneErg\Assert\Expressions\Ref;
use EugeneErg\Assert\Rule;
use EugeneErg\Assert\Rules\Sequence;
use EugeneErg\Assert\Rules\Nested;
use EugeneErg\AssertOpenApi\Collector;
use EugeneErg\AssertOpenApi\Export;
use EugeneErg\AssertOpenApi\SchemaBuilder;
use EugeneErg\AssertOpenApi\SchemaExporter;
use EugeneErg\AssertOpenApi\Scope;
use EugeneErg\AssertOpenApi\Shape;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Category;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Closed;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Customer;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Line;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Order;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Settings;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Status;
use EugeneErg\AssertOpenApi\Unexpressed;
use EugeneErg\OpenApi\Builder;
use EugeneErg\OpenApi\Components;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schemas;
use EugeneErg\OpenApi\Info;
use EugeneErg\OpenApi\Openapi;
use EugeneErg\OpenApi\Version;
use JsonException;
use EugeneErg\AssertOpenApi\FieldDoc;
use EugeneErg\AssertOpenApi\Http\Docblock;
use EugeneErg\AssertOpenApi\DefaultValue;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Classes of attributes become components, referred to by $ref.
 *
 * @internal
 */
#[CoversClass(SchemaExporter::class)]
#[CoversClass(Collector::class)]
#[CoversClass(Scope::class)]
#[CoversClass(Shape::class)]
#[UsesClass(FieldDoc::class)]
#[UsesClass(DefaultValue::class)]
#[UsesClass(Docblock::class)]
#[CoversClass(SchemaBuilder::class)]
#[CoversClass(Export::class)]
#[CoversClass(Unexpressed::class)]
#[CoversClass(EcmaPattern::class)]
#[CoversClass(Note::class)]
final class ClassesTest extends TestCase
{
    /**
     * @throws JsonException
     */
    public function testAClassAndTheClassesInside(): void
    {
        $export = (new SchemaExporter())->export(Assert::attributes(Order::class));

        self::assertSame([], $export->unexpressed);
        self::assertSame(['Line', 'Order'], array_keys($export->components));
        self::assertSame($export->components['Order'] ?? null, $export->schema);
        self::assertSame([
            'Line' => [
                'type' => 'object',
                'properties' => [
                    'sku' => ['type' => 'string', 'pattern' => '^[A-Z0-9\-]+(?=\n?$)'],
                    'qty' => ['type' => 'integer', 'minimum' => 0, 'exclusiveMinimum' => true],
                    'limit' => ['type' => 'integer', 'default' => 100, 'maximum' => 1000],
                ],
                'required' => ['sku', 'qty'],
            ],
            'Order' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 36],
                    'lines' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Line'], 'minItems' => 1],
                    'status' => ['type' => 'string', 'enum' => ['new', 'paid']],
                    'gift' => ['nullable' => true, 'allOf' => [['$ref' => '#/components/schemas/Line']]],
                    'email' => ['type' => 'string', 'nullable' => true, 'format' => 'email'],
                ],
                'required' => ['id', 'lines', 'status'],
            ],
        ], self::render($export, Version::V303));
    }

    /**
     * @throws JsonException
     */
    public function testAClassOfNoOtherKeys(): void
    {
        $export = (new SchemaExporter())->export(Assert::attributes(Closed::class));

        self::assertSame([], $export->unexpressed);
        self::assertSame([
            'Closed' => [
                'type' => 'object',
                'properties' => ['order_id' => ['type' => 'string'], 'note' => ['type' => ['string', 'null']]],
                'required' => ['order_id'],
                'additionalProperties' => false,
            ],
        ], self::render($export, Version::V310));
    }

    /**
     * @throws JsonException
     */
    public function testAClassThatHoldsItself(): void
    {
        $export = (new SchemaExporter())->export(Assert::attributes(Category::class));

        self::assertSame([], $export->unexpressed);
        self::assertSame([
            'Category' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'pattern' => '\S'],
                    'children' => ['type' => 'array', 'default' => [], 'items' => ['$ref' => '#/components/schemas/Category']],
                ],
                'required' => ['name'],
            ],
        ], self::render($export, Version::V310));
    }

    /**
     * @throws JsonException
     */
    public function testAClassAtAKey(): void
    {
        $export = (new SchemaExporter())->export(Assert::all(new Nested(Assert::ref('line'), Line::class)));

        self::assertSame(['Line'], array_keys($export->components));
        self::assertSame([], $export->unexpressed);
        self::assertSame(
            ['type' => 'object', 'properties' => ['line' => ['$ref' => '#/components/schemas/Line']], 'required' => ['line']],
            self::render(new Export($export->schema, components: ['Test' => $export->schema, ...$export->components]), Version::V303)['Test'] ?? null,
        );
    }

    /**
     * @throws JsonException
     */
    public function testAClassWithoutProperties(): void
    {
        $export = (new SchemaExporter())->export(Assert::attributes(stdClass::class));

        self::assertSame(['stdClass' => ['type' => 'object']], self::render($export, Version::V303));
    }

    /**
     * @throws JsonException
     */
    public function testDefaultsAreNotRequired(): void
    {
        $export = (new SchemaExporter())->export(Assert::attributes(Settings::class));

        $schema = self::render($export, Version::V303)['Settings'] ?? null;

        self::assertIsArray($schema);
        self::assertSame(['second', 'fourth'], $schema['required'] ?? null);
    }

    /**
     * @throws JsonException
     */
    public function testKeysOtherThanTheNames(): void
    {
        $schema = self::render((new SchemaExporter())->export(Assert::attributes(Customer::class)), Version::V303)['Customer'] ?? null;

        self::assertIsArray($schema);
        self::assertSame(['first_name', 'mail', 'order_count'], array_keys((array) ($schema['properties'] ?? [])));
        self::assertSame(['first_name', 'mail'], $schema['required'] ?? null);
    }

    public function testAClassOutsideTheValue(): void
    {
        $export = (new SchemaExporter())->export(new Nested(Assert::parent(1, 'a'), Line::class));

        self::assertSame([], $export->components);
        self::assertEquals([new Unexpressed('', 'attributes', 'a value outside the one checked')], $export->unexpressed);
    }

    public function testShortNames(): void
    {
        self::assertSame('Order', Collector::name(Order::class));
        self::assertSame('stdClass', Collector::name(stdClass::class));
    }

    /**
     * A date of a class is a string in JSON, not a condition on an object of PHP.
     *
     * @throws JsonException
     */
    public function testADateIsAString(): void
    {
        $dated = new class (new DateTimeImmutable(), new DateTime()) {
            public function __construct(
                #[Date]
                public DateTimeImmutable $day,
                #[DateTimeOf]
                public DateTime $time,
                public ?DateTimeInterface $any = null,
            ) {}
        };
        $export = (new SchemaExporter())->export(Assert::attributes($dated::class));
        $schema = self::schema($export);

        self::assertSame([], $export->unexpressed);
        self::assertSame(
            ['day' => ['type' => 'string', 'format' => 'date'], 'time' => ['type' => 'string', 'format' => 'date-time']],
            array_intersect_key(\is_array($schema['properties'] ?? null) ? $schema['properties'] : [], ['day' => 1, 'time' => 1]),
        );
        self::assertStringNotContainsString('"if"', json_encode($schema, JSON_THROW_ON_ERROR));
    }

    /**
     * What a value of a class is read from is the value itself: no JSON is the object.
     *
     * @param Closure(): Rule $object
     *
     * @throws JsonException
     */
    #[DataProvider('provideAnObjectNoJsonBecomesCases')]
    public function testAnObjectNoJsonBecomes(Closure $object): void
    {
        $exporter = new SchemaExporter();
        $value = Assert::regex(Assert::value(), '/^a/');
        $export = $exporter->export(Assert::when(Assert::isObject(Assert::value()), $object(), $value));

        self::assertSame(self::schema($exporter->export($value)), self::schema($export));
        self::assertSame([], $export->unexpressed);
    }

    /**
     * @return iterable<string, array{Closure(): Rule}>
     */
    public static function provideAnObjectNoJsonBecomesCases(): iterable
    {
        yield 'a class' => [static fn(): Rule => Assert::instanceOf(Assert::value(), self::class)];

        yield 'an interface' => [static fn(): Rule => Assert::instanceOf(Assert::value(), Countable::class)];

        yield 'the attributes of a class' => [static fn(): Rule => Assert::attributes(Line::class)];

        yield 'what is read itself' => [static fn(): Rule => Assert::when(Assert::isObject(Assert::value()), Assert::instanceOf(Assert::value(), self::class), Assert::isInt(Assert::value()))];
    }

    /**
     * A class with a constructor and a method that reads a value takes either.
     *
     * @throws JsonException
     */
    public function testAClassOrAValueItIsReadFrom(): void
    {
        $class = Assert::attributes(Line::class);
        $value = Assert::regex(Assert::value(), '/^a/');
        $exporter = new SchemaExporter();

        self::assertSame(
            self::schema($exporter->export(Assert::any($class, $value))),
            self::schema($exporter->export(Assert::when(Assert::type(Assert::value(), 'array|object'), $class, $value))),
        );
        // with nothing else, or another rule, it is a condition
        foreach ([Assert::when(Assert::type(Assert::value(), 'array|object'), $class), Assert::when(Assert::type(Assert::value(), 'array|object'), Assert::unique(Assert::value()), $value)] as $rule) {
            self::assertStringContainsString('"if"', json_encode(self::schema($exporter->export($rule)), JSON_THROW_ON_ERROR));
        }
    }

    /**
     * A rule like the one of an enum, but not it, stays a condition.
     *
     * @param Closure(): Rule $rule
     *
     * @throws JsonException
     */
    #[DataProvider('provideLooksLikeAnEnumCases')]
    public function testLooksLikeAnEnum(Closure $rule): void
    {
        $exporter = new SchemaExporter();
        $else = Assert::in(Assert::value(), ['a']);

        self::assertNotSame(self::schema($exporter->export($else)), self::schema($exporter->export($rule())));
    }

    /**
     * @return iterable<string, array{Closure(): Rule}>
     */
    public static function provideLooksLikeAnEnumCases(): iterable
    {
        $value = static fn(): Ref => Assert::value();
        $enum = static fn(): Rule => Assert::instanceOf($value(), Status::class);
        $values = static fn(): Rule => Assert::in($value(), ['a']);

        yield 'no else' => [static fn(): Rule => Assert::when(Assert::isObject($value()), $enum())];

        yield 'a condition of another rule' => [static fn(): Rule => Assert::when(Assert::exists($value()), $enum(), $values())];

        yield 'a condition of its own' => [static fn(): Rule => Assert::when(new Sequence(Assert::isObject($value())), $enum(), $values())];

        yield 'a condition on another type' => [static fn(): Rule => Assert::when(Assert::isArray($value()), $enum(), $values())];

        yield 'then of its own' => [static fn(): Rule => Assert::when(Assert::isObject($value()), new Sequence($enum()), $values())];

        yield 'then of another rule' => [static fn(): Rule => Assert::when(Assert::isObject($value()), Assert::exists($value()), $values())];

        yield 'then of no class' => [static fn(): Rule => Assert::when(Assert::isObject($value()), Assert::isInt($value()), $values())];

        yield 'then of a class' => [static fn(): Rule => Assert::when(Assert::isObject($value()), Assert::instanceOf($value(), stdClass::class), $values())];
    }

    /**
     * The schema as JSON, in OpenAPI 3.1 which says conditions.
     *
     * @return array<array-key, mixed>
     *
     * @throws JsonException
     */
    private static function schema(Export $export): array
    {
        $schema = self::render(new Export($export->schema, components: ['Test' => $export->schema]), Version::V310)['Test'] ?? null;
        self::assertIsArray($schema);

        return $schema;
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws JsonException
     */
    private static function render(Export $export, Version $version): array
    {
        $openapi = new Openapi(
            info: new Info('test', '1'),
            components: new Components(schemas: new Schemas(...$export->components)),
            version: $version,
        );
        $files = (new Builder(...['openapi.json' => $openapi]))->prepareToSave();
        $document = json_decode((string) json_encode($files['openapi.json'] ?? null), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $components = $document['components'] ?? null;
        self::assertIsArray($components);
        $schemas = $components['schemas'] ?? null;
        self::assertIsArray($schemas);

        // @var array<string, mixed> $schemas
        return $schemas;
    }
}
