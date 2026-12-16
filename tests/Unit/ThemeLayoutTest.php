<?php

namespace BmltEnabled\Mayo\Tests\Unit;

use BmltEnabled\Mayo\ThemeLayout;
use Brain\Monkey\Functions;

/**
 * Mayo's page templates must keep the active theme's header and footer on
 * both classic and block themes (#371).
 */
class ThemeLayoutTest extends TestCase {

    /**
     * Order in which the layout functions were called.
     *
     * @var string[]
     */
    private $calls = [];

    protected function setUp(): void {
        parent::setUp();
        $this->calls = [];

        $calls = &$this->calls;
        Functions\when('get_stylesheet')->justReturn('twentytwentyfive');
        Functions\when('wp_json_encode')->alias(function ($data) {
            return json_encode($data);
        });
        Functions\when('do_blocks')->alias(function ($markup) use (&$calls) {
            if (preg_match('/"slug":"([a-z-]+)"/', $markup, $m)) {
                $calls[] = 'part:' . $m[1];
                return '<' . $m[1] . ' class="wp-block-template-part">theme ' . $m[1] . '</' . $m[1] . '>';
            }
            return '';
        });
        Functions\when('language_attributes')->alias(function () {
            echo 'lang="pt-PT"';
        });
        Functions\when('bloginfo')->alias(function () {
            echo 'UTF-8';
        });
        Functions\when('body_class')->alias(function () {
            echo 'class="single single-mayo_event"';
        });
        foreach (['wp_head', 'wp_body_open', 'wp_footer', 'get_header', 'get_footer'] as $fn) {
            Functions\when($fn)->alias(function () use ($fn, &$calls) {
                $calls[] = $fn;
                echo "<!-- $fn -->";
            });
        }
        Functions\when('wp_enqueue_script')->justReturn(true);
        Functions\when('wp_enqueue_style')->justReturn(true);
        // Core's WordPress 7.0+ skip-link helper. Stubbed in every test:
        // once Brain Monkey defines a function it stays defined.
        Functions\when('_block_template_add_skip_link')->returnArg();
    }

    /**
     * Make mayo_use_block_theme_layout return $result and record the default
     * it was given (the base TestCase stubs apply_filters as a pass-through).
     */
    private function filterBlockLayout(bool $result, ?bool &$default): void {
        Functions\when('apply_filters')->alias(function ($tag, $value) use (&$default, $result) {
            if ($tag === 'mayo_use_block_theme_layout') {
                $default = $value;
                return $result;
            }
            return $value;
        });
    }

    private function render(string $content): string {
        ob_start();
        ThemeLayout::render($content);
        return ob_get_clean();
    }

    public function testClassicThemeUsesGetHeaderAndGetFooter(): void {
        Functions\when('wp_is_block_theme')->justReturn(false);

        $html = $this->render('<div id="mayo-details-root"></div>');

        $this->assertSame(['get_header', 'get_footer'], $this->calls);
        $this->assertSame(
            '<!-- get_header --><div id="mayo-details-root"></div><!-- get_footer -->',
            $html
        );
        $this->assertFalse(ThemeLayout::uses_block_layout());
    }

    public function testBlockThemeRendersTemplatePartsAroundContent(): void {
        Functions\when('wp_is_block_theme')->justReturn(true);

        $html = $this->render('<div id="mayo-details-root"></div>');

        $this->assertNotContains('get_header', $this->calls, 'theme-compat header must not load on block themes');
        $this->assertNotContains('get_footer', $this->calls);

        $this->assertStringStartsWith('<!DOCTYPE html>', ltrim($html));
        $this->assertStringContainsString('<html lang="pt-PT">', $html);
        $this->assertStringContainsString('<body class="single single-mayo_event">', $html);
        $this->assertStringContainsString('<div class="wp-site-blocks">', $html);

        // Header, then Mayo's content inside <main>, then footer.
        $header = strpos($html, '<header class="wp-block-template-part">theme header</header>');
        $main = strpos($html, '<main class="wp-block-group mayo-main">');
        $root = strpos($html, '<div id="mayo-details-root"></div>');
        $footer = strpos($html, '<footer class="wp-block-template-part">theme footer</footer>');
        $this->assertNotFalse($header);
        $this->assertNotFalse($main);
        $this->assertNotFalse($root);
        $this->assertNotFalse($footer);
        $this->assertTrue($header < $main && $main < $root && $root < $footer);
    }

