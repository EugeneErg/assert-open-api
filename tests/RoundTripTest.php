<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use EugeneErg\AssertOpenApi\PcrePattern;
use EugeneErg\Assert\Assert;
use EugeneErg\AssertOpenApi\Collector;
use EugeneErg\AssertOpenApi\Export;
use EugeneErg\AssertOpenApi\Import;
use EugeneErg\AssertOpenApi\Importer;
use EugeneErg\AssertOpenApi\SchemaBuilder;
use EugeneErg\AssertOpenApi\SchemaExporter;
use EugeneErg\AssertOpenApi\SchemaImporter;
use EugeneErg\AssertOpenApi\Scope;
use EugeneErg\AssertOpenApi\Shape;
use EugeneErg\OpenApi\Builder;
use EugeneErg\OpenApi\Components;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schemas;
use EugeneErg\OpenApi\Info;
use EugeneErg\OpenApi\Openapi;
use EugeneErg\OpenApi\Reader;
use EugeneErg\OpenApi\Version;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use JsonException;

/**
 * A rule written to a document and read back checks the same data.
 *
 * @internal
 */
#[CoversClass(SchemaExporter::class)]
#[CoversClass(Collector::class)]
#[CoversClass(Scope::class)]
#[CoversClass(Shape::class)]
#[CoversClass(SchemaBuilder::class)]
#[CoversClass(Export::class)]
#[CoversClass(SchemaImporter::class)]
#[CoversClass(Importer::class)]
#[CoversClass(Import::class)]
#[CoversClass(PcrePattern::class)]
final class RoundTripTest extends TestCase
{
    /**
     * @throws JsonException
     */
    public function testARuleComesBackFromItsDocument(): void
    {
        $rule = Assert::all(
            Assert::keys(Assert::value(), ['name', 'email'], ['age', 'tags', 'role', 'scores', 'ids']),
            Assert::key('name')->isString()->length()->between(1, 50),
            Assert::key('email')->email(),
            Assert::key('age')->optional()->isInteger()->greaterThanOrEqual(18),
            Assert::key('tags')->optional()->each(Assert::isString(Assert::value())),
            Assert::key('role')->nullable()->in(['admin', 'user']),
            Assert::key('scores')->optional()->rule(Assert::all(
                Assert::eachKey(Assert::ref('scores'), Assert::that(Assert::value())->isString()->length()->lessThanOrEqual(3)),
                Assert::each(Assert::ref('scores'), Assert::isInteger(Assert::value())),
            )),
            Assert::key('ids')->optional()->rule(Assert::eachKey(Assert::ref('ids'), Assert::isInteger(Assert::value()))),
        );
        $openapi = new Openapi(
            info: new Info('test', '1'),
            components: new Components(schemas: new Schemas(User: (new SchemaExporter())->export($rule)->schema)),
            version: Version::V311,
        );
        $json = (string) json_encode((new Builder(...['openapi.json' => $openapi]))->prepareToSave()['openapi.json'] ?? null, JSON_THROW_ON_ERROR);
        $documents = Reader::readAll(['openapi.json' => $json]);
        self::assertArrayHasKey('openapi.json', $documents);
        $schemas = $documents['openapi.json']->components->schemas->items;
        self::assertArrayHasKey('User', $schemas);
        $import = (new SchemaImporter())->import($schemas['User']);

        self::assertSame([], $import->unexpressed);

        foreach ([
            ['name' => 'Ann', 'email' => 'ann@example.com'],
            ['name' => 'Ann', 'email' => 'ann@example.com', 'age' => 30, 'tags' => ['a'], 'role' => null],
            ['name' => '', 'email' => 'ann'],
            ['email' => 'ann@example.com', 'age' => 17, 'role' => 'root', 'extra' => 1],
            ['name' => 5, 'email' => 'ann@example.com', 'tags' => [1]],
            ['name' => 'Ann', 'email' => 'ann@example.com', 'scores' => ['abc' => 1], 'ids' => [7 => 'x']],
            ['name' => 'Ann', 'email' => 'ann@example.com', 'scores' => ['abcd' => 1]],
            ['name' => 'Ann', 'email' => 'ann@example.com', 'scores' => [7 => 1]],
            ['name' => 'Ann', 'email' => 'ann@example.com', 'scores' => ['a' => 'x']],
            ['name' => 'Ann', 'email' => 'ann@example.com', 'ids' => ['a' => 1]],
        ] as $data) {
            self::assertSame($rule->validate($data), $import->rule->validate($data), (string) json_encode($data));
        }
    }
}
