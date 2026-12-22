<?php

namespace BmltEnabled\Mayo\Tests\Unit\Rest\Helpers;

use BmltEnabled\Mayo\Rest\Helpers\DescriptionLinkifier;
use BmltEnabled\Mayo\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

class DescriptionLinkifierTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();

        // Stand-in for core: links every bare URL outside a tag, with no
        // awareness of surrounding links, so the tests exercise our protection.
        Functions\when('make_clickable')->alias(function ($text) {
            $parts = preg_split('/(<[^<>]+>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $i => $part) {
                if ($i % 2 === 0) {
                    $parts[$i] = preg_replace('~https?://[^\s"\]]+~', '<a href="$0">$0</a>', $part);
                }
            }
            return implode('', $parts);
        });
        Functions\when('get_shortcode_regex')->justReturn('\[(box)[^\]]*\](?:.*?\[\/box\])?');
    }

    public function testLinksPlainTextUrl(): void {
        $this->assertSame(
            'Join <a href="https://zoom.us/j/1">https://zoom.us/j/1</a> now',
            DescriptionLinkifier::linkify('Join https://zoom.us/j/1 now')
        );
    }

    /**
     * @dataProvider untouchedProvider
     */
    public function testLeavesExistingMarkupAlone(string $html): void {
        $this->assertSame($html, DescriptionLinkifier::linkify($html));
    }

    public static function untouchedProvider(): array {
        return [
            'link with URL text' => ['<a href="https://a.org">https://a.org</a>'],
            'link with nested markup' => ['<a href="https://a.org"><strong>https://a.org</strong></a>'],
            'link with surrounding text' => ["<a\nhref='https://a.org'>Go to https://a.org today</a>"],
            'shortcode attribute' => ['[box text="see https://a.org now"]'],
            'link inside shortcode' => ['[box]<a href="https://a.org">https://a.org</a>[/box]'],
            'empty' => [''],
        ];
    }

    public function testLinksUrlNextToExistingLink(): void {
        $this->assertSame(
            '<a href="https://a.org">site</a> or <a href="https://b.org">https://b.org</a>',
            DescriptionLinkifier::linkify('<a href="https://a.org">site</a> or https://b.org')
        );
    }

    public function testRenderOnlyHooksTheContentWhileRendering(): void {
        $calls = [];
        $record = function ($name) use (&$calls) {
            return function (...$args) use (&$calls, $name) {
                $calls[] = [$name, ...$args];
                return $name === 'apply' ? $args[1] : true;
            };
        };
        Functions\when('add_filter')->alias($record('add'));
        Functions\when('apply_filters')->alias($record('apply'));
        Functions\when('remove_filter')->alias($record('remove'));

        $callback = [DescriptionLinkifier::class, 'linkify'];

        $this->assertSame('text', DescriptionLinkifier::render('text'));
        $this->assertSame([
            ['add', 'the_content', $callback, 9],
            ['apply', 'the_content', 'text'],
            ['remove', 'the_content', $callback, 9],
        ], $calls);
    }
}
