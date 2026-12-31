<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\OpenApi\Serialization\Decoders;
use RuntimeException;

/**
 * The file of an older document of the API the routes are laid into, for a command: DocumentMerger over a path.
 * The file is JSON or, by its name, YAML — read by ext-yaml, or by symfony/yaml where the extension is not there.
 *
 *     $merged = (new BaseDocument('legacy.yaml'))->merge($document, 'openapi.yaml');
 */
final readonly class BaseDocument
{
    public function __construct(public string $path) {}

    /**
     * @param string $written the path the result is to be written to: it cannot be the base, or the routes left out
     *                        of the code later would stay in the document for ever
     *
     * @throws RuntimeException a base that is the document written, that cannot be read, or that is YAML with
     *                          nothing to read it
     * @throws MergeException   a base that cannot be one document with the routes
     */
    public function merge(Document $document, string $written): MergedDocument
    {
        $base = realpath($this->path);
        $content = $base === false || !is_file($base) ? false : file_get_contents($base);

        if ($content === false) {
            throw new RuntimeException(\sprintf('Cannot read the base %s.', $this->path));
        }

        // the document written may not be there yet: then it is not the base
        if ($base === realpath($written)) {
            throw new RuntimeException(\sprintf(
                'The base %s is the document written: give the older document, kept apart, or the routes left out would stay in it.',
                $this->path,
            ));
        }

        return (new DocumentMerger())->merge($document, $content, Decoders::of($base));
    }
}
