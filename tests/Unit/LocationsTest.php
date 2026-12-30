<?php

namespace BmltEnabled\Mayo\Tests\Unit;

use BmltEnabled\Mayo\Locations;
use Brain\Monkey\Functions;

class LocationsTest extends TestCase {

    /** @var array<int, array{type:string,title:string}> */
    private $posts = [];

    protected function setUp(): void {
        parent::setUp();
        $this->mockPostMeta();
        $this->posts = [];

        Functions\when('wp_strip_all_tags')->alias(function ($text) {
            return strip_tags($text);
        });
        Functions\when('get_post_type')->alias(function ($id) {
            return $this->posts[$id]['type'] ?? false;
        });
        // Like core, get_the_title() texturizes; the stored title does not.
        Functions\when('get_the_title')->alias(function ($id) {
            return str_replace("'", '&#8217;', $this->posts[$id]['title'] ?? '');
        });
        Functions\when('get_post_field')->alias(function ($field, $id) {
            return $this->posts[$id]['title'] ?? '';
        });
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('wp_slash')->returnArg();
        Functions\when('wp_json_encode')->alias(function ($value) {
            return json_encode($value);
        });
        Functions\when('delete_post_meta')->alias(function ($id, $key) {
            unset($this->postMeta[$id][$key]);
            return true;
        });
        Functions\when('get_post_stati')->justReturn(['publish' => 'publish', 'draft' => 'draft', 'trash' => 'trash']);
        Functions\when('get_posts')->alias(function ($args) {
            return $this->queryPosts($args);
        });
    }

    private function addLocation(int $id, string $name, string $address, string $details = ''): void {
        $this->posts[$id] = ['type' => 'mayo_location', 'title' => $name, 'status' => 'publish'];
        $this->postMeta[$id] = ['_mayo_location_address' => $address, '_mayo_location_details' => $details];
    }

    private function addEvent(int $id, array $meta): void {
        $this->posts[$id] = ['type' => 'mayo_event', 'title' => 'Event ' . $id, 'status' => 'publish'];
        $this->postMeta[$id] = $meta;
    }

    /** Minimal get_posts() for the queries Locations makes. */
    private function queryPosts(array $args): array {
        $out = [];
        foreach ($this->posts as $id => $post) {
            if ($post['type'] !== $args['post_type']) {
                continue;
            }
            // Like core, 'any' leaves out the Trash.
            $status = $args['post_status'] ?? 'publish';
            if ($status === 'any' ? $post['status'] === 'trash' : !in_array($post['status'], (array) $status, true)) {
                continue;
            }
            if (isset($args['meta_key']) && (int) ($this->postMeta[$id][$args['meta_key']] ?? 0) !== (int) $args['meta_value']) {
                continue;
            }
            $out[] = ($args['fields'] ?? '') === 'ids' ? $id : new \WP_Post((object) [
                'ID' => $id,
                'post_title' => $post['title'],
                'post_type' => $post['type'],
                'post_status' => $post['status'],
            ]);
        }
        return $out;
    }

    public function testInitRegistersHooks(): void {
        $actions = [];
        Functions\when('add_action')->alias(function ($tag) use (&$actions) {
            $actions[] = $tag;
        });
        Functions\when('add_filter')->justReturn(true);

        Locations::init();

        foreach (['init', 'add_meta_boxes', 'save_post_mayo_location', 'enqueue_block_editor_assets', 'before_delete_post', 'wp_ajax_mayo_save_location'] as $hook) {
            $this->assertContains($hook, $actions);
        }
    }

    public function testPostTypeIsStrictlyNonPublic(): void {
        $registered = [];
        Functions\when('register_post_type')->alias(function ($type, $args) use (&$registered) {
            $registered[$type] = $args;
        });

        Locations::register_post_type();

        $args = $registered['mayo_location'];
        foreach (['public', 'publicly_queryable', 'rewrite', 'has_archive', 'show_in_rest'] as $key) {
            $this->assertFalse($args[$key], $key . ' must be false');
        }
        $this->assertTrue($args['exclude_from_search']);
        $this->assertSame('mayo-events', $args['show_in_menu']);
    }

