<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\OpenApi\Builder;
use EugeneErg\OpenApi\Openapi;
use EugeneErg\OpenApi\Serialization\JsonEncoder;
use EugeneErg\OpenApi\Serialization\YamlEncoder;
use RuntimeException;

/**
 * The file a document of the routes is kept in, in the repository: JSON, or YAML for a name ending in .yaml or
 * .yml. The commands of the adapters write it, and tell whether it is the document of the routes as they are now,
 * for a CI that refuses a document left behind the code.
 *
 *     $file = new DocumentFile('openapi.json');
 *     $file->isCurrent($document->openapi) || $file->write($document->openapi);
 */
final readonly class DocumentFile
{
    public function __construct(
        public string $path,
    ) {}

    /**
     * The text of the document as this file holds it: the document of the routes, or that document merged into
     * an older one.
     */
    public function encode(MergedDocument|Openapi $document): string
    {
        $name = basename($this->path);
        $encoder = preg_match('{\.ya?ml$}i', $name) === 1 ? new YamlEncoder() : new JsonEncoder();

        if ($document instanceof MergedDocument) {
            return $document->encode($encoder);
        }

        // one document and no files of its own: the one text the builder gives
        return implode('', (new Builder(...[$name => $document]))->encode('', $encoder));
    }

    /**
     * Whether the file holds this document already.
     */
    public function isCurrent(MergedDocument|Openapi $document): bool
    {
        return is_file($this->path) && file_get_contents($this->path) === $this->encode($document);
    }

    /**
     * @throws RuntimeException a file that cannot be written
     */
    public function write(MergedDocument|Openapi $document): void
    {
        $directory = \dirname($this->path);

        if (!is_dir($directory) && !@mkdir($directory, recursive: true)) {
            throw new RuntimeException(\sprintf('Cannot make the directory %s of %s.', $directory, $this->path));
        }

        if (file_put_contents($this->path, $this->encode($document)) === false) {
            throw new RuntimeException(\sprintf('Cannot write %s.', $this->path));
        }
    }
}
