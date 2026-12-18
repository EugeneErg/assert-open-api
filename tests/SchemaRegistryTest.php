<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use EugeneErg\AssertOpenApi\Collector;
use EugeneErg\AssertOpenApi\SchemaBuilder;
use EugeneErg\AssertOpenApi\Scope;
use EugeneErg\AssertOpenApi\Shape;
use EugeneErg\AssertOpenApi\SchemaName;
use EugeneErg\AssertOpenApi\SchemaRegistry;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Account;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Attachment;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Sparse;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Line;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Misnamed;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Node;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Order;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Registry\Other\Order as OtherOrder;
use EugeneErg\AssertOpenApi\Unexpressed;
use EugeneErg\OpenApi\Builder;
use EugeneErg\OpenApi\Components;
use EugeneErg\OpenApi\Components\Schemas\Array\Schema as ArraySchema;
use EugeneErg\OpenApi\Components\Schemas\Object\Schema as ObjectSchema;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schemas;
use EugeneErg\OpenApi\Info;
use EugeneErg\OpenApi\Openapi;
use EugeneErg\OpenApi\Version;
use InvalidArgumentException;
use JsonException;
use LogicException;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Line as PatternedLine;
use EugeneErg\OpenApi\Components\Schemas\String\Schema as StringSchema;
use EugeneErg\AssertOpenApi\EcmaPattern;
use EugeneErg\AssertOpenApi\Note;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * One schema object for each class of a document, named once: what makes the document refer to it by $ref.
 *
 * @internal
 */
#[CoversClass(SchemaRegistry::class)]
#[CoversClass(SchemaName::class)]
#[CoversClass(Collector::class)]
#[CoversClass(SchemaBuilder::class)]
#[UsesClass(Scope::class)]
#[CoversClass(Shape::class)]
#[UsesClass(Unexpressed::class)]
#[UsesClass(EcmaPattern::class)]
#[UsesClass(Note::class)]
final class SchemaRegistryTest extends TestCase
{
    public function testBuildsEachClassOnce(): void
    {
        $registry = new SchemaRegistry([Order::class, Line::class]);
        $order = $registry->schemaOf(Order::class);
        $line = $registry->schemaOf(Line::class);

        self::assertInstanceOf(ObjectSchema::class, $order);
        self::assertSame($line, $order->properties->items['first']->schema ?? null);

        $lines = $order->properties->items['lines']->schema ?? null;
        self::assertInstanceOf(ArraySchema::class, $lines);
        self::assertSame($line, $lines->items);
        self::assertSame(['Order' => $order, 'Line' => $line], $registry->components);
        self::assertSame([Order::class => $order, Line::class => $line], $registry->schemas);
        self::assertSame([], $registry->unexpressed);
    }

    /**
     * An example of a pattern only when asked for.
     */
    public function testWritesAnExampleOnlyWhenAsked(): void
    {
        $examples = static function (SchemaRegistry $registry): mixed {
            $line = $registry->schemaOf(PatternedLine::class);
            $sku = $line instanceof ObjectSchema ? $line->properties->items['sku']->schema ?? null : null;

            return $sku instanceof StringSchema ? $sku->examples?->items : false;
        };

        self::assertNull($examples(new SchemaRegistry([PatternedLine::class])));
        self::assertSame(['A'], $examples(new SchemaRegistry([PatternedLine::class], examples: true)));
    }

    public function testListsWhatTheSchemasCouldNotSay(): void
    {
        $unexpressed = (new SchemaRegistry([Account::class]))->unexpressed;

        self::assertSame(['iban'], array_map(static fn(Unexpressed $item): string => $item->rule, $unexpressed));
    }

    /**
     * A file is the bytes of a part of multipart/form-data: format binary before 3.1, a content media type from it.
     *
     * @throws JsonException
     */
    #[DataProvider('provideDescribesAFileAsBytesCases')]
    public function testDescribesAFileAsBytes(Version $version, string $file, string $nullable): void
    {
        $registry = new SchemaRegistry([Attachment::class], version: $version);
        $json = self::document($registry, $version);

        self::assertStringContainsString('"Attachment":{"type":"object","properties":{"psr":' . $file, $json);
        self::assertStringContainsString('"more":{"type":"array","items":' . $file . '}', $json);
        self::assertStringContainsString('"preview":' . $nullable, $json);
        self::assertSame([], $registry->unexpressed);
    }