    public function testFindByAddressIsCaseInsensitiveAndExact(): void {
        $this->addLocation(10, 'Grace Church', '245 Maple Street');

        $this->assertSame(10, Locations::find_by_address('  245 MAPLE street '));
        $this->assertSame(0, Locations::find_by_address('245 Maple St'));
        $this->assertSame(0, Locations::find_by_address(''));
    }

    public function testCopyToEventCopiesAllThreeFields(): void {
        $this->addLocation(10, 'Grace Church', '245 Maple Street', 'Side door');
        $this->addEvent(20, []);

        Locations::copy_to_event(20, 10);

        $this->assertSame('Grace Church', $this->postMeta[20]['location_name']);
        $this->assertSame('245 Maple Street', $this->postMeta[20]['location_address']);
        $this->assertSame('Side door', $this->postMeta[20]['location_details']);
    }

    public function testIsEventCurrent(): void {
        $this->addEvent(1, ['event_start_date' => '2000-01-01', 'event_end_date' => '2000-01-01']);
        $this->addEvent(2, ['event_start_date' => '2999-01-01']);
        $this->addEvent(3, ['event_start_date' => '2000-01-01', 'recurring_pattern' => ['type' => 'weekly']]);
        $this->addEvent(4, ['event_start_date' => '2000-01-01', 'recurring_pattern' => ['type' => 'weekly', 'endDate' => '2001-01-01']]);

        $this->assertFalse(Locations::is_event_current(1));
        $this->assertTrue(Locations::is_event_current(2));
        $this->assertTrue(Locations::is_event_current(3));
        $this->assertFalse(Locations::is_event_current(4));
    }

    private function seedLinkedEvents(): void {
        $this->addLocation(10, 'Grace Church', '1 New Street', 'New details');
        $this->addEvent(20, ['_mayo_location_id' => 10, 'event_start_date' => '2000-01-01', 'location_name' => 'Old']);
        $this->addEvent(21, ['_mayo_location_id' => 10, 'event_start_date' => '2999-01-01', 'location_name' => 'Old']);
        $this->addEvent(22, ['_mayo_location_id' => 99, 'event_start_date' => '2999-01-01', 'location_name' => 'Other']);
    }

    public function testSyncUpcomingSkipsPastEvents(): void {
        $this->seedLinkedEvents();

        $this->assertSame(1, Locations::sync_to_events(10, 'upcoming'));

        $this->assertSame('Old', $this->postMeta[20]['location_name']);
        $this->assertSame('Grace Church', $this->postMeta[21]['location_name']);
        $this->assertSame('1 New Street', $this->postMeta[21]['location_address']);
        $this->assertSame('Other', $this->postMeta[22]['location_name']);
    }

    public function testSyncAllIncludesPastEvents(): void {
        $this->seedLinkedEvents();

        $this->assertSame(2, Locations::sync_to_events(10, 'all'));

        $this->assertSame('Grace Church', $this->postMeta[20]['location_name']);
        $this->assertSame('Grace Church', $this->postMeta[21]['location_name']);
        $this->assertSame('Other', $this->postMeta[22]['location_name']);
    }

    public function testSyncNoneChangesNothing(): void {
        $this->seedLinkedEvents();

        $this->assertSame(0, Locations::sync_to_events(10, 'none'));
        $this->assertSame('Old', $this->postMeta[21]['location_name']);
    }

    public function testDeleteKeepsCopiedTextAndDropsLink(): void {
        $this->seedLinkedEvents();
        $this->postMeta[21]['location_address'] = 'Copied address';

        Locations::handle_location_deleted(10);

        $this->assertArrayNotHasKey('_mayo_location_id', $this->postMeta[20]);
        $this->assertArrayNotHasKey('_mayo_location_id', $this->postMeta[21]);
        $this->assertSame('Copied address', $this->postMeta[21]['location_address']);
        $this->assertSame(99, $this->postMeta[22]['_mayo_location_id']);
    }

