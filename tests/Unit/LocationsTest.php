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
        Functions\when('get_the_title')->alias(function ($id) {
            return $this->posts[$id]['title'] ?? '';
        });
        Functions\when('delete_post_meta')->alias(function ($id, $key) {
            unset($this->postMeta[$id][$key]);
            return true;
        });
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

        foreach (['init', 'add_meta_boxes', 'save_post_mayo_location', 'save_post_mayo_event', 'before_delete_post', 'admin_post_mayo_save_location'] as $hook) {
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

    public function testAddressKeyNormalizesHouseNumberAndStreet(): void {
        $this->assertSame('245 maple', Locations::address_key('245 Maple Street #5, Manchester NH'));
        $this->assertSame('12 n main', Locations::address_key('12 North Main St'));
        $this->assertSame('12 n main', Locations::address_key('12 N. Main St.'));
        $this->assertSame('', Locations::address_key('Community Center'));
        $this->assertSame('', Locations::address_key(''));
    }

    public function testFindSuggestionsMatchesAddressKeyOrName(): void {
        $this->addLocation(10, 'Grace Church', '245 Maple Street, Manchester NH');
        $this->addLocation(11, 'Town Hall', '1 Elm Street');

        $byAddress = Locations::find_suggestions('Some Hall', '245 Maple St Rm 5');
        $this->assertSame([10], array_map(fn($l) => $l->ID, $byAddress));

        $byName = Locations::find_suggestions('town hall', 'unknown');
        $this->assertSame([11], array_map(fn($l) => $l->ID, $byName));

        $this->assertSame([], Locations::find_suggestions('Nowhere', '99 Oak Ave'));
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

    public function testSaveEventAsLocationCreatesAndLinks(): void {
        $this->addEvent(20, [
            'location_name' => 'Grace Church',
            'location_address' => '245 Maple Street',
            'location_details' => 'Side door',
        ]);
        Functions\when('wp_insert_post')->alias(function ($args) {
            $this->assertSame('mayo_location', $args['post_type']);
            $this->posts[50] = ['type' => 'mayo_location', 'title' => $args['post_title'], 'status' => 'publish'];
            return 50;
        });

        $result = Locations::save_event_as_location(20);

        $this->assertSame([50, 'new'], $result);
        $this->assertSame('245 Maple Street', $this->postMeta[50]['_mayo_location_address']);
        $this->assertSame('Side door', $this->postMeta[50]['_mayo_location_details']);
        $this->assertSame(50, $this->postMeta[20]['_mayo_location_id']);
    }

    public function testSaveEventAsLocationReusesExactAddressMatch(): void {
        $this->addLocation(10, 'Grace Church', '245 maple street');
        $this->addEvent(20, ['location_name' => 'Other name', 'location_address' => '245 Maple Street']);
        Functions\expect('wp_insert_post')->never();

        $result = Locations::save_event_as_location(20);

        $this->assertSame([10, 'existing'], $result);
        $this->assertSame(10, $this->postMeta[20]['_mayo_location_id']);
    }

    public function testSaveEventAsLocationRejectsEmptyVenue(): void {
        $this->addEvent(20, []);

        $this->assertInstanceOf(\WP_Error::class, Locations::save_event_as_location(20));
    }

    private function postPicker(int $locationId): void {
        $_POST = ['mayo_location_pick_nonce' => 'n', 'mayo_location_id' => (string) $locationId];
        Functions\when('wp_verify_nonce')->justReturn(1);
        Functions\when('wp_is_post_revision')->justReturn(false);
        Functions\when('current_user_can')->justReturn(true);
    }

    protected function tearDown(): void {
        $_POST = [];
        parent::tearDown();
    }

    public function testPickingALocationLinksAndCopies(): void {
        $this->addLocation(10, 'Grace Church', '245 Maple Street', 'Side door');
        $this->addEvent(20, []);
        $this->postPicker(10);

        Locations::save_event_location(20);

        $this->assertSame(10, $this->postMeta[20]['_mayo_location_id']);
        $this->assertSame('Grace Church', $this->postMeta[20]['location_name']);
    }

    public function testResavingSameLocationKeepsPerEventTweaks(): void {
        $this->addLocation(10, 'Grace Church', '245 Maple Street');
        $this->addEvent(20, ['_mayo_location_id' => 10, 'location_details' => 'Tweaked for this event']);
        $this->postPicker(10);

        Locations::save_event_location(20);

        $this->assertSame('Tweaked for this event', $this->postMeta[20]['location_details']);
    }

    public function testClearingThePickerDropsTheLinkButKeepsText(): void {
        $this->addEvent(20, ['_mayo_location_id' => 10, 'location_name' => 'Grace Church']);
        $this->postPicker(0);

        Locations::save_event_location(20);

        $this->assertArrayNotHasKey('_mayo_location_id', $this->postMeta[20]);
        $this->assertSame('Grace Church', $this->postMeta[20]['location_name']);
    }

    public function testPickerIgnoresInvalidLocationId(): void {
        $this->addEvent(20, []);
        $this->addEvent(21, []);
        $this->postPicker(21); // an event, not a location

        Locations::save_event_location(20);

        $this->assertArrayNotHasKey('_mayo_location_id', $this->postMeta[20]);
    }

    public function testPickerRequiresValidNonce(): void {
        $this->addLocation(10, 'Grace Church', '245 Maple Street');
        $this->addEvent(20, []);
        $this->postPicker(10);
        Functions\when('wp_verify_nonce')->justReturn(false);

        Locations::save_event_location(20);

        $this->assertArrayNotHasKey('_mayo_location_id', $this->postMeta[20]);
    }

    public function testPickerRequiresEditCapability(): void {
        $this->addLocation(10, 'Grace Church', '245 Maple Street');
        $this->addEvent(20, []);
        $this->postPicker(10);
        Functions\when('current_user_can')->justReturn(false);

        Locations::save_event_location(20);

        $this->assertArrayNotHasKey('_mayo_location_id', $this->postMeta[20]);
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
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('wp_json_encode')->alias(fn($v) => json_encode($v));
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

    public function testSavingUnchangedLocationDoesNotOverwriteEvents(): void {
        $this->seedLinkedEvents();
        $hash = md5(json_encode(['Grace Church', '1 New Street', '']));
        $this->postLocationEdit('all', '1 New Street', $hash);

        Locations::save_location(10);

        $this->assertSame('Old', $this->postMeta[21]['location_name']);
    }

    public function testSaveLocationRequiresNonce(): void {
        $this->seedLinkedEvents();
        $this->postLocationEdit('all', '1 New Street', 'stale-hash');
        Functions\when('wp_verify_nonce')->justReturn(false);

        Locations::save_location(10);

        $this->assertSame('Old', $this->postMeta[21]['location_name']);
    }
}
