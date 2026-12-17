<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Http;

use EugeneErg\AssertOpenApi\Http\DocumentFile;
use EugeneErg\OpenApi\Info;
use EugeneErg\OpenApi\Openapi;
use EugeneErg\OpenApi\Version;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(DocumentFile::class)]
final class DocumentFileTest extends TestCase
{
    private string $directory = '';

    #[Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/document-file-' . uniqid();
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach (['openapi.json', 'docs/openapi.yaml', 'docs/openapi.YML', 'docs'] as $name) {
            $path = $this->directory . '/' . $name;
            is_dir($path) ? rmdir($path) : (is_file($path) && unlink($path));
        }

        is_dir($this->directory) && rmdir($this->directory);
    }

    /**
     * @throws RuntimeException
     */
    public function testJson(): void
    {
        $file = new DocumentFile($this->directory . '/openapi.json');
        $openapi = new Openapi(new Info('Shop', '1'), version: Version::V310);

        self::assertFalse($file->isCurrent($openapi));

        $file->write($openapi);

        self::assertTrue($file->isCurrent($openapi));
        self::assertSame(['openapi' => '3.1.0', 'info' => ['title' => 'Shop', 'version' => '1'], 'paths' => []], json_decode((string) file_get_contents($file->path), true));
        self::assertFalse($file->isCurrent(new Openapi(new Info('Shop', '2'), version: Version::V310)));
        self::assertSame(file_get_contents($file->path), $file->encode($openapi));
    }

    /**
     * @throws RuntimeException
     */
    public function testYamlInADirectoryOfItsOwn(): void
    {
        foreach (['docs/openapi.yaml', 'docs/openapi.YML'] as $name) {
            $file = new DocumentFile($this->directory . '/' . $name);
            $file->write(new Openapi(new Info('Shop', '1'), version: Version::V310));

            self::assertSame("openapi: 3.1.0\ninfo:\n  title: Shop\n  version: \"1\"\npaths: {}\n", file_get_contents($file->path));
        }
    }

    /**
     * @throws RuntimeException
     */
    public function testAFileThatCannotBeWritten(): void
    {
        mkdir($this->directory . '/openapi.json', 0o775, true);

        $this->expectExceptionObject(new RuntimeException('Cannot write ' . $this->directory . '/openapi.json.'));

        try {
            @(new DocumentFile($this->directory . '/openapi.json'))->write(new Openapi(new Info('Shop', '1')));
        } finally {
            rmdir($this->directory . '/openapi.json');
        }
    }

    /**
     * @throws RuntimeException
     */
    public function testADirectoryThatCannotBeMade(): void
    {
        mkdir($this->directory, 0o775, true);
        touch($this->directory . '/docs');

        $this->expectExceptionObject(new RuntimeException(\sprintf('Cannot make the directory %1$s/docs of %1$s/docs/openapi.yaml.', $this->directory)));

        try {
            (new DocumentFile($this->directory . '/docs/openapi.yaml'))->write(new Openapi(new Info('Shop', '1')));
        } finally {
            unlink($this->directory . '/docs');
        }
    }
}
