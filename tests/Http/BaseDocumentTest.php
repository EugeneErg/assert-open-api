<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Http;

use EugeneErg\AssertOpenApi\Http\BaseDocument;
use EugeneErg\AssertOpenApi\Http\Document;
use EugeneErg\AssertOpenApi\Http\DocumentMerger;
use EugeneErg\AssertOpenApi\Http\MergedDocument;
use EugeneErg\AssertOpenApi\Http\MergeException;
use EugeneErg\OpenApi\Info;
use EugeneErg\OpenApi\Openapi;
use EugeneErg\OpenApi\Serialization\JsonEncoder;
use EugeneErg\OpenApi\Version;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(BaseDocument::class)]
#[UsesClass(Document::class)]
#[UsesClass(DocumentMerger::class)]
#[UsesClass(MergedDocument::class)]
#[UsesClass(MergeException::class)]
final class BaseDocumentTest extends TestCase
{
    private const string JSON = '{"openapi": "3.1.0", "info": {"title": "Old", "version": "1"}, "paths": {"/legacy": {"get": {"responses": {"204": {"description": "Gone"}}}}}}';

    private const string YAML = "openapi: 3.1.0\ninfo: { title: Old, version: '1' }\npaths:\n  /legacy: { get: { responses: { '204': { description: Gone } } } }\n";

    private string $directory = '';

    #[Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/base-document-' . uniqid();
        mkdir($this->directory);
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach (['legacy.json', 'legacy.yaml', 'legacy.yml', 'openapi.json'] as $name) {
            is_file($this->directory . '/' . $name) && unlink($this->directory . '/' . $name);
        }

        rmdir($this->directory);
    }

    /**
     * @throws JsonException
     * @throws RuntimeException
     */
    #[DataProvider('provideLaidIntoAFileCases')]
    public function testLaidIntoAFile(string $name, string $content): void
    {
        $base = new BaseDocument($this->file($name, $content));
        $merged = json_decode($base->merge(self::document(), $this->directory . '/openapi.json')->encode(new JsonEncoder()), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([
            'openapi' => '3.1.0',
            'info' => ['title' => 'Shop', 'version' => '2'],
            'paths' => ['/legacy' => ['get' => ['responses' => ['204' => ['description' => 'Gone']]]]],
            'components' => [],
        ], $merged);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLaidIntoAFileCases(): iterable
    {
        yield 'json' => ['legacy.json', self::JSON];

        yield 'yaml' => ['legacy.yaml', self::YAML];

        yield 'yml' => ['legacy.yml', self::YAML];
    }

    /**
     * @throws RuntimeException
     */
    public function testAnotherFileMayBeThereAlready(): void
    {
        $base = new BaseDocument($this->file('legacy.json', self::JSON));

        self::assertSame([], $base->merge(self::document(), $this->file('openapi.json', self::JSON))->warnings);
    }

    /**
     * @throws RuntimeException
     */
    public function testTheDocumentWrittenIsNoBase(): void
    {
        $path = $this->file('openapi.json', self::JSON);

        $this->expectExceptionObject(new RuntimeException(
            'The base ' . $path . ' is the document written: give the older document, kept apart, or the routes left out would stay in it.',
        ));

        (new BaseDocument($path))->merge(self::document(), $this->directory . '/./openapi.json');
    }

    /**
     * @throws RuntimeException
     */
    #[DataProvider('provideNoFileCases')]
    public function testNoFile(string $name): void
    {
        $path = $this->directory . $name;

        $this->expectExceptionObject(new RuntimeException('Cannot read the base ' . $path . '.'));

        (new BaseDocument($path))->merge(self::document(), $this->directory . '/openapi.json');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideNoFileCases(): iterable
    {
        yield 'nothing there' => ['/none.json'];

        yield 'a directory' => [''];
    }

    /**
     * @throws RuntimeException
     */
    public function testNoDocument(): void
    {
        $this->expectException(MergeException::class);
        $this->expectExceptionMessage('base: Document is not valid YAML');

        (new BaseDocument($this->file('legacy.yaml', 'a: [b')))->merge(self::document(), 'openapi.json');
    }

    private static function document(): Document
    {
        return new Document(new Openapi(new Info('Shop', '2'), version: Version::V310), []);
    }

    private function file(string $name, string $content): string
    {
        file_put_contents($this->directory . '/' . $name, $content);

        return $this->directory . '/' . $name;
    }
}