    public function testDeleteIgnoresOtherPostTypes(): void {
        $this->seedLinkedEvents();

        Locations::handle_location_deleted(22);

        $this->assertSame(10, $this->postMeta[21]['_mayo_location_id']);
    }

    public function testFindOrCreateCreatesALocation(): void {
        Functions\when('wp_insert_post')->alias(function ($args) {
            $this->assertSame('mayo_location', $args['post_type']);
            $this->assertSame('publish', $args['post_status']);
            $this->posts[50] = ['type' => 'mayo_location', 'title' => $args['post_title'], 'status' => 'publish'];
            return 50;
        });

        $result = Locations::find_or_create('Grace Church', '245 Maple Street', 'Side door');

        $this->assertSame([50, 'new'], $result);
        $this->assertSame('245 Maple Street', $this->postMeta[50]['_mayo_location_address']);
        $this->assertSame('Side door', $this->postMeta[50]['_mayo_location_details']);
    }

    public function testFindOrCreateReusesAnAddressOrAnAddresslessName(): void {
        $this->addLocation(10, 'Grace Church', '245 maple street');
        $this->addLocation(11, "St. Mary's Hall", '');
        Functions\expect('wp_insert_post')->never();

        $this->assertSame([10, 'existing'], Locations::find_or_create('Other name', '245 Maple Street', ''));
        $this->assertSame([11, 'existing'], Locations::find_or_create("st. mary's hall", '', ''));
    }

    public function testFindOrCreateRejectsEmptyVenue(): void {
        $this->assertInstanceOf(\WP_Error::class, Locations::find_or_create(' ', '', 'details only'));
    }

    public function testNamesAreCopiedAsTypedNotAsEntities(): void {
        $this->addLocation(10, "St. Mary's Church -- Hall", '1 Main St');
        $this->addLocation(11, 'A &amp; B Center', '2 Main St');
        $this->addEvent(20, []);

        Locations::copy_to_event(20, 10);

        $this->assertSame("St. Mary's Church -- Hall", $this->postMeta[20]['location_name']);
        $this->assertSame('A & B Center', Locations::to_array(11)['name']);
    }

    public function testSyncSkipsEventsTheUserCannotEdit(): void {
        $this->seedLinkedEvents();
        Functions\when('current_user_can')->alias(function ($cap, $id = 0) {
            return $id !== 20;
        });

        $this->assertSame(1, Locations::sync_to_events(10, 'all'));
        $this->assertSame('Old', $this->postMeta[20]['location_name']);
        $this->assertSame('Grace Church', $this->postMeta[21]['location_name']);
    }

    public function testLinkIsHiddenFromUsersWhoCannotEditPosts(): void {
        $this->assertSame(10, Locations::prepare_link_meta('10'));

        Functions\when('current_user_can')->justReturn(false);

        $this->assertSame(0, Locations::prepare_link_meta('10'));
    }

    public function testEditorDataIsOnlyPrintedForEditorsOnEventScreens(): void {
        $printed = [];
        Functions\when('wp_localize_script')->alias(function ($handle, $name, $data) use (&$printed) {
            $printed[] = $data;
        });
        Functions\when('admin_url')->returnArg();
        Functions\when('wp_create_nonce')->justReturn('n');
        Functions\when('get_current_screen')->justReturn((object) ['post_type' => 'mayo_event']);
        $this->addLocation(10, 'Grace Church', '245 Maple Street');

        Functions\when('current_user_can')->justReturn(false);
        Locations::localize_editor_data();
        $this->assertSame([], $printed);

        Functions\when('current_user_can')->justReturn(true);
        Locations::localize_editor_data();
        $this->assertSame('Grace Church', $printed[0]['locations'][0]['name']);

        Functions\when('get_current_screen')->justReturn((object) ['post_type' => 'post']);
        Locations::localize_editor_data();
        $this->assertCount(1, $printed);
    }