    public function testBlockThemeRendersPartsBeforeWpHead(): void {
        Functions\when('wp_is_block_theme')->justReturn(true);

        $this->render('content');

        // Parts render first so their block styles are enqueued in time for
        // wp_head(), matching core's template-canvas.php.
        $this->assertSame(
            ['part:header', 'part:footer', 'wp_head', 'wp_body_open', 'wp_footer'],
            $this->calls
        );
    }

    public function testBlockThemeHandsSiteBlocksToCoreSkipLinkHelper(): void {
        Functions\when('wp_is_block_theme')->justReturn(true);
        $given = null;
        Functions\when('_block_template_add_skip_link')->alias(function ($html) use (&$given) {
            $given = $html;
            return '<a class="skip-link screen-reader-text" id="wp-skip-link" href="#wp--skip-link--target">Skip to content</a>'
                . str_replace('<main class=', '<main id="wp--skip-link--target" class=', $html);
        });

        $html = $this->render('content');

        $this->assertStringStartsWith('<div class="wp-site-blocks">', $given);
        $this->assertStringEndsWith('</div>', $given);
        $this->assertStringContainsString('<main class="wp-block-group mayo-main">content</main>', $given);
        $this->assertStringContainsString('id="wp-skip-link" href="#wp--skip-link--target"', $html);
        $this->assertStringContainsString('<main id="wp--skip-link--target"', $html);
    }

    public function testTemplatePartTargetsActiveTheme(): void {
        $markup = null;
        Functions\when('do_blocks')->alias(function ($m) use (&$markup) {
            $markup = $m;
            return 'rendered';
        });

        $this->assertSame('rendered', ThemeLayout::render_template_part('header'));
        $this->assertSame(
            '<!-- wp:template-part {"slug":"header","theme":"twentytwentyfive"} /-->',
            $markup
        );
    }

    public function testFilterCanForceClassicLayoutOnBlockTheme(): void {
        Functions\when('wp_is_block_theme')->justReturn(true);
        $this->filterBlockLayout(false, $default);

        $this->render('content');

        $this->assertTrue($default);
        $this->assertSame(['get_header', 'get_footer'], $this->calls);
    }

    public function testFilterCanForceBlockLayoutOnClassicTheme(): void {
        Functions\when('wp_is_block_theme')->justReturn(false);
        $this->filterBlockLayout(true, $default);

        $this->assertTrue(ThemeLayout::uses_block_layout());
        $this->assertFalse($default);
    }

    public function testEventDetailsTemplateKeepsBlockThemeHeaderAndFooter(): void {
        Functions\when('wp_is_block_theme')->justReturn(true);
        Functions\when('get_queried_object_id')->justReturn(229);
        Functions\when('is_preview')->justReturn(false);
        Functions\when('get_post_status')->justReturn('publish');

        ob_start();
        require dirname(__DIR__, 2) . '/templates/details-mayo-event.php';
        $html = ob_get_clean();

        $this->assertNotContains('get_header', $this->calls);
        $this->assertStringContainsString('theme header', $html);
        $this->assertStringContainsString('theme footer', $html);
        $this->assertStringContainsString(
            '<div id="mayo-details-root" data-event-id="229" data-preview="0">Loading...</div>',
            $html
        );
    }

    public function testEventDetailsTemplateMarksPreviewOnClassicTheme(): void {
        Functions\when('wp_is_block_theme')->justReturn(false);
        Functions\when('get_queried_object_id')->justReturn(42);
        Functions\when('is_preview')->justReturn(true);
        Functions\when('get_post_status')->justReturn('pending');

        ob_start();
        require dirname(__DIR__, 2) . '/templates/details-mayo-event.php';
        $html = ob_get_clean();

        $this->assertSame(['get_header', 'get_footer'], $this->calls);
        $this->assertStringContainsString('data-event-id="42" data-preview="1"', $html);
    }

    /**
     * @dataProvider otherTemplatesProvider
     */
    public function testOtherTemplatesKeepBlockThemeHeaderAndFooter(string $file, string $rootId): void {
        Functions\when('wp_is_block_theme')->justReturn(true);

        ob_start();
        require dirname(__DIR__, 2) . '/templates/' . $file;
        $html = ob_get_clean();

        $this->assertNotContains('get_header', $this->calls);
        $this->assertStringContainsString('theme header', $html);
        $this->assertStringContainsString('<div id="' . $rootId . '">Loading...</div>', $html);
        $this->assertStringContainsString('theme footer', $html);
    }

    public static function otherTemplatesProvider(): array {
        return [
            'event archive' => ['archive-mayo-event.php', 'mayo-archive-root'],
            'announcement details' => ['details-mayo-announcement.php', 'mayo-announcement-details-root'],
        ];
    }
}
