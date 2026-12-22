<?php

namespace BmltEnabled\Mayo\Tests\Unit\Rest\Helpers;

use BmltEnabled\Mayo\Rest\Helpers\DescriptionLinkifier;
use BmltEnabled\Mayo\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

class DescriptionLinkifierTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();

        // Core's make_clickable() (WordPress 7.2) reduced to its URL handling:
        // same tag splitting, URL pattern and parenthesis balancing. It leaves
        // out core's nested-link cleanup so the tests exercise our protection.
        Functions\when('make_clickable')->alias(function ($text) {
            $pattern = '~
                ([\\s(<.,;:!?])
                (
                    [\\w]{1,20}+://
                    (?=\S{1,2000}\s)
                    [\\w\\x80-\\xff#%\\~/@\\[\\]*(+=&$-]*+
                    (?:
                        [\'.,;:!?)]
                        [\\w\\x80-\\xff#%\\~/@\\[\\]*(+=&$-]++
                    )*
                )
                (\)?)
            ~xS';
            $link = function ($matches) {
                [, $before, $url, $after] = $matches;
                if ($after === ')' && strpos($url, '(')) {
                    $url .= $after;
                    $after = '';
                }
                while (substr_count($url, '(') < substr_count($url, ')')) {
                    $after = strrchr($url, ')') . $after;
                    $url = substr($url, 0, strrpos($url, ')'));
                }
                return $before . '<a href="' . $url . '">' . $url . '</a>' . $after;
            };

            $parts = preg_split('/(<[^<>]+>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $i => $part) {
                if ($i % 2 === 0) {
                    $parts[$i] = substr(preg_replace_callback($pattern, $link, " $part "), 1, -1);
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
     * @dataProvider punctuationProvider
     */
    public function testKeepsTrailingPunctuationOutOfLink(string $text, string $expected): void {
        $this->assertSame($expected, DescriptionLinkifier::linkify($text));
    }

    public static function punctuationProvider(): array {
        $link = '<a href="https://a.org/x">https://a.org/x</a>';

        return [
            'period' => ['Go to https://a.org/x.', "Go to $link."],
            'comma' => ['https://a.org/x, then', "$link, then"],
            'closing parenthesis' => ['(see https://a.org/x)', "(see $link)"],
            'parenthesis and period' => ['(see https://a.org/x).', "(see $link)."],
            'balanced parentheses stay' => [
                'https://a.org/x_(y).',
                '<a href="https://a.org/x_(y)">https://a.org/x_(y)</a>.',
            ],
            'before an existing link' => [
                'https://a.org/x, <a href="https://b.org">https://b.org</a>.',
                "$link, <a href=\"https://b.org\">https://b.org</a>.",
            ],
        ];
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
