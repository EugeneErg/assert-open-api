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
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Described;
use EugeneErg\OpenApi\Components\Schemas\Object\Property;
use EugeneErg\AssertOpenApi\FieldDoc;
use EugeneErg\AssertOpenApi\Http\Docblock;
use EugeneErg\AssertOpenApi\Tests\Fixtures\Classes\Defaulted;
use EugeneErg\AssertOpenApi\DefaultValue;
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
#[CoversClass(FieldDoc::class)]
#[UsesClass(DefaultValue::class)]
#[UsesClass(Docblock::class)]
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
     * The description of a field is on its schema; of several types or parts, on the schema around them; of a class,
     * around the reference, which has no siblings in 3.0.
     *
     * @throws JsonException
     */
    public function testDescribesTheFields(): void
    {
        $schema = (new SchemaRegistry([Described::class]))->schemaOf(Described::class);
        self::assertInstanceOf(ObjectSchema::class, $schema);
        self::assertNull($schema->description);

        $descriptions = array_map(static fn(Property $property): ?string => $property->schema->description, $schema->properties->items);

        self::assertSame([
            'city' => "The city of the shop.\n\nAs the post\nwrites it.",
            'code' => 'its code',
            'first' => 'the line sold first',
            // a parameter of the path has its description itself
            'id' => null,
            'line' => 'the line sold most',
            'mixed' => 'Of an empty string too.',
            'name' => 'the name of the shop, as its sign has it',
            'online' => 'Whether it sells online.',
            'phone' => 'The phone, for the couriers.',
            'plain' => null,
            'rating' => 'Out of five.',
            'stock' => 'the stock, by the code of the goods',
            'undocumented' => null,
            'weight' => 'Of whole kilograms.',
        ], self::sorted(array_diff_key($descriptions, ['kind' => 0, 'status' => 0, 'nothing' => 0])));

        self::assertSame(
            [
                'code' => '{"description":"its code","anyOf":[{"type":"string"},{"type":"integer"}]}',
                'first' => '{"description":"the line sold first","allOf":[{"$ref":"#/components/schemas/Line"}]}',
                'line' => '{"description":"the line sold most","anyOf":[{"$ref":"#/components/schemas/Line"},{"type":"null"}]}',
                'kind' => '{"description":"The kind.","allOf":[{"type":"string","enum":["a","b"]},{"type":"string","pattern":"[a-z]$"}]}',
                'nothing' => '{"type":"null","description":"Of the old API."}',
                'status' => '{"type":"string","description":"whether it is open","enum":["new","paid"]}',
            ],
            self::written(Described::class, ['code', 'first', 'line', 'kind', 'nothing', 'status']),
        );
    }

    /**
     * The default of a field is on its schema when it is a value of it: none for null, for an object, for a value the
     * rules refuse.
     *
     * @throws JsonException
     */
    public function testWritesTheDefaults(): void
    {
        self::assertSame(
            [
                'name' => '{"type":"string","default":"x"}',
                'page' => '{"type":"integer","default":1}',
                'rate' => '{"default":0.5,"anyOf":[{"type":"integer"},{"type":"number"}]}',
                'whole' => '{"default":2,"anyOf":[{"type":"integer"},{"type":"number"}]}',
                'none' => '{"type":["string","null"]}',
                'some' => '{"type":["string","null"],"default":"y"}',
                'status' => '{"type":"string","default":"paid","enum":["new","paid"]}',
                'since' => '{"type":"string"}',
                'tags' => '{"type":"array","default":["a","b"],"items":{"type":"string"}}',
                'stock' => '{"type":"object","default":{"a":1}}',
                'empty' => '{"type":"object","default":{}}',
                'dates' => '{"type":"array","items":{"anyOf":[{"type":["string","null"]},{"type":["number","null"]},{"type":["boolean","null"]},{"type":["array","null"]},{"type":["object","null"]}]}}',
                'code' => '{"default":5,"anyOf":[{"type":"string"},{"type":"integer"}]}',
                'level' => '{"type":"integer","default":2,"enum":[1,2]}',
                'half' => '{"type":"number","default":2.5,"enum":[1,2.5]}',
                'one' => '{"type":"number","default":1,"enum":[1,2.5]}',
                'on' => '{"type":"boolean","default":true,"const":true}',
                'either' => '{"type":"boolean","default":false}',
                'mixed' => '{"default":2,"enum":["1",2]}',
                'loose' => '{"enum":["1",2]}',
                'refused' => '{"type":"string","const":"a"}',
                'composed' => '{"default":"b","allOf":[{"type":"string","enum":["a","b"]},{"type":"string","pattern":"[a-z]$"}]}',
                'integer' => '{"type":"integer"}',
                'string' => '{"type":"string"}',
                'number' => '{"type":"number"}',
                'fraction' => '{"type":"number","default":0.5}',
                'count' => '{"type":"number","default":3}',
                'boolean' => '{"type":"boolean"}',
                'list' => '{"type":"array","items":{"type":"string"}}',
                'map' => '{"type":"object"}',
                'later' => '{"type":"boolean","default":false}',
            ],
            self::written(Defaulted::class, [
                'name', 'page', 'rate', 'whole', 'none', 'some', 'status', 'since', 'tags', 'stock', 'empty', 'dates', 'code', 'level', 'half', 'one',
                'on', 'either', 'mixed', 'loose', 'refused', 'composed', 'integer', 'string', 'number', 'fraction', 'count', 'boolean', 'list', 'map', 'later',
            ]),
        );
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
        self::assertStringContainsString('"more":{"type":"array","default":[],"items":' . $file . '}', $json);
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

    /**
     * @param array<array-key, ?string> $values
     *
     * @return array<array-key, ?string>
     */
    private static function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }

    /**
     * The schemas of the fields as the document has them.
     *
     * @param class-string $class
     * @param list<string> $keys
     *
     * @return array<string, string>
     *
     * @throws JsonException
     */
    private static function written(string $class, array $keys): array
    {
        $registry = new SchemaRegistry([$class]);
        $document = (new Builder(...['a' => new Openapi(
            version: Version::V310,
            info: new Info('Shop', '1'),
            components: new Components(schemas: Schemas::fromArray($registry->components)),
        )]))->prepareToSave()['a'] ?? null;
        $document = json_decode(json_encode($document, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $written = [];

        foreach ($keys as $key) {
            // @phpstan-ignore-next-line
            $written[$key] = json_encode($document->components->schemas->{Collector::name($class)}->properties->{$key}, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        return $written;
    }
}
