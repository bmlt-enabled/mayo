<?php

namespace BmltEnabled\Mayo\Tests\Unit\Rest;

use BmltEnabled\Mayo\Tests\Unit\TestCase;
use BmltEnabled\Mayo\Rest\EventsController;
use BmltEnabled\Mayo\Rest\Helpers\ServiceBodyLookup;
use Brain\Monkey\Functions;

class EventsControllerTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        $_GET = [];
        $_FILES = [];
        ServiceBodyLookup::clear_cache();
        $this->mockPostMeta();
        $this->mockGetOption([
            'mayo_settings' => [
                'bmlt_root_server' => 'https://bmlt.example.com',
                'notification_email' => 'admin@example.com'
            ],
            'mayo_external_sources' => [],
            'admin_email' => 'admin@example.com'
        ]);
        $this->mockWpMail();
        $this->mockTrailingslashit();
    }

    protected function tearDown(): void {
        $_GET = [];
        $_FILES = [];
        parent::tearDown();
    }

    /**
     * Test submit_event creates a new event
     */
    public function testSubmitEventCreatesEvent(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Test Region']]
            ]
        ]);

        Functions\expect('wp_insert_post')->once()->andReturn(123);
        Functions\expect('add_post_meta')->andReturn(true);

        $post = $this->createMockPost(['ID' => 123, 'post_title' => 'Test Event']);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Test Event');
        $this->mockHasPostThumbnail(false);

        Functions\when('wp_get_post_terms')->justReturn([]);
        Functions\when('get_term_link')->justReturn('https://example.com/category/test');

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Test Event',
            'description' => 'Test description',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe'
        ]);

        $response = EventsController::submit_event($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $this->assertEquals(200, $response->get_status());

        $emails = $this->getCapturedEmails();
        $this->assertNotEmpty($emails);
    }

    /**
     * Test submit_event stores the private phone contact meta when provided
     */
    public function testSubmitEventStoresPhone(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Test Region']]
            ]
        ]);

        Functions\expect('wp_insert_post')->once()->andReturn(123);

        $capturedMeta = [];
        Functions\when('add_post_meta')->alias(function ($post_id, $key, $value) use (&$capturedMeta) {
            $capturedMeta[$key] = $value;
            return true;
        });

        $post = $this->createMockPost(['ID' => 123, 'post_title' => 'Test Event']);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Test Event');
        $this->mockHasPostThumbnail(false);

        Functions\when('wp_get_post_terms')->justReturn([]);
        Functions\when('get_term_link')->justReturn('https://example.com/category/test');

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Test Event',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe',
            'phone' => '555-123-4567'
        ]);

        $response = EventsController::submit_event($request);

        $this->assertEquals(200, $response->get_status());
        $this->assertArrayHasKey('phone', $capturedMeta);
        $this->assertEquals('555-123-4567', $capturedMeta['phone']);
    }

    /**
     * Test submit_event succeeds when phone is omitted (phone is optional by default)
     */
    public function testSubmitEventSucceedsWithoutPhone(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Test Region']]
            ]
        ]);

        Functions\expect('wp_insert_post')->once()->andReturn(123);

        $capturedMeta = [];
        Functions\when('add_post_meta')->alias(function ($post_id, $key, $value) use (&$capturedMeta) {
            $capturedMeta[$key] = $value;
            return true;
        });

        $post = $this->createMockPost(['ID' => 123, 'post_title' => 'Test Event']);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Test Event');
        $this->mockHasPostThumbnail(false);

        Functions\when('wp_get_post_terms')->justReturn([]);
        Functions\when('get_term_link')->justReturn('https://example.com/category/test');

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Test Event',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe'
        ]);

        $response = EventsController::submit_event($request);

        $this->assertEquals(200, $response->get_status());
        // Phone meta is still written (as an empty string) without raising an error.
        $this->assertArrayHasKey('phone', $capturedMeta);
        $this->assertSame('', $capturedMeta['phone']);
    }

    /**
     * Test submit_event handles wp_insert_post error
     */
    public function testSubmitEventHandlesInsertError(): void {
        Functions\expect('wp_insert_post')->once()->andReturn(
            new \WP_Error('db_error', 'Database error')
        );

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Test Event',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe'
        ]);

        $response = EventsController::submit_event($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $this->assertEquals(400, $response->get_status());
        $data = $response->get_data();
        $this->assertFalse($data['success']);
    }

    /**
     * Test submit_event handles recurring pattern
     */
    public function testSubmitEventWithRecurringPattern(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Test Region']]
            ]
        ]);

        Functions\expect('wp_insert_post')->once()->andReturn(124);
        Functions\expect('add_post_meta')->andReturn(true);

        $post = $this->createMockPost(['ID' => 124, 'post_title' => 'Recurring Event']);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Recurring Event');
        $this->mockHasPostThumbnail(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Recurring Event',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe',
            'recurring_pattern' => json_encode([
                'type' => 'weekly',
                'interval' => 1,
                'weekdays' => [1, 3, 5],
                'endDate' => '2024-12-31'
            ])
        ]);

        $response = EventsController::submit_event($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $this->assertEquals(200, $response->get_status());
    }

    /**
     * Test submit_event with monthly recurring pattern
     */
    public function testSubmitEventWithMonthlyRecurringPattern(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Test Region']]
            ]
        ]);

        Functions\expect('wp_insert_post')->once()->andReturn(125);
        Functions\expect('add_post_meta')->andReturn(true);

        $post = $this->createMockPost(['ID' => 125, 'post_title' => 'Monthly Event']);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Monthly Event');
        $this->mockHasPostThumbnail(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Monthly Event',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe',
            'recurring_pattern' => [
                'type' => 'monthly',
                'interval' => 1,
                'monthlyType' => 'date',
                'monthlyDate' => 15,
                'endDate' => '2024-12-31'
            ]
        ]);

        $response = EventsController::submit_event($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $this->assertEquals(200, $response->get_status());
    }

    /**
     * Test submit_event with location data
     */
    public function testSubmitEventWithLocation(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Test Region']]
            ]
        ]);

        Functions\expect('wp_insert_post')->once()->andReturn(126);
        Functions\expect('add_post_meta')->andReturn(true);

        $post = $this->createMockPost(['ID' => 126, 'post_title' => 'Event With Location']);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Event With Location');
        $this->mockHasPostThumbnail(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Event With Location',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe',
            'location_name' => 'Community Center',
            'location_address' => '123 Main St',
            'location_details' => 'Room 101'
        ]);

        $response = EventsController::submit_event($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $this->assertEquals(200, $response->get_status());
    }

    /**
     * Test submit_event with categories and tags
     */
    public function testSubmitEventWithCategoriesAndTags(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Test Region']]
            ]
        ]);

        Functions\expect('wp_insert_post')->once()->andReturn(127);
        Functions\expect('add_post_meta')->andReturn(true);

        $post = $this->createMockPost(['ID' => 127, 'post_title' => 'Categorized Event']);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Categorized Event');
        $this->mockHasPostThumbnail(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Categorized Event',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe',
            'categories' => '1,2',
            'tags' => 'na-event,meeting'
        ]);

        $response = EventsController::submit_event($request);
        $this->assertEquals(200, $response->get_status());
    }

    /**
     * Test get_event_by_id returns event
     */
    public function testGetEventByIdReturnsEvent(): void {
        $post = $this->createMockPost([
            'ID' => 200,
            'post_title' => 'Event By ID',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        Functions\when('get_post')->justReturn($post);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/200');
        $request->set_param('id', '200');

        $response = EventsController::get_event_by_id($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();
        $this->assertEquals(200, $data['id']);
        $this->assertEquals('Event By ID', $data['title']);
    }

    /**
     * Test get_event_by_id returns 404 for non-existent event
     */
    public function testGetEventByIdReturns404(): void {
        Functions\when('get_post')->justReturn(null);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/999');
        $request->set_param('id', '999');

        $response = EventsController::get_event_by_id($request);

        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertEquals('not_found', $response->get_error_code());
    }

    /**
     * Test get_event_by_id returns 404 for wrong post type
     */
    public function testGetEventByIdReturns404ForWrongPostType(): void {
        $post = $this->createMockPost([
            'ID' => 201,
            'post_type' => 'post',
            'post_status' => 'publish'
        ]);

        Functions\when('get_post')->justReturn($post);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/201');
        $request->set_param('id', '201');

        $response = EventsController::get_event_by_id($request);

        $this->assertInstanceOf(\WP_Error::class, $response);
    }

    /**
     * Test format_event returns null for non-existent post
     */
    public function testFormatEventReturnsNullForNoPost(): void {
        Functions\when('get_post')->justReturn(null);

        $result = EventsController::format_event(999);

        $this->assertNull($result);
    }

    /**
     * Test format_event includes featured image when present
     */
    public function testFormatEventIncludesFeaturedImage(): void {
        $post = $this->createMockPost(['ID' => 300, 'post_title' => 'Event With Image']);

        Functions\when('get_post')->justReturn($post);
        Functions\when('get_the_title')->justReturn('Event With Image');
        Functions\when('has_post_thumbnail')->justReturn(true);
        Functions\when('get_the_post_thumbnail_url')->justReturn('https://example.com/image.jpg');
        Functions\when('wp_get_post_terms')->justReturn([]);

        $event = EventsController::format_event($post);

        $this->assertArrayHasKey('featured_image', $event);
        $this->assertEquals('https://example.com/image.jpg', $event['featured_image']);
    }

    /**
     * Test format_event links plain-text URLs in the description. [#374]
     */
    public function testFormatEventLinkifiesDescription(): void {
        $post = $this->createMockPost([
            'ID' => 374,
            'post_title' => 'Online Event',
            'post_content' => 'Join https://zoom.us/j/1 now',
        ]);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Online Event');
        $this->mockHasPostThumbnail(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        // Minimal working filter registry, so the_content runs what was hooked.
        $filters = [];
        Functions\when('add_filter')->alias(function ($tag, $callback) use (&$filters) {
            $filters[$tag][] = $callback;
            return true;
        });
        Functions\when('apply_filters')->alias(function ($tag, $value) use (&$filters) {
            foreach ($filters[$tag] ?? [] as $callback) {
                $value = $callback($value);
            }
            return $value;
        });
        Functions\when('get_shortcode_regex')->justReturn('\[(box)\]');
        Functions\when('make_clickable')->alias(function ($text) {
            return preg_replace('~https://\S+~', '<a href="$0">$0</a>', $text);
        });

        $event = EventsController::format_event($post);

        $this->assertSame(
            'Join <a href="https://zoom.us/j/1">https://zoom.us/j/1</a> now',
            $event['content']['rendered']
        );
    }

    /**
     * Test search_events returns matching events
     */
    public function testSearchEventsReturnsMatches(): void {
        $posts = [
            $this->createMockPost(['ID' => 1, 'post_title' => 'Meeting One', 'post_name' => 'meeting-one']),
            $this->createMockPost(['ID' => 2, 'post_title' => 'Meeting Two', 'post_name' => 'meeting-two'])
        ];

        Functions\when('get_posts')->justReturn($posts);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/search');
        $request->set_param('search', 'meeting');
        $request->set_param('limit', 10);

        $response = EventsController::search_events($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();
        $this->assertArrayHasKey('events', $data);
        $this->assertCount(2, $data['events']);
    }

    /**
     * Test search_events with include parameter
     */
    public function testSearchEventsWithInclude(): void {
        $posts = [
            $this->createMockPost(['ID' => 5, 'post_title' => 'Specific Event'])
        ];

        Functions\when('get_posts')->justReturn($posts);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/search');
        $request->set_param('include', '5');

        $response = EventsController::search_events($request);

        $data = $response->get_data();
        $this->assertCount(1, $data['events']);
        $this->assertEquals(5, $data['events'][0]['id']);
    }

    /**
     * Test search_all_events returns paginated results
     */
    public function testSearchAllEventsReturnsPaginatedResults(): void {
        $this->loginAsAdmin();

        $posts = [];
        Functions\when('get_posts')->justReturn($posts);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/search-all');
        $request->set_param('search', 'test');

        $response = EventsController::search_all_events($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();
        $this->assertArrayHasKey('events', $data);
        $this->assertArrayHasKey('total', $data);
        $this->assertArrayHasKey('page', $data);
    }

    /**
     * Test build_event_email_content formats email correctly
     */
    public function testBuildEventEmailContentFormatsCorrectly(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [
                    ['id' => '1', 'name' => 'Test Region']
                ]
            ]
        ]);

        $params = [
            'event_name' => 'Test Event',
            'event_type' => 'Meeting',
            'service_body' => '1',
            'event_start_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_date' => '2024-06-15',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'contact_name' => 'John Doe',
            'email' => 'john@example.com',
            'description' => 'Event description'
        ];

        $result = EventsController::build_event_email_content(
            $params,
            'New Event: %s',
            'https://example.com/event/123'
        );

        $this->assertArrayHasKey('subject', $result);
        $this->assertArrayHasKey('message', $result);
        $this->assertEquals('New Event: Test Event', $result['subject']);
        $this->assertStringContainsString('Test Event', $result['message']);
        $this->assertStringContainsString('Meeting', $result['message']);
        $this->assertStringContainsString('Test Region', $result['message']);
        $this->assertStringContainsString('John Doe', $result['message']);
    }

    /**
     * Test build_event_email_content with daily recurring
     */
    public function testBuildEventEmailContentWithDailyRecurring(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Region']]
            ]
        ]);

        $params = [
            'event_name' => 'Daily Event',
            'event_type' => 'Meeting',
            'service_body' => '1',
            'event_start_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_date' => '2024-06-15',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'contact_name' => 'Jane',
            'email' => 'jane@example.com',
            'recurring_pattern' => [
                'type' => 'daily',
                'interval' => 2,
                'endDate' => '2024-12-31'
            ]
        ];

        $result = EventsController::build_event_email_content($params, 'Event: %s', 'https://test.com');

        $this->assertStringContainsString('Daily', $result['message']);
        $this->assertStringContainsString('every 2 days', $result['message']);
    }

    /**
     * Test build_event_email_content with weekly recurring
     */
    public function testBuildEventEmailContentWithWeeklyRecurring(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Region']]
            ]
        ]);

        $params = [
            'event_name' => 'Weekly Event',
            'event_type' => 'Meeting',
            'service_body' => '1',
            'event_start_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_date' => '2024-06-15',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'contact_name' => 'Jane',
            'email' => 'jane@example.com',
            'recurring_pattern' => json_encode([
                'type' => 'weekly',
                'interval' => 1,
                'weekdays' => [1, 3, 5]
            ])
        ];

        $result = EventsController::build_event_email_content($params, 'Event: %s', 'https://test.com');

        $this->assertStringContainsString('Weekly', $result['message']);
        $this->assertStringContainsString('Monday', $result['message']);
        $this->assertStringContainsString('Wednesday', $result['message']);
        $this->assertStringContainsString('Friday', $result['message']);
    }

    /**
     * Test build_event_email_content with monthly recurring by date
     */
    public function testBuildEventEmailContentWithMonthlyByDateRecurring(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Region']]
            ]
        ]);

        $params = [
            'event_name' => 'Monthly Event',
            'event_type' => 'Meeting',
            'service_body' => '1',
            'event_start_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_date' => '2024-06-15',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'contact_name' => 'Jane',
            'email' => 'jane@example.com',
            'recurring_pattern' => [
                'type' => 'monthly',
                'interval' => 1,
                'monthlyType' => 'date',
                'monthlyDate' => 15
            ]
        ];

        $result = EventsController::build_event_email_content($params, 'Event: %s', 'https://test.com');

        $this->assertStringContainsString('Monthly', $result['message']);
        $this->assertStringContainsString('day 15', $result['message']);
    }

    /**
     * Test build_event_email_content with location info
     */
    public function testBuildEventEmailContentWithLocation(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Region']]
            ]
        ]);

        $params = [
            'event_name' => 'Event With Location',
            'event_type' => 'Meeting',
            'service_body' => '1',
            'event_start_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_date' => '2024-06-15',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'contact_name' => 'Jane',
            'email' => 'jane@example.com',
            'location_name' => 'Community Hall',
            'location_address' => '456 Oak Ave',
            'location_details' => 'Second floor'
        ];

        $result = EventsController::build_event_email_content($params, 'Event: %s', 'https://test.com');

        $this->assertStringContainsString('Location:', $result['message']);
        $this->assertStringContainsString('Community Hall', $result['message']);
        $this->assertStringContainsString('456 Oak Ave', $result['message']);
        $this->assertStringContainsString('Second floor', $result['message']);
    }

    /**
     * Test build_event_email_content with categories and tags
     */
    public function testBuildEventEmailContentWithCategoriesAndTags(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Region']]
            ]
        ]);

        $params = [
            'event_name' => 'Categorized Event',
            'event_type' => 'Meeting',
            'service_body' => '1',
            'event_start_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_date' => '2024-06-15',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'contact_name' => 'Jane',
            'email' => 'jane@example.com',
            'categories' => 'Events, Meetings',
            'tags' => 'na-event, important'
        ];

        $result = EventsController::build_event_email_content($params, 'Event: %s', 'https://test.com');

        $this->assertStringContainsString('Categories:', $result['message']);
        $this->assertStringContainsString('Events, Meetings', $result['message']);
        $this->assertStringContainsString('Tags:', $result['message']);
        $this->assertStringContainsString('na-event, important', $result['message']);
    }

    /**
     * Test get_events returns local events
     */
    public function testGetEventsReturnsLocalEvents(): void {
        $_GET = [];

        $posts = [];
        Functions\when('get_posts')->justReturn($posts);
        Functions\when('get_site_url')->justReturn('https://example.com');

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();
        $this->assertArrayHasKey('events', $data);
        $this->assertArrayHasKey('sources', $data);
        $this->assertArrayHasKey('pagination', $data);
    }

    /**
     * Test get_events respects pagination
     */
    public function testGetEventsRespectsPagination(): void {
        $_GET = [
            'page' => '2',
            'per_page' => '5'
        ];

        Functions\when('get_posts')->justReturn([]);

        $response = EventsController::get_events();

        $data = $response->get_data();
        $this->assertEquals(5, $data['pagination']['per_page']);
    }

    /**
     * Test get_events respects order parameter
     */
    public function testGetEventsRespectsOrderParameter(): void {
        $_GET = ['order' => 'DESC'];

        Functions\when('get_posts')->justReturn([]);

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test register_routes registers all routes
     */
    public function testRegisterRoutesRegistersAllRoutes(): void {
        $registeredRoutes = [];

        Functions\when('register_rest_route')->alias(function($namespace, $route, $args) use (&$registeredRoutes) {
            $registeredRoutes[] = $namespace . $route;
            return true;
        });

        EventsController::register_routes();

        $this->assertContains('event-manager/v1/submit-event', $registeredRoutes);
        $this->assertContains('event-manager/v1/events', $registeredRoutes);
        $this->assertContains('event-manager/v1/event/(?P<slug>[a-zA-Z0-9-]+)', $registeredRoutes);
        $this->assertContains('event-manager/v1/events/search', $registeredRoutes);
        $this->assertContains('event-manager/v1/events/search-all', $registeredRoutes);
        $this->assertContains('event-manager/v1/events/(?P<id>\d+)', $registeredRoutes);
    }

    /**
     * Test format_event includes categories and tags
     */
    public function testFormatEventIncludesTaxonomies(): void {
        $post = $this->createMockPost(['ID' => 400, 'post_title' => 'Event With Taxonomies']);

        Functions\when('get_post')->justReturn($post);
        Functions\when('get_the_title')->justReturn('Event With Taxonomies');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->alias(function($post_id, $taxonomy) {
            if ($taxonomy === 'category') {
                return [(object)['term_id' => 1, 'name' => 'News', 'slug' => 'news']];
            }
            return [(object)['term_id' => 2, 'name' => 'Featured', 'slug' => 'featured']];
        });
        Functions\when('get_term_link')->justReturn('https://example.com/term/slug');

        $event = EventsController::format_event($post);

        $this->assertArrayHasKey('categories', $event);
        $this->assertArrayHasKey('tags', $event);
    }

    /**
     * Test format_event includes meta fields
     */
    public function testFormatEventIncludesMetaFields(): void {
        $post = $this->createMockPost(['ID' => 401, 'post_title' => 'Event With Meta']);

        $this->setPostMeta(401, [
            'event_type' => 'Conference',
            'event_start_date' => '2024-07-01',
            'event_end_date' => '2024-07-03',
            'event_start_time' => '09:00',
            'event_end_time' => '17:00',
            'timezone' => 'America/Los_Angeles',
            'location_name' => 'Convention Center',
            'location_address' => '123 Main St',
            'service_body' => '5'
        ]);

        Functions\when('get_post')->justReturn($post);
        Functions\when('get_the_title')->justReturn('Event With Meta');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $event = EventsController::format_event($post);

        $this->assertEquals('Conference', $event['meta']['event_type']);
        $this->assertEquals('2024-07-01', $event['meta']['event_start_date']);
        $this->assertEquals('Convention Center', $event['meta']['location_name']);
    }

    /**
     * Test submit_event with monthly weekday pattern
     */
    public function testSubmitEventWithMonthlyWeekdayPattern(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Region']]
            ]
        ]);

        Functions\expect('wp_insert_post')->once()->andReturn(128);
        Functions\expect('add_post_meta')->andReturn(true);

        $post = $this->createMockPost(['ID' => 128, 'post_title' => 'Monthly Weekday Event']);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Monthly Weekday Event');
        $this->mockHasPostThumbnail(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Monthly Weekday Event',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe',
            'recurring_pattern' => [
                'type' => 'monthly',
                'interval' => 1,
                'monthlyType' => 'weekday',
                'monthlyWeekday' => '2,1'
            ]
        ]);

        $response = EventsController::submit_event($request);

        $this->assertEquals(200, $response->get_status());
    }

    /**
     * Test build_event_email_content with monthly weekday recurring
     */
    public function testBuildEventEmailContentWithMonthlyWeekdayRecurring(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Region']]
            ]
        ]);

        $params = [
            'event_name' => 'Monthly Weekday Event',
            'event_type' => 'Meeting',
            'service_body' => '1',
            'event_start_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_date' => '2024-06-15',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'contact_name' => 'Jane',
            'email' => 'jane@example.com',
            'recurring_pattern' => [
                'type' => 'monthly',
                'interval' => 2,
                'monthlyWeekday' => '2,1',
                'endDate' => '2024-12-31'
            ]
        ];

        $result = EventsController::build_event_email_content($params, 'Event: %s', 'https://test.com');

        $this->assertStringContainsString('Monthly', $result['message']);
        $this->assertStringContainsString('every 2 months', $result['message']);
        $this->assertStringContainsString('until 2024-12-31', $result['message']);
    }

    /**
     * Test get_event_details returns 404 for non-existent slug
     */
    public function testGetEventDetailsReturns404ForNonExistentSlug(): void {
        Functions\when('wp_reset_postdata')->justReturn(true);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/event/non-existent');
        $request->set_param('slug', 'non-existent');

        $response = EventsController::get_event_details($request);

        // WP_Query won't find any posts, so it should return WP_Error
        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertEquals('no_event', $response->get_error_code());
    }

    /**
     * Build a recurring event and run apply_occurrence against it. [#351]
     */
    private function resolveOccurrence(array $meta, string $requested, string $now): array {
        $post = $this->createMockPost(['ID' => 351, 'post_title' => 'Recurring', 'post_type' => 'mayo_event']);
        $this->setPostMeta(351, array_merge([
            'event_start_date' => '2026-01-01',
            'event_end_date' => '2026-01-01',
            'skipped_occurrences' => [],
        ], $meta));
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Recurring');
        $this->mockHasPostThumbnail(false);
        Functions\when('get_permalink')->justReturn('https://example.com/event/recurring/');
        Functions\when('apply_filters')->alias(function($tag, $value) {
            return $value;
        });
        Functions\when('wp_get_post_terms')->justReturn([]);
        Functions\when('get_site_url')->justReturn('https://example.com');

        $event = EventsController::format_event($post);
        return EventsController::apply_occurrence($post, $event, $requested, new \DateTime($now, new \DateTimeZone('America/New_York')));
    }

    public function testApplyOccurrenceReturnsNextUpcomingForWeekly(): void {
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
        ], '', '2026-03-10');

        // 2026-03-12 is the first Thursday on/after 2026-03-10.
        $this->assertSame('2026-03-12', $result['meta']['event_start_date']);
        $this->assertSame('2026-03-12', $result['meta']['event_end_date']);
    }

    public function testApplyOccurrenceReturnsRequestedDate(): void {
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
        ], '2026-03-19', '2026-03-10');

        $this->assertSame('2026-03-19', $result['meta']['event_start_date']);
    }

    public function testApplyOccurrenceSkipsSkippedOccurrences(): void {
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
            'skipped_occurrences' => ['2026-03-12'],
        ], '', '2026-03-10');

        $this->assertSame('2026-03-19', $result['meta']['event_start_date']);
    }

    public function testApplyOccurrenceKeepsMultiDaySpan(): void {
        $result = $this->resolveOccurrence([
            'event_start_date' => '2026-01-02',
            'event_end_date' => '2026-01-04',
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 2, 'endDate' => '2026-12-31'],
        ], '', '2026-02-01');

        // Occurrences: Jan 2, Jan 16, Jan 30 (to Feb 1 - still in progress), Feb 13...
        $this->assertSame('2026-01-30', $result['meta']['event_start_date']);
        $this->assertSame('2026-02-01', $result['meta']['event_end_date']);
    }

    public function testApplyOccurrenceIgnoresDatesAfterRecurrenceEnd(): void {
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-03-05'],
        ], '', '2026-06-01');

        // Series is over: falls back to the stored event, nothing past the end date.
        $this->assertSame('2026-01-01', $result['meta']['event_start_date']);
    }

    public function testApplyOccurrenceUnknownRequestedDateFallsBackToNext(): void {
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
        ], '2026-03-11', '2026-03-10');

        $this->assertSame('2026-03-12', $result['meta']['event_start_date']);
    }

    public function testApplyOccurrenceKeepsTodaysOccurrenceUntilItEnds(): void {
        $meta = [
            'event_end_time' => '20:00:00',
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
        ];

        $this->assertSame('2026-03-12', $this->resolveOccurrence($meta, '', '2026-03-12 19:30')['meta']['event_start_date']);
        $this->assertSame('2026-03-19', $this->resolveOccurrence($meta, '', '2026-03-12 20:30')['meta']['event_start_date']);
    }

    public function testApplyOccurrenceUsesTheEventTimezone(): void {
        // 21:00 in New York is 18:00 in Los Angeles, before the 20:00 end there.
        $result = $this->resolveOccurrence([
            'event_end_time' => '20:00:00',
            'timezone' => 'America/Los_Angeles',
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
        ], '', '2026-03-12 21:00');

        $this->assertSame('2026-03-12', $result['meta']['event_start_date']);
    }

    public function testApplyOccurrenceSkipsSkippedSeriesStart(): void {
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
            'skipped_occurrences' => ['2026-01-01'],
        ], '', '2025-12-01');

        $this->assertSame('2026-01-08', $result['meta']['event_start_date']);

        // Asking for the skipped date directly falls back to the next occurrence too.
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
            'skipped_occurrences' => ['2026-01-01'],
        ], '2026-01-01', '2025-12-01');

        $this->assertSame('2026-01-08', $result['meta']['event_start_date']);
    }

    public function testApplyOccurrenceReturnsRequestedPastOccurrence(): void {
        // Links from the archive point at occurrences that have already happened.
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
        ], '2026-01-08', '2026-03-10');

        $this->assertSame('2026-01-08', $result['meta']['event_start_date']);
    }

    public function testApplyOccurrenceReturnsSeriesStartWhenRequested(): void {
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
        ], '2026-01-01', '2026-03-10');

        $this->assertSame('2026-01-01', $result['meta']['event_start_date']);
        $this->assertTrue($result['recurring']);
    }

    public function testApplyOccurrenceLeavesNonRecurringEventUnchanged(): void {
        $result = $this->resolveOccurrence([
            'recurring_pattern' => ['type' => 'none'],
        ], '2026-03-12', '2026-03-10');

        $this->assertSame('2026-01-01', $result['meta']['event_start_date']);
        $this->assertArrayNotHasKey('recurring', $result);
    }

    /**
     * Test get_events with source_ids filter
     */
    public function testGetEventsWithSourceIdsFilter(): void {
        $_GET = [
            'source_ids' => 'local,external1'
        ];

        $this->mockGetOption([
            'mayo_settings' => [
                'bmlt_root_server' => 'https://bmlt.example.com',
                'notification_email' => 'admin@example.com'
            ],
            'mayo_external_sources' => [
                [
                    'id' => 'external1',
                    'url' => 'https://external.example.com',
                    'name' => 'External Site',
                    'enabled' => true
                ]
            ],
            'admin_email' => 'admin@example.com'
        ]);

        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_site_url')->justReturn('https://example.com');

        // Mock external API call
        $this->mockWpRemoteGet([
            'events' => ['code' => 200, 'body' => ['events' => []]],
            'settings' => ['code' => 200, 'body' => ['bmlt_root_server' => 'https://bmlt.example.com']],
            'GetServiceBodies' => ['code' => 200, 'body' => []]
        ]);

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();
        $this->assertArrayHasKey('sources', $data);
    }

    /** Remote sites may run an older Mayo, which sends entities or HTML. */
    public function testExternalTitlesArePlainText(): void {
        $_GET = ['source_ids' => 'external1'];
        $this->mockGetOption(['mayo_external_sources' => [
            ['id' => 'external1', 'url' => 'https://external.example.com', 'name' => 'External Site', 'enabled' => true],
        ]]);
        Functions\when('get_posts')->justReturn([]);
        $this->mockWpRemoteGet([
            'event-manager/v1/events' => ['code' => 200, 'body' => ['events' => [
                ['id' => 1, 'title' => ['rendered' => 'Women&#8217;s <em>Day</em> &#038; BBQ'], 'meta' => ['event_start_date' => '2099-01-01']],
                ['id' => 2, 'title' => 'A &amp; B', 'meta' => ['event_start_date' => '2099-01-02']],
            ]]],
            'settings' => ['code' => 200, 'body' => []],
        ]);

        $events = EventsController::get_events()->get_data()['events'];

        $this->assertSame(["Women\u{2019}s Day & BBQ", 'A & B'], array_map(fn($event) => $event['title']['rendered'], $events));
    }

    /**
     * Test get_events with event_type filter
     */
    public function testGetEventsWithEventTypeFilter(): void {
        $_GET = [
            'event_type' => 'Service'
        ];

        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_site_url')->justReturn('https://example.com');

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Collect every event_type meta_query row passed to get_posts during a
     * get_events() call. get_events queries twice (recurring + non-recurring),
     * so a given row may appear more than once — assertions look for presence,
     * not counts.
     *
     * @return array<int, array> List of event_type meta_query rows.
     */
    private function captureEventTypeMetaRows(): array {
        $rows = [];
        Functions\when('get_posts')->alias(function ($args) use (&$rows) {
            if (!empty($args['meta_query']) && is_array($args['meta_query'])) {
                foreach ($args['meta_query'] as $key => $row) {
                    if (is_array($row) && isset($row['key']) && $row['key'] === 'event_type') {
                        $rows[] = $row;
                    }
                }
            }
            return [];
        });
        Functions\when('get_site_url')->justReturn('https://example.com');

        EventsController::get_events();

        return $rows;
    }

    /**
     * A dash-prefixed event_type excludes that type via NOT IN (issue #296).
     */
    public function testGetEventsExcludesEventTypeWithDashPrefix(): void {
        $_GET = ['event_type' => '-Celebration'];

        $rows = $this->captureEventTypeMetaRows();

        $this->assertNotEmpty($rows, 'Expected an event_type meta_query row');
        foreach ($rows as $row) {
            $this->assertSame('NOT IN', $row['compare']);
            $this->assertSame(['Celebration'], $row['value']);
        }
    }

    /**
     * Comma-separated event types are matched with IN (positive listing).
     */
    public function testGetEventsIncludesCommaSeparatedEventTypes(): void {
        $_GET = ['event_type' => 'Service,Activity'];

        $rows = $this->captureEventTypeMetaRows();

        $this->assertNotEmpty($rows, 'Expected an event_type meta_query row');
        foreach ($rows as $row) {
            $this->assertSame('IN', $row['compare']);
            $this->assertSame(['Service', 'Activity'], $row['value']);
        }
    }

    /**
     * Mixed include + exclude tokens produce both an include and a NOT IN row.
     */
    public function testGetEventsMixedIncludeAndExcludeEventTypes(): void {
        $_GET = ['event_type' => 'Service,-Celebration'];

        $rows = $this->captureEventTypeMetaRows();

        $includeRows = array_filter($rows, fn($row) => $row['compare'] === '=');
        $excludeRows = array_filter($rows, fn($row) => $row['compare'] === 'NOT IN');

        $this->assertNotEmpty($includeRows, 'Expected an include (=) row for Service');
        $this->assertNotEmpty($excludeRows, 'Expected a NOT IN row for Celebration');
        foreach ($includeRows as $row) {
            $this->assertSame('Service', $row['value']);
        }
        foreach ($excludeRows as $row) {
            $this->assertSame(['Celebration'], $row['value']);
        }
    }

    /**
     * Test get_events with service_body filter
     */
    public function testGetEventsWithServiceBodyFilter(): void {
        $_GET = [
            'service_body' => '5,10'
        ];

        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_site_url')->justReturn('https://example.com');

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test get_events with archive mode — past multi-day event should appear
     */
    public function testGetEventsWithArchiveMode(): void {
        $_GET = [
            'archive'      => 'true',
            'timezone'     => 'UTC',
            'current_time' => '2025-06-01T00:00:00Z',
        ];

        $post = $this->createMockPost(['ID' => 801, 'post_title' => 'Past Multi-Day Event']);
        $this->setPostMeta(801, [
            'event_start_date' => '2025-01-10',
            'event_end_date'   => '2025-01-12',
            'event_start_time' => '09:00:00',
            'event_end_time'   => '17:00:00',
        ]);

        Functions\when('get_posts')->justReturn([$post]);
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_the_title')->justReturn('Past Multi-Day Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();
        $data = $response->get_data();

        $this->assertArrayHasKey('events', $data);
        $this->assertCount(1, $data['events'],
            'A past multi-day event (both start and end before today) must appear in archive');
    }

    /**
     * Test archive mode excludes future multi-day events (bug #265)
     */
    public function testArchiveExcludesFutureMultiDayEvent(): void {
        $_GET = [
            'archive'      => 'true',
            'timezone'     => 'UTC',
            'current_time' => '2025-06-01T00:00:00Z',
        ];

        $post = $this->createMockPost(['ID' => 802, 'post_title' => 'Future Multi-Day Event']);
        $this->setPostMeta(802, [
            'event_start_date' => '2025-07-15',
            'event_end_date'   => '2025-07-18',
            'event_start_time' => '09:00:00',
            'event_end_time'   => '17:00:00',
        ]);

        Functions\when('get_posts')->justReturn([$post]);
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_the_title')->justReturn('Future Multi-Day Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();
        $data = $response->get_data();

        $this->assertArrayHasKey('events', $data);
        $this->assertCount(0, $data['events'],
            'A future multi-day event (start date after today) must NOT appear in archive — bug #265');
    }

    /**
     * Test archive mode excludes ongoing multi-day events (started past, ends future)
     */
    public function testArchiveExcludesOngoingMultiDayEvent(): void {
        $_GET = [
            'archive'      => 'true',
            'timezone'     => 'UTC',
            'current_time' => '2025-06-01T12:00:00Z',
        ];

        $post = $this->createMockPost(['ID' => 803, 'post_title' => 'Ongoing Multi-Day Event']);
        $this->setPostMeta(803, [
            'event_start_date' => '2025-05-28',
            'event_end_date'   => '2025-06-05',
            'event_start_time' => '09:00:00',
            'event_end_time'   => '17:00:00',
        ]);

        Functions\when('get_posts')->justReturn([$post]);
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_the_title')->justReturn('Ongoing Multi-Day Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();
        $data = $response->get_data();

        $this->assertArrayHasKey('events', $data);
        $this->assertCount(0, $data['events'],
            'An ongoing multi-day event (started past, ends future) must NOT appear in archive');
    }

    /**
     * Test archive mode excludes future single-day events
     */
    public function testArchiveExcludesFutureSingleDayEvent(): void {
        $_GET = [
            'archive'      => 'true',
            'timezone'     => 'UTC',
            'current_time' => '2025-06-01T00:00:00Z',
        ];

        $post = $this->createMockPost(['ID' => 804, 'post_title' => 'Future Single-Day Event']);
        $this->setPostMeta(804, [
            'event_start_date' => '2025-08-01',
            'event_start_time' => '14:00:00',
            'event_end_time'   => '16:00:00',
        ]);

        Functions\when('get_posts')->justReturn([$post]);
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_the_title')->justReturn('Future Single-Day Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();
        $data = $response->get_data();

        $this->assertArrayHasKey('events', $data);
        $this->assertCount(0, $data['events'],
            'A future single-day event must NOT appear in archive');
    }

    /**
     * Test get_events with date range filter
     */
    public function testGetEventsWithDateRangeFilter(): void {
        $_GET = [
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31'
        ];

        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_site_url')->justReturn('https://example.com');

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test get_events with categories and tags filter
     */
    public function testGetEventsWithCategoriesAndTagsFilter(): void {
        $_GET = [
            'categories' => 'news,events',
            'tags' => 'featured',
            'category_relation' => 'OR'
        ];

        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_term_by')->justReturn((object)['term_id' => 1]);

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test get_events sorts events correctly
     */
    public function testGetEventsSortsEventsCorrectly(): void {
        $_GET = [
            'order' => 'ASC'
        ];

        $post1 = $this->createMockPost(['ID' => 1, 'post_title' => 'Event A']);
        $post2 = $this->createMockPost(['ID' => 2, 'post_title' => 'Event B']);

        $this->setPostMeta(1, [
            'event_start_date' => '2024-06-15',
            'event_start_time' => '10:00'
        ]);
        $this->setPostMeta(2, [
            'event_start_date' => '2024-06-14',
            'event_start_time' => '10:00'
        ]);

        Functions\when('get_posts')->justReturn([$post1, $post2]);
        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->alias(function($post) {
            return $post->post_title;
        });
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();

        $data = $response->get_data();
        $this->assertArrayHasKey('events', $data);
    }

    /**
     * Test get_events with invalid order defaults to ASC
     */
    public function testGetEventsWithInvalidOrderDefaultsToASC(): void {
        $_GET = [
            'order' => 'INVALID'
        ];

        Functions\when('get_posts')->justReturn([]);
        Functions\when('get_site_url')->justReturn('https://example.com');

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test search_all_events uses limit parameter when per_page not set
     */
    public function testSearchAllEventsUsesLimitParameter(): void {
        $this->loginAsAdmin();

        Functions\when('get_posts')->justReturn([]);
        Functions\when('wp_date')->justReturn('2024-06-15');

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/search-all');
        $request->set_param('limit', 50);

        $response = EventsController::search_all_events($request);

        $data = $response->get_data();
        $this->assertEquals(50, $data['per_page']);
    }

    /**
     * Test search_all_events with hide_past false
     */
    public function testSearchAllEventsWithHidePastFalse(): void {
        $this->loginAsAdmin();

        Functions\when('get_posts')->justReturn([]);
        Functions\when('wp_date')->justReturn('2024-06-15');

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/search-all');
        $request->set_param('hide_past', 'false');

        $response = EventsController::search_all_events($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test search_all_events searches external sources
     */
    public function testSearchAllEventsSearchesExternalSources(): void {
        $this->loginAsAdmin();

        $this->mockGetOption([
            'mayo_settings' => [
                'bmlt_root_server' => 'https://bmlt.example.com',
                'notification_email' => 'admin@example.com'
            ],
            'mayo_external_sources' => [
                [
                    'id' => 'ext1',
                    'url' => 'https://external.example.com',
                    'name' => 'External',
                    'enabled' => true
                ]
            ],
            'admin_email' => 'admin@example.com'
        ]);

        Functions\when('get_posts')->justReturn([]);
        Functions\when('wp_date')->justReturn('2024-06-15');

        $this->mockWpRemoteGet([
            'events' => [
                'code' => 200,
                'body' => [
                    'events' => [
                        [
                            'id' => 100,
                            'title' => 'External Event',
                            'slug' => 'external-event',
                            'meta' => ['event_start_date' => '2024-07-01']
                        ]
                    ]
                ]
            ]
        ]);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/search-all');
        $request->set_param('search', 'External');

        $response = EventsController::search_all_events($request);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test get_event_by_id returns 404 for unpublished event
     */
    public function testGetEventByIdReturns404ForUnpublishedEvent(): void {
        $post = $this->createMockPost([
            'ID' => 202,
            'post_type' => 'mayo_event',
            'post_status' => 'draft'
        ]);

        Functions\when('get_post')->justReturn($post);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/events/202');
        $request->set_param('id', '202');

        $response = EventsController::get_event_by_id($request);

        $this->assertInstanceOf(\WP_Error::class, $response);
    }

    /**
     * Test submit_event with invalid recurring pattern string
     */
    public function testSubmitEventWithInvalidRecurringPatternString(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Region']]
            ]
        ]);

        Functions\expect('wp_insert_post')->once()->andReturn(130);
        Functions\expect('add_post_meta')->andReturn(true);

        $post = $this->createMockPost(['ID' => 130, 'post_title' => 'Event']);
        $this->mockGetPost($post);
        $this->mockGetTheTitle('Event');
        $this->mockHasPostThumbnail(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $request = $this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Event',
            'event_type' => 'Meeting',
            'event_start_date' => '2024-06-15',
            'event_end_date' => '2024-06-15',
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'timezone' => 'America/New_York',
            'service_body' => '1',
            'email' => 'contact@example.com',
            'contact_name' => 'John Doe',
            'recurring_pattern' => 'invalid-json-string'
        ]);

        $response = EventsController::submit_event($request);

        $this->assertEquals(200, $response->get_status());
    }

    /**
     * Test format_event includes linked announcements
     */
    public function testFormatEventIncludesLinkedAnnouncements(): void {
        $post = $this->createMockPost(['ID' => 450, 'post_title' => 'Event']);

        Functions\when('get_post')->justReturn($post);
        Functions\when('get_the_title')->justReturn('Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $event = EventsController::format_event($post);

        $this->assertArrayHasKey('linked_announcements', $event);
    }

    /**
     * Test get_events returns recurring events
     */
    public function testGetEventsReturnsRecurringEvents(): void {
        $_GET = [];

        $post = $this->createMockPost([
            'ID' => 600,
            'post_title' => 'Recurring Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        // Set up recurring event meta
        $this->setPostMeta(600, [
            'event_start_date' => date('Y-m-d'),
            'event_end_date' => date('Y-m-d'),
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'recurring_pattern' => [
                'type' => 'daily',
                'interval' => 1,
                'endDate' => date('Y-m-d', strtotime('+30 days'))
            ],
            'skipped_occurrences' => []
        ]);

        // First call for non-recurring, second for recurring
        $callCount = 0;
        Functions\when('get_posts')->alias(function($args) use ($post, &$callCount) {
            $callCount++;
            if (isset($args['meta_query'])) {
                // Recurring query
                foreach ($args['meta_query'] as $query) {
                    if (isset($query['key']) && $query['key'] === 'recurring_pattern') {
                        return [$post];
                    }
                }
            }
            return [];
        });

        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Recurring Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test get_events with weekly recurring events
     */
    public function testGetEventsWithWeeklyRecurringEvents(): void {
        $_GET = [];

        $post = $this->createMockPost([
            'ID' => 601,
            'post_title' => 'Weekly Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        $this->setPostMeta(601, [
            'event_start_date' => date('Y-m-d'),
            'event_end_date' => date('Y-m-d'),
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'recurring_pattern' => [
                'type' => 'weekly',
                'interval' => 1,
                'weekdays' => [1, 3, 5],
                'endDate' => date('Y-m-d', strtotime('+60 days'))
            ],
            'skipped_occurrences' => []
        ]);

        Functions\when('get_posts')->alias(function($args) use ($post) {
            if (isset($args['meta_query'])) {
                foreach ($args['meta_query'] as $query) {
                    if (isset($query['key']) && $query['key'] === 'recurring_pattern') {
                        return [$post];
                    }
                }
            }
            return [];
        });

        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Weekly Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test get_events with monthly recurring events by date
     */
    public function testGetEventsWithMonthlyRecurringEventsByDate(): void {
        $_GET = [];

        $post = $this->createMockPost([
            'ID' => 602,
            'post_title' => 'Monthly Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        $this->setPostMeta(602, [
            'event_start_date' => date('Y-m-15'),
            'event_end_date' => date('Y-m-15'),
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'recurring_pattern' => [
                'type' => 'monthly',
                'interval' => 1,
                'monthlyType' => 'date',
                'monthlyDate' => 15,
                'endDate' => date('Y-m-d', strtotime('+6 months'))
            ],
            'skipped_occurrences' => []
        ]);

        Functions\when('get_posts')->alias(function($args) use ($post) {
            if (isset($args['meta_query'])) {
                foreach ($args['meta_query'] as $query) {
                    if (isset($query['key']) && $query['key'] === 'recurring_pattern') {
                        return [$post];
                    }
                }
            }
            return [];
        });

        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Monthly Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test get_events with monthly recurring events by weekday
     */
    public function testGetEventsWithMonthlyRecurringEventsByWeekday(): void {
        $_GET = [];

        $post = $this->createMockPost([
            'ID' => 603,
            'post_title' => 'Monthly Weekday Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        $this->setPostMeta(603, [
            'event_start_date' => date('Y-m-d'),
            'event_end_date' => date('Y-m-d'),
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'recurring_pattern' => [
                'type' => 'monthly',
                'interval' => 1,
                'monthlyWeekday' => '2,1',
                'endDate' => date('Y-m-d', strtotime('+6 months'))
            ],
            'skipped_occurrences' => []
        ]);

        Functions\when('get_posts')->alias(function($args) use ($post) {
            if (isset($args['meta_query'])) {
                foreach ($args['meta_query'] as $query) {
                    if (isset($query['key']) && $query['key'] === 'recurring_pattern') {
                        return [$post];
                    }
                }
            }
            return [];
        });

        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Monthly Weekday Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Test get_events with monthly recurring using last weekday of month
     */
    public function testGetEventsWithMonthlyLastWeekdayOfMonth(): void {
        $_GET = [];

        $post = $this->createMockPost([
            'ID' => 604,
            'post_title' => 'Last Friday Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        $this->setPostMeta(604, [
            'event_start_date' => date('Y-m-d'),
            'event_end_date' => date('Y-m-d'),
            'event_start_time' => '18:00',
            'event_end_time' => '19:00',
            'recurring_pattern' => [
                'type' => 'monthly',
                'interval' => 1,
                'monthlyWeekday' => '-1,5',
                'endDate' => date('Y-m-d', strtotime('+6 months'))
            ],
            'skipped_occurrences' => []
        ]);

        Functions\when('get_posts')->alias(function($args) use ($post) {
            if (isset($args['meta_query'])) {
                foreach ($args['meta_query'] as $query) {
                    if (isset($query['key']) && $query['key'] === 'recurring_pattern') {
                        return [$post];
                    }
                }
            }
            return [];
        });

        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Last Friday Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
    }

    /**
     * Invoke the private static generate_recurring_events and return the
     * generated occurrence start dates (Y-m-d) in order.
     *
     * @return string[]
     */
    private function generatedRecurringDates(\WP_Post $post, array $pattern): array {
        $method = new \ReflectionMethod(EventsController::class, 'generate_recurring_events');
        $method->setAccessible(true);
        $events = $method->invoke(null, $post, $pattern);

        return array_map(function ($event) {
            return $event['meta']['event_start_date'];
        }, $events);
    }

    /**
     * Set up the common WP function stubs needed to format a recurring event.
     */
    private function stubRecurringFormatters(string $title): void {
        $this->mockGetTheTitle($title);
        $this->mockHasPostThumbnail(false);
        Functions\when('wp_get_post_terms')->justReturn([]);
        Functions\when('get_term_link')->justReturn('https://example.com/category/test');
    }

    /**
     * "Monday before the 3rd Tuesday" (anchor "3,2", before, target Monday)
     * must land on the Monday immediately preceding the 3rd Tuesday each month.
     */
    public function testRelativeMonthlyMondayBeforeThirdTuesday(): void {
        $post = $this->createMockPost([
            'ID' => 620,
            'post_title' => 'Fellowship Development',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);
        $this->mockGetPost($post);
        $this->stubRecurringFormatters('Fellowship Development');

        $this->setPostMeta(620, [
            'event_start_date' => '2025-01-01',
            'event_end_date' => '2025-01-01',
            'skipped_occurrences' => []
        ]);

        $dates = $this->generatedRecurringDates($post, [
            'type' => 'monthly',
            'interval' => 1,
            'monthlyType' => 'relative',
            'monthlyWeekday' => '3,2',
            'relativeOffsetWeekday' => 1,
            'relativeOffsetDirection' => 'before',
            'endDate' => '2025-06-30'
        ]);

        $this->assertSame(
            ['2025-02-17', '2025-03-17', '2025-04-14', '2025-05-19', '2025-06-16'],
            $dates
        );
    }

    /**
     * "Thursday after the 3rd Tuesday" (anchor "3,2", after, target Thursday)
     * must land on the Thursday immediately following the 3rd Tuesday.
     */
    public function testRelativeMonthlyThursdayAfterThirdTuesday(): void {
        $post = $this->createMockPost([
            'ID' => 621,
            'post_title' => 'Public Relations',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);
        $this->mockGetPost($post);
        $this->stubRecurringFormatters('Public Relations');

        $this->setPostMeta(621, [
            'event_start_date' => '2025-01-01',
            'event_end_date' => '2025-01-01',
            'skipped_occurrences' => []
        ]);

        $dates = $this->generatedRecurringDates($post, [
            'type' => 'monthly',
            'interval' => 1,
            'monthlyType' => 'relative',
            'monthlyWeekday' => '3,2',
            'relativeOffsetWeekday' => 4,
            'relativeOffsetDirection' => 'after',
            'endDate' => '2025-06-30'
        ]);

        $this->assertSame(
            ['2025-02-20', '2025-03-20', '2025-04-17', '2025-05-22', '2025-06-19'],
            $dates
        );
    }

    /**
     * The offset date may legitimately fall in the adjacent month. With anchor
     * "1,2" (1st Tuesday) and Monday-before, April 2025's 1st Tuesday is Apr 1,
     * so the occurrence lands on Mar 31 — the prior month. This is expected.
     */
    public function testRelativeMonthlyOffsetCrossesMonthBoundary(): void {
        $post = $this->createMockPost([
            'ID' => 622,
            'post_title' => 'Boundary Crosser',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);
        $this->mockGetPost($post);
        $this->stubRecurringFormatters('Boundary Crosser');

        $this->setPostMeta(622, [
            'event_start_date' => '2025-01-01',
            'event_end_date' => '2025-01-01',
            'skipped_occurrences' => []
        ]);

        $dates = $this->generatedRecurringDates($post, [
            'type' => 'monthly',
            'interval' => 1,
            'monthlyType' => 'relative',
            'monthlyWeekday' => '1,2',
            'relativeOffsetWeekday' => 1,
            'relativeOffsetDirection' => 'before',
            'endDate' => '2025-05-31'
        ]);

        // Feb 3, Mar 3, Mar 31 (April's 1st Tue is Apr 1 → Monday before is Mar 31), May 5.
        $this->assertSame(
            ['2025-02-03', '2025-03-03', '2025-03-31', '2025-05-05'],
            $dates
        );
    }

    /**
     * skipped_occurrences must be honored against the offset date, not the anchor.
     */
    public function testRelativeMonthlySkipsOffsetDate(): void {
        $post = $this->createMockPost([
            'ID' => 623,
            'post_title' => 'Skips Offset',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);
        $this->mockGetPost($post);
        $this->stubRecurringFormatters('Skips Offset');

        $this->setPostMeta(623, [
            'event_start_date' => '2025-01-01',
            'event_end_date' => '2025-01-01',
            'skipped_occurrences' => ['2025-03-17']
        ]);

        $dates = $this->generatedRecurringDates($post, [
            'type' => 'monthly',
            'interval' => 1,
            'monthlyType' => 'relative',
            'monthlyWeekday' => '3,2',
            'relativeOffsetWeekday' => 1,
            'relativeOffsetDirection' => 'before',
            'endDate' => '2025-06-30'
        ]);

        $this->assertNotContains('2025-03-17', $dates);
        $this->assertSame(
            ['2025-02-17', '2025-04-14', '2025-05-19', '2025-06-16'],
            $dates
        );
    }

    /**
     * Test get_events hides events after their end time passes
     *
     * This test verifies the fix for issue #237 where events remained visible
     * after their scheduled end time. The end date worked correctly but the
     * end time was ignored.
     *
     * Uses UTC timezone consistently to avoid server timezone dependencies.
     */
    public function testGetEventsHidesEventsAfterEndTime(): void {
        // Use fixed dates to avoid timezone ambiguity
        // Event ends at 14:00 UTC, current time is 15:00 UTC
        $eventDate = '2030-06-15';
        $eventStartTime = '13:00:00';
        $eventEndTime = '14:00:00';
        $currentTimeUtc = '2030-06-15T15:00:00Z';  // 1 hour after event ends

        $post = $this->createMockPost([
            'ID' => 700,
            'post_title' => 'Past Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        $this->setPostMeta(700, [
            'event_start_date' => $eventDate,
            'event_end_date' => $eventDate,
            'event_start_time' => $eventStartTime,
            'event_end_time' => $eventEndTime
        ]);

        Functions\when('get_posts')->justReturn([$post]);
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Past Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        // Use UTC timezone consistently for both event and current time
        $_GET = [
            'timezone' => 'UTC',
            'current_time' => $currentTimeUtc
        ];

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();

        // The event should not appear in the list since its end time has passed
        $this->assertArrayHasKey('events', $data);
        $this->assertCount(0, $data['events'], 'Event should be hidden after its end time passes');
    }

    /**
     * Test get_events shows events that have not ended yet
     *
     * Uses UTC timezone consistently to avoid server timezone dependencies.
     */
    public function testGetEventsShowsEventsBeforeEndTime(): void {
        // Use fixed dates to avoid timezone ambiguity
        // Event ends at 16:00 UTC, current time is 14:00 UTC (2 hours before)
        $eventDate = '2030-06-15';
        $eventStartTime = '13:00:00';
        $eventEndTime = '16:00:00';
        $currentTimeUtc = '2030-06-15T14:00:00Z';  // 2 hours before event ends

        $post = $this->createMockPost([
            'ID' => 701,
            'post_title' => 'Ongoing Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        $this->setPostMeta(701, [
            'event_start_date' => $eventDate,
            'event_end_date' => $eventDate,
            'event_start_time' => $eventStartTime,
            'event_end_time' => $eventEndTime
        ]);

        Functions\when('get_posts')->justReturn([$post]);
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Ongoing Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        // Use UTC timezone consistently for both event and current time
        $_GET = [
            'timezone' => 'UTC',
            'current_time' => $currentTimeUtc
        ];

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();

        // The event should appear since its end time has not passed
        $this->assertArrayHasKey('events', $data);
        $this->assertCount(1, $data['events'], 'Event should be visible before its end time passes');
    }

    /**
     * Test get_events with timezone offset shows event before end time
     *
     * This test reproduces the timezone mismatch bug where an event is incorrectly
     * hidden when the server timezone (UTC) differs from the user's timezone.
     *
     * Scenario:
     * - Event ends at 23:25 EST on Jan 18
     * - Current time is 23:12 EST (passed as 04:12 UTC on Jan 19)
     * - Event should still be visible because 23:12 < 23:25 in EST
     *
     * The bug was that DateTime objects were created without timezone, causing
     * the event's end time (23:25 UTC) to be compared against the user's current
     * time (04:12 UTC), incorrectly filtering out the event.
     */
    public function testGetEventsWithTimezoneOffsetShowsEventBeforeEndTime(): void {
        $post = $this->createMockPost([
            'ID' => 800,
            'post_title' => 'Test Expire Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        // Event on Jan 18, 2026, ending at 23:25 EST
        $this->setPostMeta(800, [
            'event_start_date' => '2026-01-18',
            'event_end_date' => '2026-01-18',
            'event_start_time' => '23:00',
            'event_end_time' => '23:25'
        ]);

        Functions\when('get_posts')->justReturn([$post]);
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Test Expire Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        // Current time is 23:12 EST = 04:12 UTC on Jan 19
        // The event ends at 23:25 EST, so it should still be visible (13 minutes left)
        $_GET = [
            'timezone' => 'America/New_York',
            'current_time' => '2026-01-19T04:12:21Z'  // 23:12 EST on Jan 18
        ];

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();

        $this->assertArrayHasKey('events', $data);
        $this->assertCount(1, $data['events'], 'Event should be visible since current time (23:12 EST) is before event end time (23:25 EST)');
    }

    /**
     * Test get_events with timezone offset hides event after end time
     *
     * Companion test to verify the event IS hidden when the time has passed.
     */
    public function testGetEventsWithTimezoneOffsetHidesEventAfterEndTime(): void {
        $post = $this->createMockPost([
            'ID' => 801,
            'post_title' => 'Expired Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        // Event on Jan 18, 2026, ending at 23:25 EST
        $this->setPostMeta(801, [
            'event_start_date' => '2026-01-18',
            'event_end_date' => '2026-01-18',
            'event_start_time' => '23:00',
            'event_end_time' => '23:25'
        ]);

        Functions\when('get_posts')->justReturn([$post]);
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Expired Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        // Current time is 23:30 EST = 04:30 UTC on Jan 19
        // The event ended at 23:25 EST, so it should be hidden
        $_GET = [
            'timezone' => 'America/New_York',
            'current_time' => '2026-01-19T04:30:00Z'  // 23:30 EST on Jan 18
        ];

        $response = EventsController::get_events();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();

        $this->assertArrayHasKey('events', $data);
        $this->assertCount(0, $data['events'], 'Event should be hidden since current time (23:30 EST) is after event end time (23:25 EST)');
    }

    /**
     * Test get_events uses current_time parameter correctly
     *
     * This test verifies the current_time parameter is properly parsed and used.
     * We use far-future and far-past times to avoid timezone edge cases.
     */
    public function testGetEventsUsesCurrentTimeParameter(): void {
        // Create an event that ends at a specific time
        $eventDate = '2030-06-15'; // Far future date to avoid any timezone issues

        $post = $this->createMockPost([
            'ID' => 702,
            'post_title' => 'Future Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);

        $this->setPostMeta(702, [
            'event_start_date' => $eventDate,
            'event_end_date' => $eventDate,
            'event_start_time' => '10:00:00',
            'event_end_time' => '14:00:00'  // 2 PM
        ]);

        Functions\when('get_posts')->justReturn([$post]);
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_site_url')->justReturn('https://example.com');
        Functions\when('get_the_title')->justReturn('Future Event');
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        // Test 1: When "now" is before the event starts, it should be visible
        $_GET = [
            'timezone' => 'UTC',
            'current_time' => '2030-06-15T08:00:00Z'  // 8 AM, before event starts
        ];

        $response = EventsController::get_events();
        $data = $response->get_data();
        $this->assertCount(1, $data['events'], 'Event should be visible when current time is before event starts');

        // Test 2: When "now" is during the event, it should still be visible
        $_GET = [
            'timezone' => 'UTC',
            'current_time' => '2030-06-15T12:00:00Z'  // Noon, during the event
        ];

        $response = EventsController::get_events();
        $data = $response->get_data();
        $this->assertCount(1, $data['events'], 'Event should be visible when current time is during the event');

        // Test 3: When "now" is after the event ends, it should be hidden
        $_GET = [
            'timezone' => 'UTC',
            'current_time' => '2030-06-15T15:00:00Z'  // 3 PM, after event ends at 2 PM
        ];

        $response = EventsController::get_events();
        $data = $response->get_data();
        $this->assertCount(0, $data['events'], 'Event should be hidden when current time is after event ends');
    }

    /**
     * Invoke the private static effective_source_filter for testing.
     */
    private function effectiveSourceFilter(array $source, string $key): string {
        $method = new \ReflectionMethod(EventsController::class, 'effective_source_filter');
        $method->setAccessible(true);
        return $method->invoke(null, $source, $key);
    }

    /**
     * The source default is used for an external feed facet when the visitor
     * has not set that filter via $_GET. Same value drives both the forwarded
     * param and the local post-fetch enforcement, so they cannot drift.
     */
    public function testEffectiveSourceFilterUsesSourceDefault(): void {
        $_GET = [];
        $source = ['categories' => 'conventions'];

        $this->assertSame('conventions', $this->effectiveSourceFilter($source, 'categories'));
    }

    /**
     * The visitor's live $_GET selection overrides the source default.
     */
    public function testEffectiveSourceFilterVisitorOverridesSource(): void {
        $_GET = ['categories' => 'workshops'];
        $source = ['categories' => 'conventions'];

        $this->assertSame('workshops', $this->effectiveSourceFilter($source, 'categories'));
    }

    /**
     * No visitor value and no source default resolves to an empty string,
     * which the enforcement treats as "no constraint" (no leak, no default).
     */
    public function testEffectiveSourceFilterEmptyWhenUnset(): void {
        $_GET = [];

        $this->assertSame('', $this->effectiveSourceFilter([], 'categories'));
    }

    /**
     * Invoke the private static event_matches_event_type_filter for testing.
     */
    private function eventMatchesEventType(string $eventType, string $filter): bool {
        $method = new \ReflectionMethod(EventsController::class, 'event_matches_event_type_filter');
        $method->setAccessible(true);
        return $method->invoke(null, $eventType, $filter);
    }

    /**
     * An empty filter constrains nothing — every event type passes. This keeps
     * external feeds with no event_type selection unaffected.
     */
    public function testEventTypeFilterEmptyKeepsEverything(): void {
        $this->assertTrue($this->eventMatchesEventType('Service', ''));
        $this->assertTrue($this->eventMatchesEventType('Activity', ''));
        $this->assertTrue($this->eventMatchesEventType('', ''));
    }

    /**
     * The reported bug (#251): filtering on Service must hide Activity events
     * coming from an external feed. An include filter keeps only its own types.
     */
    public function testEventTypeFilterIncludeHidesOtherTypes(): void {
        $this->assertTrue($this->eventMatchesEventType('Service', 'Service'));
        $this->assertFalse($this->eventMatchesEventType('Activity', 'Service'));
        $this->assertFalse($this->eventMatchesEventType('', 'Service'));
    }

    /**
     * Multiple include tokens keep any listed type.
     */
    public function testEventTypeFilterMultipleIncludes(): void {
        $this->assertTrue($this->eventMatchesEventType('Service', 'Service,Activity'));
        $this->assertTrue($this->eventMatchesEventType('Activity', 'Service,Activity'));
        $this->assertFalse($this->eventMatchesEventType('Celebration', 'Service,Activity'));
    }

    /**
     * A "-" prefixed token excludes that type; everything else passes.
     */
    public function testEventTypeFilterExcludeHidesOnlyExcluded(): void {
        $this->assertFalse($this->eventMatchesEventType('Celebration', '-Celebration'));
        $this->assertTrue($this->eventMatchesEventType('Service', '-Celebration'));
        $this->assertTrue($this->eventMatchesEventType('Activity', '-Celebration'));
    }

    /**
     * Include and exclude tokens can be mixed; exclude wins over an implied
     * include for the same type.
     */
    public function testEventTypeFilterMixedIncludeAndExclude(): void {
        $this->assertTrue($this->eventMatchesEventType('Service', 'Service,-Celebration'));
        $this->assertFalse($this->eventMatchesEventType('Activity', 'Service,-Celebration'));
        $this->assertFalse($this->eventMatchesEventType('Celebration', 'Service,-Celebration'));
    }

    /**
     * Invoke the private static event_matches_service_body_filter for testing.
     */
    private function eventMatchesServiceBody(string $eventServiceBody, string $filter): bool {
        $method = new \ReflectionMethod(EventsController::class, 'event_matches_service_body_filter');
        $method->setAccessible(true);
        return $method->invoke(null, $eventServiceBody, $filter);
    }

    /**
     * An empty service_body filter constrains nothing.
     */
    public function testServiceBodyFilterEmptyKeepsEverything(): void {
        $this->assertTrue($this->eventMatchesServiceBody('5', ''));
        $this->assertTrue($this->eventMatchesServiceBody('', ''));
    }

    /**
     * Service body include keeps only matching IDs (OR within the facet).
     */
    public function testServiceBodyFilterIncludeHidesNonMatches(): void {
        $this->assertTrue($this->eventMatchesServiceBody('5', '5'));
        $this->assertTrue($this->eventMatchesServiceBody('10', '5,10'));
        $this->assertFalse($this->eventMatchesServiceBody('20', '5,10'));
        $this->assertFalse($this->eventMatchesServiceBody('', '5'));
    }

    /**
     * Set up a yearly-recurring post and return its generated occurrence dates.
     *
     * @return string[]
     */
    private function yearlyDates(int $id, string $start, array $pattern, array $skipped = []): array {
        $post = $this->createMockPost([
            'ID' => $id,
            'post_title' => 'Annual Convention',
            'post_type' => 'mayo_event',
            'post_status' => 'publish'
        ]);
        $this->mockGetPost($post);
        $this->stubRecurringFormatters('Annual Convention');
        $this->setPostMeta($id, [
            'event_start_date' => $start,
            'event_end_date' => $start,
            'skipped_occurrences' => $skipped
        ]);

        return $this->generatedRecurringDates($post, array_merge(['type' => 'yearly', 'interval' => 1], $pattern));
    }

    /**
     * Annual recurrence repeats on the start date's month and day each year.
     */
    public function testYearlyRepeatsOnStartDateEachYear(): void {
        $dates = $this->yearlyDates(630, '2025-07-04', ['endDate' => '2028-12-31']);

        $this->assertSame(['2026-07-04', '2027-07-04', '2028-07-04'], $dates);
    }

    /**
     * The end date is inclusive: an occurrence on the end date is kept.
     */
    public function testYearlyEndDateIsInclusive(): void {
        $dates = $this->yearlyDates(631, '2025-07-04', ['endDate' => '2027-07-04']);

        $this->assertSame(['2026-07-04', '2027-07-04'], $dates);
    }

    /**
     * An interval of 2 repeats every other year.
     */
    public function testYearlyHonorsInterval(): void {
        $dates = $this->yearlyDates(632, '2025-03-10', ['interval' => 2, 'endDate' => '2031-12-31']);

        $this->assertSame(['2027-03-10', '2029-03-10', '2031-03-10'], $dates);
    }

    /**
     * A Feb 29 start only recurs in leap years, rather than drifting to Mar 1.
     */
    public function testYearlyLeapDayOnlyRecursInLeapYears(): void {
        $dates = $this->yearlyDates(633, '2024-02-29', ['endDate' => '2033-12-31']);

        $this->assertSame(['2028-02-29', '2032-02-29'], $dates);
    }

    /**
     * Skipped occurrences are omitted from annual recurrences.
     */
    public function testYearlySkipsSkippedOccurrences(): void {
        $dates = $this->yearlyDates(634, '2025-10-01', ['endDate' => '2028-12-31'], ['2027-10-01']);

        $this->assertSame(['2026-10-01', '2028-10-01'], $dates);
    }

    /**
     * Without an end date, annual recurrence generates ten years ahead.
     */
    public function testYearlyWithoutEndDateIsCapped(): void {
        $dates = $this->yearlyDates(635, '2025-05-20', []);

        $this->assertCount(10, $dates);
        $this->assertSame('2026-05-20', $dates[0]);
        $this->assertSame('2035-05-20', $dates[9]);
    }

    /**
     * Test build_event_email_content with yearly recurring
     */
    public function testBuildEventEmailContentWithYearlyRecurring(): void {
        $this->mockWpRemoteGet([
            'GetServiceBodies' => [
                'code' => 200,
                'body' => [['id' => '1', 'name' => 'Region']]
            ]
        ]);

        $params = [
            'event_name' => 'Annual Convention',
            'event_type' => 'Convention',
            'service_body' => '1',
            'event_start_date' => '2025-07-04',
            'event_start_time' => '09:00',
            'event_end_date' => '2025-07-04',
            'event_end_time' => '17:00',
            'timezone' => 'America/New_York',
            'contact_name' => 'Jane',
            'email' => 'jane@example.com',
            'recurring_pattern' => [
                'type' => 'yearly',
                'interval' => 2
            ]
        ];

        $result = EventsController::build_event_email_content($params, 'Event: %s', 'https://test.com');

        $this->assertStringContainsString('Recurring Pattern: Annually (every 2 years)', $result['message']);
    }

    /**
     * Stub what format_event needs and serve $post from get_post.
     */
    private function setUpEventDetailsById(\WP_Post $post): void {
        Functions\when('get_post')->justReturn($post);
        Functions\when('get_the_title')->justReturn($post->post_title);
        Functions\when('has_post_thumbnail')->justReturn(false);
        Functions\when('wp_get_post_terms')->justReturn([]);
    }

    private function requestEventDetailsById(int $id) {
        $request = new \WP_REST_Request('GET', '/event-manager/v1/event-by-id/' . $id);
        $request->set_param('id', (string) $id);
        return EventsController::get_event_details_by_id($request);
    }

    /**
     * Published events load by ID for anyone, like the slug endpoint.
     */
    public function testGetEventDetailsByIdReturnsPublishedEventToVisitors(): void {
        $post = $this->createMockPost([
            'ID' => 500,
            'post_title' => 'Published Event',
            'post_type' => 'mayo_event',
            'post_status' => 'publish',
        ]);
        $this->setUpEventDetailsById($post);
        $this->logoutUser();

        $response = $this->requestEventDetailsById(500);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();
        $this->assertEquals(500, $data['id']);
        $this->assertEquals('Published Event', $data['title']['rendered']);
    }

    /**
     * Previewing a Pending Review or Draft event works for a user who can
     * edit it (issue #359).
     *
     * @dataProvider unpublishedStatusProvider
     */
    public function testGetEventDetailsByIdReturnsUnpublishedEventToEditors(string $status): void {
        $post = $this->createMockPost([
            'ID' => 501,
            'post_title' => 'Submitted Event',
            'post_type' => 'mayo_event',
            'post_status' => $status,
        ]);
        $this->setUpEventDetailsById($post);

        $checked = [];
        Functions\when('current_user_can')->alias(function ($cap, ...$args) use (&$checked) {
            $checked[] = [$cap, $args];
            return $cap === 'edit_post' && ($args[0] ?? null) === 501;
        });

        $response = $this->requestEventDetailsById(501);

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $this->assertEquals(501, $response->get_data()['id']);
        $this->assertContains(['edit_post', [501]], $checked);
    }

    /**
     * Unpublished events stay hidden from visitors who can't edit them, with
     * the same 404 as a missing event.
     *
     * @dataProvider unpublishedStatusProvider
     */
    public function testGetEventDetailsByIdHidesUnpublishedEventFromVisitors(string $status): void {
        $post = $this->createMockPost([
            'ID' => 502,
            'post_type' => 'mayo_event',
            'post_status' => $status,
        ]);
        $this->setUpEventDetailsById($post);
        $this->logoutUser();

        $response = $this->requestEventDetailsById(502);

        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertEquals('no_event', $response->get_error_code());
        $this->assertEquals(404, $response->get_error_data()['status']);
    }

    /**
     * The details page loads by ID, so the ?date= occurrence must apply there too. [#351]
     */
    public function testGetEventDetailsByIdReturnsRequestedOccurrence(): void {
        $post = $this->createMockPost([
            'ID' => 504,
            'post_title' => 'Weekly Meeting',
            'post_type' => 'mayo_event',
            'post_status' => 'publish',
        ]);
        $this->setUpEventDetailsById($post);
        $this->setPostMeta(504, [
            'event_start_date' => '2026-01-01',
            'event_end_date' => '2026-01-01',
            'recurring_pattern' => ['type' => 'weekly', 'interval' => 1, 'weekdays' => [4], 'endDate' => '2026-12-31'],
            'skipped_occurrences' => [],
        ]);

        $request = new \WP_REST_Request('GET', '/event-manager/v1/event-by-id/504');
        $request->set_param('id', '504');
        $request->set_param('date', '2026-02-05');
        $data = EventsController::get_event_details_by_id($request)->get_data();

        $this->assertSame('2026-02-05', $data['meta']['event_start_date']);
        $this->assertSame('2026-02-05', $data['meta']['event_end_date']);
        $this->assertTrue($data['recurring']);
    }

    public static function unpublishedStatusProvider(): array {
        return [
            'pending' => ['pending'],
            'draft' => ['draft'],
            'future' => ['future'],
            'private' => ['private'],
        ];
    }

    /**
     * Trashed events are not served even to editors.
     */
    public function testGetEventDetailsByIdHidesTrashedEvent(): void {
        $post = $this->createMockPost([
            'ID' => 503,
            'post_type' => 'mayo_event',
            'post_status' => 'trash',
        ]);
        $this->setUpEventDetailsById($post);
        Functions\when('current_user_can')->justReturn(true);

        $response = $this->requestEventDetailsById(503);

        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertEquals('no_event', $response->get_error_code());
    }

    /**
     * The ID endpoint only serves mayo_event posts.
     */
    public function testGetEventDetailsByIdReturns404ForOtherPostTypes(): void {
        $post = $this->createMockPost([
            'ID' => 504,
            'post_type' => 'post',
            'post_status' => 'publish',
        ]);
        $this->setUpEventDetailsById($post);

        $response = $this->requestEventDetailsById(504);

        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertEquals('no_event', $response->get_error_code());
    }

    /**
     * A missing event returns 404.
     */
    public function testGetEventDetailsByIdReturns404ForMissingEvent(): void {
        Functions\when('get_post')->justReturn(null);

        $response = $this->requestEventDetailsById(999);

        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertEquals('no_event', $response->get_error_code());
    }

    /**
     * Stored patterns that match few or no dates must still finish.
     *
     * @dataProvider degeneratePatterns
     */
    public function testRecurrenceAlwaysEnds(string $start, array $pattern, array $expectedFirst): void {
        $post = $this->createMockPost(['ID' => 640, 'post_title' => 'Loop', 'post_type' => 'mayo_event']);
        $this->mockGetPost($post);
        $this->stubRecurringFormatters('Loop');
        $this->setPostMeta(640, [
            'event_start_date' => $start,
            'event_end_date' => $start,
            'skipped_occurrences' => []
        ]);

        $dates = $this->generatedRecurringDates($post, $pattern);

        $this->assertSame($expectedFirst, array_slice($dates, 0, 2));
    }

    public function degeneratePatterns(): array {
        $monthly = ['type' => 'monthly', 'interval' => 1, 'monthlyType' => 'date'];
        return [
            'day 99 falls back to the start day' => ['2027-03-10', ['monthlyDate' => 99] + $monthly, ['2027-04-10', '2027-05-10']],
            'no day falls back to the start day' => ['2027-03-10', ['monthlyDate' => ''] + $monthly, ['2027-04-10', '2027-05-10']],
            'the 31st, only ever in February' => ['2027-02-01', ['monthlyDate' => 31, 'interval' => 12] + $monthly, []],
            'monthly without an anchor' => ['2027-03-10', ['type' => 'monthly', 'interval' => 1, 'monthlyType' => 'weekday'], []],
            'interval 0' => ['2027-03-01', ['type' => 'daily', 'interval' => 0], ['2027-03-02', '2027-03-03']],
            'weekdays that do not exist' => ['2027-03-01', ['type' => 'weekly', 'interval' => 1, 'weekdays' => [9]], ['2027-03-08', '2027-03-15']],
            'huge interval' => ['2027-03-01', ['type' => 'daily', 'interval' => PHP_INT_MAX], ['2029-11-24', '2032-08-19']],
        ];
    }

    public function testSubmittedShortcodesAndPatternsAreNeutralised(): void {
        $this->mockWpRemoteGet(['GetServiceBodies' => ['code' => 200, 'body' => []]]);
        $stored = null;
        Functions\when('wp_insert_post')->alias(function ($data) use (&$stored) {
            $stored = $data;
            return 123;
        });
        $meta = [];
        Functions\when('add_post_meta')->alias(function ($id, $key, $value) use (&$meta) {
            $meta[$key] = $value;
            return true;
        });
        $this->mockGetPost($this->createMockPost(['ID' => 123, 'post_title' => 'Picnic &lt;img src=x onerror=alert(1)&gt;']));
        $this->mockGetTheTitle('Picnic &lt;img src=x onerror=alert(1)&gt;');
        $this->mockHasPostThumbnail(false);
        Functions\when('wp_get_post_terms')->justReturn([]);

        $response = EventsController::submit_event($this->createRestRequest('POST', '/event-manager/v1/submit-event', [
            'event_name' => 'Picnic', 'description' => 'see [gallery]', 'event_type' => 'Service',
            'event_start_date' => '2027-03-01', 'event_end_date' => '2027-03-01', 'event_start_time' => '10:00',
            'event_end_time' => '11:00', 'timezone' => 'UTC', 'service_body' => '0',
            'email' => 'a@example.org', 'contact_name' => 'A',
            'recurring_pattern' => '{"type":"monthly","interval":0,"monthlyType":"date","monthlyDate":99}',
        ]));

        $this->assertSame('see &#091;gallery]', $stored['post_content']);
        $this->assertSame(['_mayo_submitted' => 1], $stored['meta_input']);
        $this->assertSame(['type' => 'monthly', 'interval' => 1, 'endDate' => '', 'monthlyType' => 'date'], $meta['recurring_pattern']);
        $this->assertSame('Picnic ', $response->get_data()['title']['rendered']);
    }

    public function testYearlyDatesEndForImpossibleYears(): void {
        $dates = (new \ReflectionMethod(EventsController::class, 'yearly_occurrence_dates'));

        $this->assertSame([], $dates->invoke(null, new \DateTime('-2000000000 years'), ['interval' => 1], null, 10));
        $this->assertCount(10, $dates->invoke(null, new \DateTime('2024-02-29'), ['interval' => 3], null, 10));
    }

    public function testBadTimezoneDoesNotStopTheResponse(): void {
        $this->assertFalse((new \ReflectionMethod(EventsController::class, 'occurrence_has_ended'))->invoke(
            null, ['meta' => ['event_start_date' => '2099-01-01', 'timezone' => "UTC\0x"]], new \DateTime()
        ));
    }

    public function testSubmittedUnreadableDatesAreRejected(): void {
        Functions\expect('wp_insert_post')->never();

        foreach (['event_start_date' => 'soon', 'event_end_date' => 'TBD', 'event_start_time' => 'x', 'event_end_time' => 'late'] as $field => $value) {
            $response = EventsController::submit_event($this->createRestRequest('POST', '/event-manager/v1/submit-event', [
                'event_name' => 'Picnic', $field => $value,
            ]));
            $this->assertSame('invalid_date', $response->get_error_code());
        }
    }
}