    protected function tearDown(): void {
        $_POST = [];
        parent::tearDown();
    }

    private function postLocationEdit(string $scope, string $address, string $before): void {
        $_POST = [
            'mayo_location_nonce' => 'n',
            'mayo_location_address' => $address,
            'mayo_location_details' => '',
            'mayo_location_scope' => $scope,
            'mayo_location_hash' => $before,
        ];
        Functions\when('wp_verify_nonce')->justReturn(1);
        Functions\when('wp_is_post_revision')->justReturn(false);
        Functions\when('sanitize_key')->alias(fn($k) => strtolower(preg_replace('/[^a-z0-9_\-]/i', '', $k)));
    }

    public function testEditingLocationSyncsChosenScope(): void {
        $this->seedLinkedEvents();
        $this->postLocationEdit('all', '1 New Street', 'stale-hash');

        Locations::save_location(10);

        $this->assertSame('1 New Street', $this->postMeta[10]['_mayo_location_address']);
        $this->assertSame('Grace Church', $this->postMeta[20]['location_name']);
    }

    public function testEditingLocationWithNoneLeavesEventsAlone(): void {
        $this->seedLinkedEvents();
        $this->postLocationEdit('none', '1 New Street', 'stale-hash');

        Locations::save_location(10);

        $this->assertSame('Old', $this->postMeta[21]['location_name']);
    }

    public function testSavingUnchangedLocationWithNoChoiceDoesNotOverwriteEvents(): void {
        $this->seedLinkedEvents();
        $hash = md5(json_encode(['Grace Church', '1 New Street', '']));
        $this->postLocationEdit('', '1 New Street', $hash);

        Locations::save_location(10);

        $this->assertSame('Old', $this->postMeta[21]['location_name']);
    }

    public function testChoosingAScopeUpdatesEventsEvenWithoutAChange(): void {
        $this->seedLinkedEvents();
        $hash = md5(json_encode(['Grace Church', '1 New Street', '']));
        $this->postLocationEdit('all', '1 New Street', $hash);

        Locations::save_location(10);

        $this->assertSame('Grace Church', $this->postMeta[21]['location_name']);
    }

    public function testChangedLocationWithNoChoiceUpdatesUpcomingEventsOnly(): void {
        $this->seedLinkedEvents();
        $this->postLocationEdit('', '1 New Street', 'stale-hash');

        Locations::save_location(10);

        $this->assertSame('Grace Church', $this->postMeta[21]['location_name']);
        $this->assertSame('Old', $this->postMeta[20]['location_name']);
    }

    public function testUnchangedLocationWithApostropheAndLineBreaksDoesNotSync(): void {
        $this->seedLinkedEvents();
        $this->posts[10]['title'] = "St. Mary's";
        $this->postLocationEdit('', "1 New Street\r\nSuite 2", md5(json_encode(["St. Mary's", "1 New Street\nSuite 2", ''])));

        Locations::save_location(10);

        $this->assertSame('Old', $this->postMeta[21]['location_name']);
    }

    public function testQuickEditIsRemovedForLocationsOnly(): void {
        $actions = ['edit' => 'e', 'inline hide-if-no-js' => 'q'];
        $location = new \WP_Post((object) ['post_type' => 'mayo_location']);
        $event = new \WP_Post((object) ['post_type' => 'mayo_event']);

        $this->assertSame(['edit' => 'e'], Locations::remove_quick_edit($actions, $location));
        $this->assertSame($actions, Locations::remove_quick_edit($actions, $event));
    }

    public function testDeleteAlsoUnlinksTrashedEvents(): void {
        $this->addLocation(10, 'Grace Church', '1 Main Street');
        $this->addEvent(20, ['_mayo_location_id' => 10]);
        $this->posts[20]['status'] = 'trash';

        Locations::handle_location_deleted(10);

        $this->assertArrayNotHasKey('_mayo_location_id', $this->postMeta[20]);
    }

