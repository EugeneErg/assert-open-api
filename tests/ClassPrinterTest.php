<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests;

use EugeneErg\Assert\Rule;
use EugeneErg\AssertOpenApi\ClassPrinter;
use EugeneErg\AssertOpenApi\Code;
use EugeneErg\AssertOpenApi\Import;
use EugeneErg\AssertOpenApi\Importer;
use EugeneErg\AssertOpenApi\RulePrinter;
use EugeneErg\AssertOpenApi\SchemaImporter;
use EugeneErg\AssertOpenApi\Unexpressed;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use EugeneErg\OpenApi\Reader;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 */
#[CoversClass(ClassPrinter::class)]
#[CoversClass(SchemaImporter::class)]
#[CoversClass(Importer::class)]
#[CoversClass(Import::class)]
#[CoversClass(Unexpressed::class)]
#[CoversClass(RulePrinter::class)]
#[CoversClass(Code::class)]
final class ClassPrinterTest extends TestCase
{
    public function testWritesAClass(): void
    {
        $code = (new ClassPrinter())->print(self::schemas([
            'User' => [
                'type' => 'object',
                'required' => ['name'],
                'properties' => ['name' => ['type' => 'string'], 'age' => ['type' => 'integer', 'format' => 'decimal']],
            ],
            'user_address' => ['type' => 'string', 'format' => 'date-*/'],
            'user' => ['type' => 'boolean'],
            'USER' => ['type' => 'null'],
            'aBc' => ['type' => 'null'],
            'abc' => ['type' => 'null'],
            '2fa' => new stdClass(),
            '-' => ['type' => 'integer'],
        ]), 'App\Validation\Schemas');

        self::assertSame(<<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Validation;

            use EugeneErg\Assert\Assert;
            use EugeneErg\Assert\Rule;

            /**
             * Rules of OpenAPI schemas, written by eugene-erg/assert-open-api.
             */
            final class Schemas
            {
                /**
                 * The schema User.
                 *
                 * Not checked:
                 * - age, format: Assert has no rule for the format decimal
                 */
                public static function user(): Rule
                {
                    return Assert::that(Assert::value())
                        ->type('array|object')
                        ->rule(
                            Assert::all(
                                Assert::key('name')->exists()->isString(),
                                Assert::key('age')->optional()->isInteger(),
                            ),
                        );
                }

                /**
                 * The schema user_address.
                 *
                 * Not checked:
                 * - format: Assert has no rule for the format date-* /
                 */
                public static function userAddress(): Rule
                {
                    return Assert::isString(Assert::value());
                }

                /**
                 * The schema user.
                 */
                public static function user2(): Rule
                {
                    return Assert::isBool(Assert::value());
                }

                /**
                 * The schema USER.
                 */
                public static function uSER3(): Rule
                {
                    return Assert::isNull(Assert::value());
                }

                /**
                 * The schema aBc.
                 */
                public static function aBc(): Rule
                {
                    return Assert::isNull(Assert::value());
                }

                /**
                 * The schema abc.
                 */
                public static function abc2(): Rule
                {
                    return Assert::isNull(Assert::value());
                }

                /**
                 * The schema 2fa.
                 */
                public static function schema2fa(): Rule
                {
                    return Assert::type(Assert::value(), 'mixed');
                }

                /**
                 * The schema -.
                 */
                public static function schema(): Rule
                {
                    return Assert::isInteger(Assert::value());
                }
            }

            PHP, $code);
    }

    public function testWritesCodeThatRuns(): void
    {
        $code = (new ClassPrinter())->print(self::schemas(['Name' => ['type' => 'string', 'minLength' => 2]]), '\Generated\Rules\Names');

        eval(substr($code, \strlen('<?php')));

        $factory = 'Generated\Rules\Names::name';
        self::assertIsCallable($factory);
        $rule = $factory();
        self::assertInstanceOf(Rule::class, $rule);
        self::assertTrue($rule->validate('ab'));
        self::assertFalse($rule->validate('a'));
    }

    public function testWritesAClassWithoutANamespace(): void
    {
        $code = (new ClassPrinter())->print([], 'Rules');

        self::assertSame("<?php\n\ndeclare(strict_types=1);\n\nuse EugeneErg\\Assert\\Assert;\nuse EugeneErg\\Assert\\Rule;\n\n/**\n * Rules of OpenAPI schemas, written by eugene-erg/assert-open-api.\n */\nfinal class Rules\n{\n}\n", $code);
    }

    #[DataProvider('provideRefusesANameThatIsNoClassNameCases')]
    public function testRefusesANameThatIsNoClassName(string $class): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('"%s" is not a name of a class.', $class));

        (new ClassPrinter())->print([], $class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRefusesANameThatIsNoClassNameCases(): iterable
    {
        yield 'empty' => [''];

        yield 'a digit first' => ['App\1Rules'];

        yield 'a trailing separator' => ['App\Rules\\'];

        yield 'a dash' => ['App\Ru-les'];

        yield 'two separators' => ['App\\\Rules'];

        yield 'something before' => [' Rules'];

        yield 'something after' => ['Rules '];
    }

    /**
     * @param array<string, array<mixed>|stdClass> $schemas
     *
     * @return array<array-key, AbstractSchema>
     */
    private static function schemas(array $schemas): array
    {
        $document = ['openapi' => '3.1.1', 'info' => ['title' => 'test', 'version' => '1'], 'paths' => new stdClass(), 'components' => ['schemas' => $schemas]];
        $documents = Reader::readAll(['openapi.json' => (string) json_encode($document)]);
        self::assertArrayHasKey('openapi.json', $documents);

        return $documents['openapi.json']->components->schemas->items;
    }
}
