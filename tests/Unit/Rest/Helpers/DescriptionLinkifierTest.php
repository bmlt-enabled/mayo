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
            'shortcode and URL in one attribute' => [
                '<img src="x" alt="[box] https://a.org/onerror=alert(1)//x">',
            ],
            'escaped shortcode and URL in one attribute' => [
                '<p title="[[box]] https://a.org/onmouseover=alert(1)//x">x</p>',
            ],
            'angle brackets and URL in attributes' => [
                '<img alt="a < b https://a.org/onerror=alert(1)//" title=\'a > b https://a.org\'>',
            ],
            'stray quote in tag' => ['<p a" title="x > https://a.org/onclick=alert(1)//">x</p>'],
            'unterminated attribute' => ['<p title="x > https://a.org/'],
            'comment' => ['<!-- <p> https://a.org -->'],
            'raw text element' => ['<textarea><p title="</textarea><p title="> https://a.org">x</p>'],
            'code' => ['<pre><b>x</b> https://a.org</pre>'],
            'content between shortcode tags' => ['[box]<p>https://a.org</p>[/box]'],
            'empty' => [''],
        ];
    }

    public function testLinksUrlNextToExistingLink(): void {
        $this->assertSame(
            '<a href="https://a.org">site</a> or <a href="https://b.org">https://b.org</a>',
            DescriptionLinkifier::linkify('<a href="https://a.org">site</a> or https://b.org')
        );
    }

    /**
     * @dataProvider boundaryProvider
     */
    public function testLinkEndsAtBoundaryCharacter(string $boundary): void {
        $link = '<a href="https://zoom.us/j/1">https://zoom.us/j/1</a>';

        $this->assertSame(
            "<p>$link$boundary</p>",
            DescriptionLinkifier::linkify("<p>https://zoom.us/j/1$boundary</p>")
        );
        $this->assertSame(
            "$link$boundary now",
            DescriptionLinkifier::linkify("https://zoom.us/j/1$boundary now")
        );
    }

    public static function boundaryProvider(): array {
        return [
            'nbsp entity' => ['&nbsp;'],
            'nbsp then text' => ['&nbsp;now'],
            'numeric nbsp' => ['&#160;'],
            'hex nbsp' => ['&#xA0;'],
            'raw nbsp' => ["\u{00A0}now"],
            'closing double quote' => ["\u{201D}"],
            'closing single quote' => ["\u{2019}"],
            'ellipsis' => ["\u{2026}"],
            'encoded greater-than' => ['&gt;'],
            'em dash then text' => ["\u{2014}then"],
            'em dash entity' => ['&mdash;then'],
            'unmatched closing bracket' => [']'],
            'closing bracket and period' => ['].'],
        ];
    }

    public function testLinksUrlInStraightQuotes(): void {
        $this->assertSame(
            'Visit "<a href="https://a.org/x">https://a.org/x</a>".',
            DescriptionLinkifier::linkify('Visit "https://a.org/x".')
        );
    }

    public function testKeepsMatchedBracketsInUrl(): void {
        $url = 'https://a.org/?ids[]=1&f[0]';

        $this->assertSame("<a href=\"$url\">$url</a>", DescriptionLinkifier::linkify($url));
    }

    public function testKeepsEncodedAmpersandInUrl(): void {
        $this->assertSame(
            '<a href="https://a.org/?a=1&amp;b=2">https://a.org/?a=1&amp;b=2</a>',
            str_replace('&#038;', '&amp;', DescriptionLinkifier::linkify('https://a.org/?a=1&amp;b=2'))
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

        $this->assertSame('text', DescriptionLinkifier::render($this->createMockPost(['ID' => 1, 'post_content' => 'text'])));
        $this->assertSame([
            ['add', 'the_content', $callback, 9],
            ['apply', 'the_content', 'text'],
            ['remove', 'the_content', $callback, 9],
        ], $calls);
    }

    /**
     * Public submissions store "[" as an entity, padded before WordPress 7.2.
     *
     * @dataProvider encodedBrackets
     */
    public function testLinksNextToAnEncodedBracket(string $bracket): void {
        $this->assertSame(
            "Zoom $bracket<a href=\"https://zoom.us/j/1\">https://zoom.us/j/1</a>]",
            DescriptionLinkifier::linkify("Zoom {$bracket}https://zoom.us/j/1]")
        );
        $this->assertSame(
            "<a href=\"https://x.org/?a{$bracket}k]=1\">https://x.org/?a{$bracket}k]=1</a>",
            str_replace('&#038;', '&', DescriptionLinkifier::linkify("https://x.org/?a{$bracket}k]=1"))
        );
    }

    public function encodedBrackets(): array {
        return [['&#91;'], ['&#091;']];
    }
}
