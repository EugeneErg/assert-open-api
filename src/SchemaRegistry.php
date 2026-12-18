<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use Closure;
use EugeneErg\Assert\Assert;
use EugeneErg\AssertHttp\Attributes\OmitNulls;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use EugeneErg\OpenApi\Version;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;

/**
 * The schemas of the classes of a whole document, each built once: the class has one schema object wherever it is
 * used, so the document refers to it by $ref. The classes they hold are in it too, named as well.
 *
 * A schema is named by #[SchemaName] on its class, else by the namer, else by the short name of the class. Two
 * classes of one name are an error, not a suffix: a suffix would change as classes come and go, and break the
 * clients generated from the document.
 */
final readonly class SchemaRegistry
{
    /** @var array<class-string, AbstractSchema> */
    public array $schemas;

    /** @var array<string, AbstractSchema> the schemas by their names, for components.schemas */
    public array $components;

    /** @var array<class-string, class-string> the classes a field of another class holds */
    public array $held;

    /** @var list<Unexpressed> what of the classes the schemas could not say */
    public array $unexpressed;

    /** @var list<Note> what of the classes the schemas say that is worth a second look */
    public array $notes;

    /**
     * @param list<class-string>                 $classes
     * @param null|Closure(class-string): string $namer    the name of a class without #[SchemaName]
     * @param Version                            $version  the version the schemas are for
     * @param bool                               $examples an example of each pattern of a string, the simplest string
     *                                                     it matches; off, as an example is read as a promise
     */
    public function __construct(array $classes, ?Closure $namer = null, Version $version = Version::V310, bool $examples = false)
    {
        $collector = new Collector();

        foreach ($classes as $class) {
            $collector->visit(Assert::attributes($class), new Shape(), new Scope());
        }

        foreach ($collector->classes as $class => $shape) {
            if ((new ReflectionClass($class))->getAttributes(OmitNulls::class) !== []) {
                self::omitNulls($shape);
            }
        }

        $builder = new SchemaBuilder($collector->classes, $version, $examples);
        $schemas = [];
        $components = [];
        $owners = [];

        foreach (array_keys($collector->classes) as $class) {
            $shape = new Shape();
            $shape->class = $class;
            $schemas[$class] = $builder->build($shape);
            $name = self::name($class, $namer);

            if (isset($owners[$name])) {
                throw new LogicException(\sprintf(
                    'The classes %s and %s are both the schema %s: give one of them #[%s(\'...\')].',
                    $owners[$name],
                    $class,
                    $name,
                    SchemaName::class,
                ));
            }

            $owners[$name] = $class;
            $components[$name] = $schemas[$class];
        }

        $this->schemas = $schemas;
        $this->components = $components;
        $this->unexpressed = $collector->unexpressed;
        $this->notes = $collector->notes;
        $held = [];

        // each class is asked for once by the loop above; more than once, a field holds it as well
        foreach ($builder->uses as $class => $uses) {
            if ($uses > 1) {
                $held[$class] = $class;
            }
        }

        $this->held = $held;
    }

    /**
     * The schema of a class the registry was given, or of one these hold.
     *
     * @param class-string $class
     */
    public function schemaOf(string $class): AbstractSchema
    {
        return $this->schemas[$class] ?? throw new InvalidArgumentException(\sprintf(
            'The class %s is not one of the registry, nor held by one of them.',
            $class,
        ));
    }

    /**
     * A class of #[OmitNulls] leaves out a field that is null: the field is never null, and it may be absent.
     */
    private static function omitNulls(Shape $shape): void
    {
        $required = [];

        foreach ($shape->required as $key) {
            if (!($shape->properties[$key] ?? new Shape())->nullable) {
                $required[] = $key;
            }
        }

        $shape->required = $required;

        foreach ($shape->properties as $property) {
            $property->nullable = false;
        }
    }

    /**
     * @param class-string                       $class
     * @param null|Closure(class-string): string $namer
     */
    private static function name(string $class, ?Closure $namer): string
    {
        foreach ((new ReflectionClass($class))->getAttributes(SchemaName::class) as $attribute) {
            return $attribute->newInstance()->name;
        }

        if ($namer === null) {
            return Collector::name($class);
        }

        $name = $namer($class);

        // the same check as the attribute, for a name the namer made
        return (new SchemaName($name))->name;
    }
}
