<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;

/**
 * Turns an OpenAPI schema into a rule that checks the data the schema describes.
 *
 * What Assert has no rule for (multipleOf, uniqueItems, patternProperties...) stays out of
 * the rule and is listed in the import, so nothing is lost silently.
 */
final readonly class SchemaImporter
{
    public function import(AbstractSchema $schema): Import
    {
        $importer = new Importer();
        $rule = $importer->chain($schema, Importer::start([]), [], '') ?? Importer::anything([]);

        return new Import($rule, $importer->unexpressed);
    }
}