    /**
     * @return iterable<string, array{Version, string, string}>
     */
    public static function provideDescribesAFileAsBytesCases(): iterable
    {
        yield '3.1' => [
            Version::V310,
            '{"type":"string","contentMediaType":"application/octet-stream"}',
            '{"type":["string","null"],"contentMediaType":"application/octet-stream"}',
        ];

        yield '3.0' => [
            Version::V304,
            '{"type":"string","format":"binary"}',
            '{"type":"string","nullable":true,"format":"binary"}',
        ];
    }

    /**
     * #[OmitNulls] leaves a null field out: it is never null, and it may be absent.
     *
     * @throws JsonException
     */
    public function testDescribesAClassWithoutItsNulls(): void
    {
        self::assertStringContainsString(
            '"Sparse":{"type":"object","properties":{"id":{"type":"string"},"note":{"type":"string"},"code":{"type":"string"},'
            . '"line":{"$ref":"#/components/schemas/Line"}},"required":["id","code"]}',
            self::document(new SchemaRegistry([Sparse::class]), Version::V310),
        );
    }

    public function testKnowsTheClassesAFieldHolds(): void
    {
        self::assertSame(
            [Line::class => Line::class, Node::class => Node::class],
            (new SchemaRegistry([Order::class, Node::class]))->held,
        );
    }

    public function testKnowsTheClassesTheGivenOnesHold(): void
    {
        $registry = new SchemaRegistry([Order::class]);

        self::assertSame(['Order', 'Line'], array_keys($registry->components));
        self::assertSame($registry->components['Line'] ?? null, $registry->schemaOf(Line::class));
    }

    /**
     * The point of it all: the document says $ref, and the schema of a class is written once.
     *
     * @throws JsonException
     */
    public function testMakesTheDocumentReferToTheClasses(): void
    {
        $registry = new SchemaRegistry([Order::class]);
        $document = json_encode((new Builder(...['openapi.json' => new Openapi(
            info: new Info(title: 'Orders', version: '1'),
            components: new Components(schemas: new Schemas(...$registry->components)),
            version: Version::V310,
        )]))->prepareToSave(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"first":{"$ref":"#/components/schemas/Line"}', $document);
        self::assertStringContainsString('"items":{"$ref":"#/components/schemas/Line"}', $document);
        self::assertStringContainsString('"Line":{"type":"object"', $document);
    }

    /**
     * @throws JsonException
     */
    private static function document(SchemaRegistry $registry, Version $version): string
    {
        return json_encode((new Builder(...['openapi.json' => new Openapi(
            info: new Info(title: 'Orders', version: '1'),
            components: new Components(schemas: new Schemas(...$registry->components)),
            version: $version,
        )]))->prepareToSave(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public function testNamesAClassByItsAttribute(): void
    {
        $registry = new SchemaRegistry([Node::class], static fn(string $class): string => 'Named');

        self::assertSame(['TreeNode'], array_keys($registry->components));
    }

    public function testNamesAClassByTheNamer(): void
    {
        $registry = new SchemaRegistry(
            [Order::class],
            static fn(string $class): string => 'Shop.' . Collector::name($class),
        );

        self::assertSame(['Shop.Order', 'Shop.Line'], array_keys($registry->components));
    }

    public function testRefusesTwoClassesOfOneName(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'The classes ' . Order::class . ' and ' . OtherOrder::class . ' are both the schema Order: give one of '
            . 'them #[' . SchemaName::class . '(\'...\')].',
        );

        new SchemaRegistry([Order::class, OtherOrder::class]);
    }

    public function testRefusesANameOfTheNamerThatIsNoName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The schema name "App\Order" is not a name of components: letters, digits, ".", "_" and "-".',
        );

        new SchemaRegistry([Line::class], static fn(string $class): string => 'App\Order');
    }

    public function testRefusesAnAttributeThatIsNoName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The schema name "Not a name" is not a name of components');

        new SchemaRegistry([Misnamed::class]);
    }

    public function testTakesEveryCharacterOfAName(): void
    {
        self::assertSame('aZ09._-', (new SchemaName('aZ09._-'))->name);
    }

    public function testRefusesAClassItDoesNotKnow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The class ' . Node::class . ' is not one of the registry, nor held by one of them.');

        (new SchemaRegistry([Order::class]))->schemaOf(Node::class);
    }
}
