<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Registry;

use EugeneErg\AssertOpenApi\SchemaName;

/**
 * A tree: the class holds itself, and its schema is named by the attribute.
 */
#[SchemaName('TreeNode')]
final readonly class Node
{
    public function __construct(
        public ?self $child = null,
    ) {}
}
