<?php

namespace BmltEnabled\Mayo\Tests\Unit\Rest\Helpers;

use BmltEnabled\Mayo\Rest\Helpers\PublicDescription;
use BmltEnabled\Mayo\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

class PublicDescriptionTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        $this->mockPostMeta();
    }

    protected function tearDown(): void {
        unset($GLOBALS['post']);
        parent::tearDown();
    }

    /** @dataProvider shortcodes */
    public function testShortcodesAreStoredAsText(string $description): void {
        $stored = PublicDescription::sanitize($description);

        $this->assertDoesNotMatchRegularExpression('/\[(?!\])/', $stored);
        $this->assertSame($description, html_entity_decode($stored, ENT_QUOTES, 'UTF-8'));
    }

    public function shortcodes(): array {
        return [
            ['hello [gallery ids="1,2"] bye'],
            ['[[gallery]]'],
            ['[embed]https://example.org[/embed]'],
            ['[[]gallery]'],
        ];
    }

    public function testEditorsGetNoException(): void {
        Functions\when('current_user_can')->justReturn(true);
        $this->assertSame('&#091;gallery]', PublicDescription::sanitize('[gallery]'));
    }

    public function testEmptyBracketsInLinksAreKept(): void {
        $this->assertSame('https://example.org/?ids[]=1', PublicDescription::sanitize('https://example.org/?ids[]=1'));
    }

    public function testNonTextBecomesEmpty(): void {
        $this->assertSame('', PublicDescription::sanitize(['x']));
        $this->assertSame('', PublicDescription::sanitize(null));
    }

    private function save(string $content, array $data = [], array $post = []): string {
        $this->mockGetPost($this->createMockPost($post + ['ID' => 5, 'post_type' => 'mayo_event', 'post_status' => 'publish', 'post_author' => 1]));
        return PublicDescription::disable_on_save($data + ['post_type' => 'mayo_event', 'post_content' => $content], ['ID' => 5])['post_content'];
    }

    public function testSavingASubmissionKeepsShortcodesAsText(): void {
        $this->setPostMeta(5, [PublicDescription::SUBMITTED_META => 1]);

        $this->assertSame('<p>&#091;gallery ids=\"1\"] &#091;any_other]</p>', $this->save('<p>[gallery ids=\"1\"] [any_other]</p>'));
        $this->assertSame(
            '<!-- wp:shortcode -->&#091;gallery]<!-- /wp:shortcode -->',
            $this->save('<!-- wp:shortcode -->[gallery]<!-- /wp:shortcode -->')
        );
        // A preview shows an autosave, which is a revision of the submission.
        $this->assertSame('&#091;gallery]', $this->save('[gallery]', ['post_type' => 'revision', 'post_parent' => 5]));
    }

    public function testBlockSettingsKeepTheirBrackets(): void {
        $this->setPostMeta(5, [PublicDescription::SUBMITTED_META => 1]);

        $this->assertSame(
            '<!-- wp:x {\"ids\":[1,2]} --><p>&#091;a]</p><!-- /wp:x -->',
            $this->save('<!-- wp:x {\"ids\":[1,2]} --><p>[a]</p><!-- /wp:x -->')
        );
    }

    public function testBlockTextSettingsCannotHoldShortcodes(): void {
        $this->setPostMeta(5, [PublicDescription::SUBMITTED_META => 1]);

        foreach (['[gallery]', '[[gallery]]', '\u005bgallery]', '[/gallery]', 'a,[gallery]'] as $text) {
            $saved = stripslashes($this->save(addslashes('<!-- wp:search {"label":"' . $text . '","n":[-1.5,[true,null],["a"],[{"b":[]}]]} /-->')));
            $settings = json_decode(substr($saved, strlen('<!-- wp:search '), -strlen(' /-->')), true);

            $this->assertSame([-1.5, [true, null], ['a'], [['b' => []]]], $settings['n'], $text);
            $this->assertDoesNotMatchRegularExpression('~\[/?gallery~', $settings['label'], $text);
        }
    }

    public function testPendingSubmissionsFromBeforeTheMarkAreCovered(): void {
        $marked = [];
        Functions\when('add_post_meta')->alias(function ($id, $key) use (&$marked) {
            $marked[] = [$id, $key];
            return true;
        });

        $this->assertSame('&#091;gallery]', $this->save('[gallery]', ['post_status' => 'publish'], ['post_status' => 'pending', 'post_author' => 0]));
        $this->assertSame([[5, PublicDescription::SUBMITTED_META]], $marked);
    }

    public function testOtherPostsAreUntouched(): void {
        $this->assertSame('[gallery]', $this->save('[gallery]'));
        $this->assertSame('[gallery]', $this->save('[gallery]', [], ['post_status' => 'pending']));
        $this->assertSame('[gallery]', $this->save('[gallery]', [], ['post_type' => 'post', 'post_status' => 'pending', 'post_author' => 0]));

        $data = ['post_type' => 'mayo_event', 'post_content' => '[gallery]'];
        $this->assertSame($data, PublicDescription::disable_on_save($data, []));
    }

    /** Stands in for the_content; $during is what embeds and blocks do. */
    private function mockTheContent(?callable $during = null): void {
        Functions\when('apply_filters')->alias(function ($hook, $content) use ($during) {
            $content = PublicDescription::start_display($content);
            return PublicDescription::disable_on_display($during ? $during($content) : $content);
        });
    }

    public function testTextAddedOnDisplayCannotRunShortcodes(): void {
        $this->setPostMeta(5, [PublicDescription::SUBMITTED_META => 1]);
        $this->mockGetPost($this->createMockPost(['ID' => 6, 'post_type' => 'page']));
        $submitted = $this->createMockPost(['ID' => 5, 'post_content' => 'x']);
        $page = $this->createMockPost(['ID' => 6, 'post_content' => 'x']);
        $GLOBALS['post'] = $page;
        $this->mockTheContent(fn($content) => $content . '[gallery]');

        $this->assertSame('x&#091;gallery]', PublicDescription::render($submitted));
        $this->assertSame($page, $GLOBALS['post']);
        $this->assertSame('x[gallery]', PublicDescription::render($page));

        PublicDescription::start_excerpt('', $submitted);
        $this->assertSame('x&#091;gallery]', apply_filters('the_content', 'x'));
        PublicDescription::end_excerpt('');
        $this->assertSame('x[gallery]', apply_filters('the_content', 'x'));
    }

    public function testLoopsInsideTheContentDontChangeWhosePostItIs(): void {
        $this->setPostMeta(5, [PublicDescription::SUBMITTED_META => 1]);
        $this->mockGetPost($this->createMockPost(['ID' => 6, 'post_type' => 'page']));
        $submitted = $this->createMockPost(['ID' => 5, 'post_content' => '[in]']);
        $page = $this->createMockPost(['ID' => 6, 'post_content' => '[out]']);

        foreach ([[$page, $submitted, '[out]&#091;in]'], [$submitted, $page, '&#091;in]&#091;out]']] as [$outer, $inner, $expected]) {
            $depth = 0;
            $this->mockTheContent(function ($content) use (&$depth, $inner) {
                if ($depth++) {
                    return $content;
                }
                // A Query Loop leaves its last post behind, also when that is the same post.
                $GLOBALS['post'] = $inner;
                return $content . apply_filters('the_content', $inner->post_content);
            });
            $GLOBALS['post'] = $submitted;
            $this->assertSame($expected, PublicDescription::render($outer));
        }
    }

    public function testFrameTitlesOfEmbedsCannotHoldShortcodes(): void {
        $this->assertSame(
            '<a>[1]</a><iframe src="x" title="&#091;gallery] &#8212; Site"></iframe><script>a[0]</script>',
            PublicDescription::disable_in_embed('<a>[1]</a><iframe src="x" title="[gallery] &#8212; Site"></iframe><script>a[0]</script>')
        );
    }

    /** do_shortcode() turns "&#091;" into "[" and may run again on the result. */
    public function testDisplayedTextSurvivesDoShortcode(): void {
        $this->setPostMeta(5, [PublicDescription::SUBMITTED_META => 1]);
        $GLOBALS['post'] = (object) ['ID' => 5];

        PublicDescription::start_display('');
        $this->assertSame('&#091;gallery]', PublicDescription::disable_on_display('&#91;gallery]'));
        $this->assertSame('&#091;gallery]', PublicDescription::disable_in_title('&#91;gallery]', 5));
        $this->assertSame('<a>&#091;gallery]</a>', PublicDescription::disable_in_embed('<a>&#91;gallery]</a>'));
        $this->assertSame('&#091;gallery]', PublicDescription::sanitize('&#91;gallery]'));
    }

    public function testTitlesFieldsAndTagsCannotHoldShortcodes(): void {
        $this->setPostMeta(5, [PublicDescription::SUBMITTED_META => 1]);
        $this->mockGetPost($this->createMockPost(['ID' => 6, 'post_type' => 'mayo_event', 'post_author' => 1]));

        foreach ([5 => '&#091;gallery]', 6 => '[gallery]'] as $id => $expected) {
            $this->assertSame($expected, PublicDescription::disable_in_title('[gallery]', $id));
            $this->assertSame($expected, PublicDescription::disable_in_bound_field('[gallery]', 'core/post-meta', [], (object) ['context' => ['postId' => $id]]));
        }
        $this->assertSame('gallery,Fun', PublicDescription::sanitize_tags('[gallery],Fun'));
        $this->assertSame(['gallery', 15], PublicDescription::sanitize_tags(['[gallery]', 15, ['x']]));
    }

    public function testApprovingWithoutSavingStillMarksOldSubmissions(): void {
        $marked = [];
        Functions\when('add_post_meta')->alias(function ($id) use (&$marked) {
            $marked[] = $id;
        });

        foreach ([5 => ['pending', 0], 6 => ['pending', 1], 7 => ['draft', 0], 8 => ['publish', 0]] as $id => [$old_status, $author]) {
            PublicDescription::mark_on_approval('publish', $old_status, $this->createMockPost(['ID' => $id, 'post_type' => 'mayo_event', 'post_author' => $author]));
        }
        $this->assertSame([5, 7], $marked);
    }

    public function testNewSubmissionsAreEncodedAsTheyAreCreated(): void {
        $data = ['post_type' => 'mayo_event', 'post_content' => '&#91;gallery]'];

        $this->assertSame('&#091;gallery]', PublicDescription::disable_on_save($data, ['ID' => 0, 'meta_input' => [PublicDescription::SUBMITTED_META => 1]])['post_content']);
        $this->assertSame($data, PublicDescription::disable_on_save($data, ['ID' => 0]));
    }
}
