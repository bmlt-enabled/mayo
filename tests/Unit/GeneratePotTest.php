<?php

namespace BmltEnabled\Mayo\Tests\Unit;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Tests for `scripts/generate-pot.php --check`, used by `make pot-check` (#420).
 */
class GeneratePotTest extends PHPUnitTestCase {

    private static $generated;
    private $potFile;

    public static function setUpBeforeClass(): void {
        parent::setUpBeforeClass();
        [$code, $output] = self::runScript([]);
        self::assertSame(0, $code, $output);
        self::$generated = $output;
    }

    protected function setUp(): void {
        parent::setUp();
        $this->potFile = tempnam(sys_get_temp_dir(), 'mayo-pot-');
    }

    protected function tearDown(): void {
        if (file_exists($this->potFile)) {
            unlink($this->potFile);
        }
        parent::tearDown();
    }

    public function testFreshTemplatePasses(): void {
        [$code, $output] = $this->check(self::$generated);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('is up to date', $output);
    }

    public function testLineReferencesDateAndLineEndingsAreIgnored(): void {
        $pot = preg_replace('/^(#: .+):\d+$/m', '$1:99999', self::$generated);
        $pot = preg_replace('/POT-Creation-Date: [^\\\\]+/', 'POT-Creation-Date: 2001-01-01 00:00+0000', $pot);
        $pot = str_replace("\n", "\r\n", $pot);
        $this->assertNotSame(self::$generated, $pot);

        [$code, $output] = $this->check($pot);

        $this->assertSame(0, $code, $output);
    }

    public function testMissingStringFails(): void {
        $pot = str_replace("msgid \"Save as location\"\nmsgstr \"\"\n", '', self::$generated, $count);
        $this->assertSame(1, $count);

        [$code, $output] = $this->check($pot);

        $this->assertSame(1, $code);
        $this->assertStringContainsString("Missing from the template:\nmsgid \"Save as location\"", $output);
        $this->assertStringNotContainsString('No longer in the source', $output);
    }

    public function testStaleStringFails(): void {
        [$code, $output] = $this->check(self::$generated . "#: gone.php:1\nmsgid \"Gone\"\nmsgstr \"\"\n\n");

        $this->assertSame(1, $code);
        $this->assertStringContainsString("No longer in the source:\nmsgid \"Gone\"", $output);
        $this->assertStringNotContainsString('Missing from the template', $output);
    }

    public function testEmptyTemplateFails(): void {
        [$code, $output] = $this->check('');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('is out of date', $output);
    }

    public function testMissingFileFails(): void {
        unlink($this->potFile);

        [$code, $output] = self::runScript(['--check', $this->potFile]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot read', $output);
    }

    private function check(string $pot): array {
        file_put_contents($this->potFile, $pot);
        return self::runScript(['--check', $this->potFile]);
    }

    /**
     * @return array{0:int,1:string} Exit code and combined output.
     */
    private static function runScript(array $args): array {
        $script  = dirname(__DIR__, 2) . '/scripts/generate-pot.php';
        $command = array_map('escapeshellarg', array_merge([PHP_BINARY, $script], $args));
        $pipe    = popen(implode(' ', $command) . ' 2>&1', 'r');
        $output  = stream_get_contents($pipe);
        return [pclose($pipe), $output];
    }
}
