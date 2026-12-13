<?php

namespace BmltEnabled\Mayo\Tests\Unit\Rest;

use BmltEnabled\Mayo\Frontend;
use BmltEnabled\Mayo\Rest\EventsController;
use BmltEnabled\Mayo\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Status filtering on the public events and facets endpoints.
 */
class EventsControllerStatusTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        $_GET = [];
        Functions\when('wp_salt')->justReturn('test-auth-salt');
        Functions\when('get_site_url')->justReturn('https://example.com');
        $this->mockGetOption([
            'mayo_settings' => [],
            'mayo_external_sources' => [],
        ]);
    }

    protected function tearDown(): void {
        $_GET = [];
        parent::tearDown();
    }

    public function testNormalizeStatusParamCanonicalizesValues(): void {
        $this->assertSame('publish', EventsController::normalize_status_param(null));
        $this->assertSame('publish', EventsController::normalize_status_param(''));
        $this->assertSame('publish', EventsController::normalize_status_param('Publish'));
        $this->assertSame('publish', EventsController::normalize_status_param('publish, publish'));
        $this->assertSame('pending', EventsController::normalize_status_param(' Pending '));
        $this->assertSame('pending', EventsController::normalize_status_param('pending,pending'));
        $this->assertSame('publish,pending', EventsController::normalize_status_param('publish, pending'));
        $this->assertSame('any', EventsController::normalize_status_param('any'));
    }

    public function testStatusTokenMatchesOnlyItsNormalizedStatus(): void {
        $pending = EventsController::create_status_token('pending');
        $this->assertSame($pending, EventsController::create_status_token('Pending'));
        $this->assertNotSame($pending, EventsController::create_status_token('draft'));
        $this->assertNotSame($pending, EventsController::create_status_token('publish,pending'));
    }

    /**
     * Visitors requesting a non-published status get published events.
     */
    public function testUnauthenticatedRequestsStayOnPublishedEvents(): void {
        foreach (['pending', 'draft', 'private', 'any', 'publish,pending'] as $status) {
            $_GET = ['status' => $status];
            $this->assertQueriedStatus('publish', 'get_events', $status);
            $this->assertQueriedStatus('publish', 'get_events_facets', $status);
        }
    }

    public function testExplicitPublishedStatusIsUnchanged(): void {
        $_GET = ['status' => 'publish'];
        $this->assertQueriedStatus('publish', 'get_events');
        $this->assertQueriedStatus('publish', 'get_events_facets');

        $_GET = [];
        $this->assertQueriedStatus('publish', 'get_events');
        $this->assertQueriedStatus('publish', 'get_events_facets');
    }

    public function testNonStringStatusIsIgnored(): void {
        $_GET = ['status' => ['pending', 'draft']];
        $this->assertQueriedStatus('publish', 'get_events');
        $this->assertQueriedStatus('publish', 'get_events_facets');
    }

    public function testLoggedInUserWithoutEditPostsStaysOnPublishedEvents(): void {
        $this->setUserCapabilities(['read' => true]);
        $_GET = ['status' => 'pending'];
        $this->assertQueriedStatus('publish', 'get_events');
        $this->assertQueriedStatus('publish', 'get_events_facets');
    }

    /**
     * Editors can still request non-published statuses.
     */
    public function testEditorsCanQueryNonPublishedStatuses(): void {
        $this->loginAsEditor();

        foreach (['pending', 'draft', 'private', 'any', 'publish,pending'] as $status) {
            $_GET = ['status' => $status];
            $expected = EventsController::normalize_status_param($status);
            $this->assertQueriedStatus($expected, 'get_events', $status);
            $this->assertQueriedStatus($expected, 'get_events_facets', $status);
        }
    }

    public function testConfiguredStatusTokenAllowsThatStatus(): void {
        $token = EventsController::create_status_token('pending');
        $_GET = [
            'status' => 'pending',
            'status_token' => $token,
        ];

        $this->assertQueriedStatus('pending', 'get_events');
        $this->assertQueriedStatus('pending', 'get_events_facets');
    }

    public function testStatusTokenDoesNotAuthorizeADifferentStatus(): void {
        $token = EventsController::create_status_token('pending');

        foreach (['draft', 'private', 'any', 'publish,pending'] as $status) {
            $_GET = [
                'status' => $status,
                'status_token' => $token,
            ];
            $this->assertQueriedStatus('publish', 'get_events', $status);
            $this->assertQueriedStatus('publish', 'get_events_facets', $status);
        }
    }

    public function testInvalidStatusTokenStaysOnPublishedEvents(): void {
        $_GET = [
            'status' => 'pending',
            'status_token' => 'not-a-real-token',
        ];
        $this->assertQueriedStatus('publish', 'get_events');
        $this->assertQueriedStatus('publish', 'get_events_facets');

        $_GET = [
            'status' => 'draft',
            'status_token' => ['pending'],
        ];
        $this->assertQueriedStatus('publish', 'get_events');
    }

    /**
     * The event-list shortcode's token is accepted by both public endpoints.
     */
    public function testShortcodeConfiguredStatusContinuesToWork(): void {
        Functions\when('shortcode_atts')->alias(function ($defaults, $atts) {
            return array_merge($defaults, $atts);
        });
        Functions\when('wp_enqueue_script')->justReturn(true);
        Functions\when('wp_enqueue_style')->justReturn(true);
        Functions\when('current_filter')->justReturn('the_content');
        Functions\when('doing_filter')->justReturn(false);

        $localized = null;
        Functions\when('wp_localize_script')->alias(function ($handle, $name, $data) use (&$localized) {
            if (strpos($name, 'mayoEventSettings_') === 0) {
                $localized = $data;
            }
            return true;
        });

        Frontend::render_event_list(['status' => 'pending']);

        $this->assertSame('pending', $localized['status']);
        $this->assertNotEmpty($localized['statusToken']);

        $_GET = [
            'status' => $localized['status'],
            'status_token' => $localized['statusToken'],
        ];
        $this->assertQueriedStatus('pending', 'get_events');
        $this->assertQueriedStatus('pending', 'get_events_facets');
    }

    /**
     * @param string $expected post_status passed to get_posts.
     * @param string $method   get_events or get_events_facets.
     * @param string $label    Extra context for assertion failures.
     */
    private function assertQueriedStatus(string $expected, string $method, string $label = ''): void {
        $captured = [];
        Functions\when('get_posts')->alias(function ($args) use (&$captured) {
            $captured[] = $args['post_status'] ?? null;
            return [];
        });

        $response = EventsController::$method();

        $context = trim($method . ' ' . $label);
        $this->assertInstanceOf(\WP_REST_Response::class, $response, $context);
        $this->assertSame(200, $response->get_status(), $context);
        $this->assertNotEmpty($captured, $context);
        foreach ($captured as $status) {
            $this->assertSame($expected, $status, $context);
        }
    }
}
