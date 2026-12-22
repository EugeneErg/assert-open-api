<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\AssertOpenApi\Http\Docblock;
use ReflectionClass;
use ReflectionParameter;
use ReflectionProperty;

/**
 * What the PHPDoc says of a field of a class, for its description in the document: the text of the PHPDoc of the
 * property, else of its `@var`, else of its `@param` in the PHPDoc of the constructor.
 *
 * The PHPDoc of the class itself is not read: it speaks to those who work on the class, not to those who call the API.
 *
 * @internal
 */
final readonly class FieldDoc
{
    /** a type of PHPDoc: spaces only within brackets, around | and &, and after the colon of a callable */
    private const string TYPE = '(?:\s*[|&]\s*|(?<b>[(<{\[](?:[^()<>{}\[\]]|(?&b))*[)>}\]])(?::\s*)?|[^\s$(<{\[])++';

    /**
     * @param class-string $class the class the field is of: its constructor, not the one of a parent, has the `@param`
     */
    public static function of(string $class, ReflectionParameter|ReflectionProperty $member): ?string
    {
        $comment = $member instanceof ReflectionProperty ? $member->getDocComment() : false;
        $docblock = Docblock::parse($comment);

        if ($docblock->summary !== null) {
            return $docblock->summary . ($docblock->description === null ? '' : "\n\n" . $docblock->description);
        }

        $constructor = (new ReflectionClass($class))->getConstructor();

        return self::text(Docblock::tags($comment, 'var'), '(?:\$\w+)?')
            ?? self::text(Docblock::tags($constructor?->getDocComment() ?? false, 'param'), '\$' . $member->getName());
    }

    /**
     * The text after the type and the variable of the first tag that names the variable, a pattern.
     *
     * @param list<string> $tags
     */
    private static function text(array $tags, string $variable): ?string
    {
        foreach ($tags as $tag) {
            if (preg_match('~^(?:' . self::TYPE . ')?\s*' . $variable . '(?:\s+(?:-\s+)?(?<text>\S.*))?$~', $tag, $match) === 1) {
                return $match['text'] ?? null;
            }
        }

        return null;
    }
}
