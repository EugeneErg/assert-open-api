<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use InvalidArgumentException;

/**
 * Writes the rules of schemas as a PHP class: a static method per schema.
 *
 *     $code = (new ClassPrinter())->print($openapi->components->schemas->items, 'App\Validation\Schemas');
 *     file_put_contents('src/Validation/Schemas.php', $code);
 *
 * What a rule could not say of its schema is listed in the comment of its method.
 */
final readonly class ClassPrinter
{
    /**
     * @param array<array-key, AbstractSchema> $schemas the schemas by name, as in components.schemas
     * @param string                           $class   the name of the class, with its namespace
     *
     * @throws InvalidArgumentException when the name of the class is not one PHP takes
     */
    public function print(array $schemas, string $class): string
    {
        if (preg_match('/^\\\?((?:[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\\\)*)([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)$/', $class, $parts) !== 1) {
            throw new InvalidArgumentException(\sprintf('"%s" is not a name of a class.', $class));
        }

        $namespace = rtrim($parts[1], '\\');
        $methods = [];
        $names = [];

        foreach ($schemas as $schema => $definition) {
            $method = self::method((string) $schema, $names);
            $names[] = $method;
            $methods[] = self::body((string) $schema, $method, (new SchemaImporter())->import($definition));
        }

        return "<?php\n\ndeclare(strict_types=1);\n\n"
            . ($namespace === '' ? '' : "namespace {$namespace};\n\n")
            . "use EugeneErg\\Assert\\Assert;\nuse EugeneErg\\Assert\\Rule;\n\n"
            . "/**\n * Rules of OpenAPI schemas, written by eugene-erg/assert-open-api.\n */\n"
            . "final class {$parts[2]}\n{\n" . implode("\n", $methods) . "}\n";
    }

    private static function body(string $schema, string $method, Import $import): string
    {
        $comment = '     * The schema ' . self::comment($schema) . ".\n";

        if ($import->unexpressed !== []) {
            $comment .= "     *\n     * Not checked:\n";

            foreach ($import->unexpressed as $item) {
                $comment .= '     * - ' . self::comment(($item->path === '' ? '' : $item->path . ', ') . $item->rule . ': ' . $item->reason) . "\n";
            }
        }

        return "    /**\n{$comment}     */\n    public static function {$method}(): Rule\n    {\n"
            . '        return ' . (new RulePrinter())->print($import->rule, 8) . ";\n    }\n";
    }

    /**
     * The name of a method for a schema: user_address and User-Address are userAddress, 2fa is schema2fa.
     *
     * @param list<string> $taken the names given already
     */
    private static function method(string $schema, array $taken): string
    {
        preg_match_all('/[a-zA-Z0-9]+/', $schema, $words);
        $name = lcfirst(implode('', array_map(ucfirst(...), $words[0])));
        // a name of a schema is made of letters, digits, ".", "_" and "-": a method cannot start with a digit
        $name = preg_match('/^[a-zA-Z]/', $name) === 1 ? $name : 'schema' . $name;
        $unique = $name;

        for ($number = 2; \in_array(strtolower($unique), array_map(strtolower(...), $taken), true); ++$number) {
            $unique = $name . $number;
        }

        return $unique;
    }

    /**
     * Text that cannot close the comment it is in.
     */
    private static function comment(string $text): string
    {
        return str_replace(['*/', "\n"], ['* /', ' '], $text);
    }
}