    public function testCopyKeepsBackslashes(): void {
        $this->addLocation(10, 'Grace Church', '1 Main Street', 'Door A\\B');
        $this->addEvent(20, []);
        Functions\when('wp_slash')->alias('addslashes');
        Functions\when('update_post_meta')->alias(function ($id, $key, $value) {
            $this->postMeta[$id][$key] = stripslashes($value);
            return true;
        });

        Locations::copy_to_event(20, 10);

        $this->assertSame('Door A\\B', $this->postMeta[20]['location_details']);
    }

    public function testMultiLineSavedAddressMatchesTheEventsSingleLine(): void {
        $this->addLocation(10, 'Grace Church', "1 Main Street\r\nSpringfield");

        $this->assertSame(10, Locations::find_by_address('1 Main Street Springfield'));
    }

    /**
     * Run the "Save as location" handler. wp_send_json_*() ends the request, so the mocks throw.
     *
     * @return array{ok:bool,data:array,status:int|null}
     */
    private function saveAsLocation(string $post_type, array $denied = []): array {
        $this->addEvent(20, []);
        $this->posts[20]['type'] = $post_type;
        $_POST = ['event' => '20', 'name' => 'Grace Church', 'address' => '1 Main Street', 'details' => ''];
        Functions\when('check_ajax_referer')->justReturn(1);
        Functions\when('current_user_can')->alias(function ($cap) use ($denied) {
            return !in_array($cap, $denied, true);
        });
        $response = null;
        Functions\when('wp_send_json_error')->alias(function ($data, $status = null) use (&$response) {
            $response = ['ok' => false, 'data' => $data, 'status' => $status];
            throw new \RuntimeException('sent');
        });
        Functions\when('wp_send_json_success')->alias(function ($data) use (&$response) {
            $response = ['ok' => true, 'data' => $data, 'status' => null];
        });
        Functions\when('wp_insert_post')->alias(function ($post) {
            $this->posts[30] = ['type' => $post['post_type'], 'title' => $post['post_title'], 'status' => $post['post_status']];
            return 30;
        });
        try {
            Locations::handle_save_as_location();
        } catch (\RuntimeException $sent) {
            // The refusal ended the request.
        }
        $_POST = [];
        return $response;
    }

    public function testSaveAsLocationRefusesOtherPostTypes(): void {
        $response = $this->saveAsLocation('post');

        $this->assertSame(403, $response['status']);
        $this->assertArrayNotHasKey(30, $this->posts);
    }

    public function testSaveAsLocationRefusesWithoutEditPost(): void {
        $response = $this->saveAsLocation('mayo_event', ['edit_post']);

        $this->assertSame(403, $response['status']);
        $this->assertArrayNotHasKey(30, $this->posts);
    }

    public function testSaveAsLocationRefusesWithoutEditPosts(): void {
        $response = $this->saveAsLocation('mayo_event', ['edit_posts']);

        $this->assertSame(403, $response['status']);
        $this->assertArrayNotHasKey(30, $this->posts);
    }

    public function testSaveAsLocationReturnsTheNewLocation(): void {
        $response = $this->saveAsLocation('mayo_event');

        $this->assertTrue($response['ok']);
        $this->assertFalse($response['data']['existing']);
        $this->assertSame(
            ['id' => 30, 'name' => 'Grace Church', 'address' => '1 Main Street', 'details' => ''],
            $response['data']['location']
        );
    }

    public function testSaveLocationRequiresNonce(): void {
        $this->seedLinkedEvents();
        $this->postLocationEdit('all', '1 New Street', 'stale-hash');
        Functions\when('wp_verify_nonce')->justReturn(false);

        Locations::save_location(10);

        $this->assertSame('Old', $this->postMeta[21]['location_name']);
    }
}
