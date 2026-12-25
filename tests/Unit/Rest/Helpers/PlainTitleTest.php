<?php

namespace BmltEnabled\Mayo\Tests\Unit\Rest\Helpers;

use BmltEnabled\Mayo\Rest\Helpers\PlainTitle;
use BmltEnabled\Mayo\Tests\Unit\TestCase;

class PlainTitleTest extends TestCase {

    /** @dataProvider ordinaryTitles */
    public function testKeepsOrdinaryTitles(string $stored, string $expected): void {
        $this->assertSame($expected, PlainTitle::from($stored));
    }

    public function ordinaryTitles(): array {
        return [
            'ampersand' => ['Q&amp;A Night', 'Q&A Night'],
            'typographic quote' => ['Women&#8217;s Meeting', 'Women’s Meeting'],
            'heart' => ['&lt;3 Valentine Dance', '<3 Valentine Dance'],
            'comparison' => ['Under 5 < 10 > 3', 'Under 5 < 10 > 3'],
            'unicode' => ['Reunión 🎉', 'Reunión 🎉'],
            'formatting tags are dropped, their text stays' => ['<em>Big</em> Day', 'Big Day'],
        ];
    }

    /** @dataProvider markup */
    public function testNeverYieldsMarkup(string $stored): void {
        $title = PlainTitle::from($stored);

        // Also once a client decodes it again, as older versions of Mayo do.
        foreach ([$title, html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8')] as $text) {
            $this->assertDoesNotMatchRegularExpression('~<[a-z/!?]~i', $text);
        }
    }

    public function markup(): array {
        $img = '<img src=x onerror=alert(1)>';
        $deep = $img;
        for ($i = 0; $i < 9; $i++) {
            $deep = htmlspecialchars($deep);
        }
        return [
            'encoded' => ['Picnic &lt;img src=x onerror=alert(1)&gt;'],
            'numeric entities' => ['&#60;img src=x onerror=alert(1)&#62;'],
            'double encoded' => ['&amp;lt;img src=x onerror=alert(1)&amp;gt;'],
            'deeply encoded' => [$deep],
            'raw' => [$img],
            'nested' => ['<<b>img src=x onerror=alert(1)>'],
            'unterminated' => ['<img src=x onerror=alert(1) '],
            'doubled bracket' => ['<<<img src=x onerror=alert(1) '],
            'an entity joined by a removed tag' => ['&l&lt;b&gt;t;img src=x onerror=alert(1)&g&lt;b&gt;t;'],
            'an entity joined by a removed bracket' => ['&<lt;img src=x onerror=alert(1)&<gt;'],
            'uppercase entities' => ['&LT;img src=x onerror=alert(1)&GT;'],
            'closing and comment' => ['</h2><!-- x'],
        ];
    }

    public function testNonTextBecomesEmpty(): void {
        $this->assertSame('', PlainTitle::from(null));
        $this->assertSame('', PlainTitle::from(['rendered' => 'x']));
    }
}
