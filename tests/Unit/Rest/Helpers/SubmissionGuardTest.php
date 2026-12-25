<?php

namespace BmltEnabled\Mayo\Tests\Unit\Rest\Helpers;

use BmltEnabled\Mayo\Tests\Unit\TestCase;
use BmltEnabled\Mayo\Rest\Helpers\SubmissionGuard;
use BmltEnabled\Mayo\Rest\EventsController;
use BmltEnabled\Mayo\Rest\AnnouncementsController;
use Brain\Monkey\Functions;

/**
 * Anti-bot checks on the public submit routes (#364).
 */
class SubmissionGuardTest extends TestCase {

    /** @var array<string, mixed> */
    private $transients = [];

    /** @var array<string, mixed> Filter overrides keyed by hook name */
    private $filters = [];

    protected function setUp(): void {
        parent::setUp();
        $this->transients = [];
        $this->filters = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

        Functions\when('wp_salt')->justReturn('test-salt-for-mayo');
        Functions\when('get_transient')->alias(function ($key) {
            return array_key_exists($key, $this->transients) ? $this->transients[$key] : false;
        });
        Functions\when('set_transient')->alias(function ($key, $value, $expiration = 0) {
            $this->transients[$key] = $value;
            return true;
        });
        Functions\when('apply_filters')->alias(function ($tag, $value) {
            return array_key_exists($tag, $this->filters) ? $this->filters[$tag] : $value;
        });
    }

    protected function tearDown(): void {
        unset($_SERVER['REMOTE_ADDR']);
        parent::tearDown();
    }

    /**
     * A token issued long enough ago to pass the minimum fill time.
     */
    private function agedToken(int $secondsAgo = 30): string {
        return SubmissionGuard::issue_token(time() - $secondsAgo);
    }

    private function submitRequest(array $params, string $route = '/event-manager/v1/submit-announcement'): \WP_REST_Request {
        return $this->createRestRequest('POST', $route, $params);
    }

    private function assertRejected($result, string $code, int $status = 400): void {
        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame($code, $result->get_error_code());
        $this->assertSame($status, $result->get_error_data()['status']);
    }

    /**
     * Capture the permission_callback a controller registers for a route.
     */
    private function permissionCallbackFor(callable $register, string $route): callable {
        $callbacks = [];
        Functions\when('register_rest_route')->alias(function ($namespace, $path, $args) use (&$callbacks) {
            $callbacks[$path] = $args['permission_callback'];
            return true;
        });
        $register();
        $this->assertArrayHasKey($route, $callbacks);
        return $callbacks[$route];
    }

    public function testValidSubmissionIsAccepted(): void {
        $request = $this->submitRequest([
            'title' => 'Real announcement',
            SubmissionGuard::TOKEN_FIELD => $this->agedToken(),
            SubmissionGuard::HONEYPOT_FIELD => '',
        ]);

        $this->assertTrue(SubmissionGuard::check($request, 'announcement'));
    }

    /**
     * The scanner from the ticket: form fields only, no token.
     */
    public function testRequestWithoutTokenIsRejected(): void {
        $request = $this->submitRequest(['title' => 'R98PROBE-9', 'description' => 'r99']);

        $this->assertRejected(SubmissionGuard::check($request, 'announcement'), 'mayo_form_token_missing');
    }

    public function testMalformedTokenIsRejected(): void {
        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => 'not-a-token']);

        $this->assertRejected(SubmissionGuard::check($request, 'announcement'), 'mayo_form_token_missing');
    }

    public function testForgedTokenIsRejected(): void {
        $issued = time() - 30;
        $forged = $issued . '.abcdef.' . hash_hmac('sha256', 'mayo-form|' . $issued . '|abcdef', 'wrong-salt');
        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => $forged]);

        $this->assertRejected(SubmissionGuard::check($request, 'announcement'), 'mayo_form_token_invalid');
    }

    public function testTamperedTimestampIsRejected(): void {
        $parts = explode('.', SubmissionGuard::issue_token());
        $parts[0] = (string) (time() - 30);
        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => implode('.', $parts)]);

        $this->assertRejected(SubmissionGuard::check($request, 'announcement'), 'mayo_form_token_invalid');
    }

    public function testFilledHoneypotIsRejected(): void {
        $request = $this->submitRequest([
            SubmissionGuard::TOKEN_FIELD => $this->agedToken(),
            SubmissionGuard::HONEYPOT_FIELD => 'http://spam.example',
        ]);

        $this->assertRejected(SubmissionGuard::check($request, 'event'), 'mayo_submission_rejected');
    }

    public function testSubmittingTooSoonAfterLoadIsRejected(): void {
        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => SubmissionGuard::issue_token()]);

        $this->assertRejected(SubmissionGuard::check($request, 'event'), 'mayo_form_too_fast');
    }

    public function testExpiredTokenIsRejected(): void {
        $request = $this->submitRequest([
            SubmissionGuard::TOKEN_FIELD => $this->agedToken(SubmissionGuard::DEFAULT_TOKEN_TTL + 60),
        ]);

        $this->assertRejected(SubmissionGuard::check($request, 'event'), 'mayo_form_token_expired');
    }

    public function testTokenCannotBeReplayed(): void {
        $token = $this->agedToken();

        $this->assertTrue(SubmissionGuard::check($this->submitRequest([SubmissionGuard::TOKEN_FIELD => $token]), 'event'));
        $this->assertRejected(
            SubmissionGuard::check($this->submitRequest([SubmissionGuard::TOKEN_FIELD => $token]), 'event'),
            'mayo_form_token_used'
        );
        $this->assertRejected(
            SubmissionGuard::check($this->submitRequest([SubmissionGuard::TOKEN_FIELD => '0' . $token]), 'event'),
            'mayo_form_token_missing'
        );
    }

    public function testRateLimitRejectsSubmissionsOverTheLimitPerIp(): void {
        $this->filters['mayo_submission_rate_limit'] = 2;

        for ($i = 0; $i < 2; $i++) {
            $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => $this->agedToken()]);
            $this->assertTrue(SubmissionGuard::check($request, 'announcement'));
        }

        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => $this->agedToken()]);
        $this->assertRejected(SubmissionGuard::check($request, 'announcement'), 'mayo_rate_limited', 429);

        // A different IP is unaffected.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.20';
        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => $this->agedToken()]);
        $this->assertTrue(SubmissionGuard::check($request, 'announcement'));
    }

    public function testRateLimitWindowResets(): void {
        $this->filters['mayo_submission_rate_limit'] = 1;
        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => $this->agedToken()]);
        $this->assertTrue(SubmissionGuard::check($request, 'announcement'));

        // Move the stored window start back past the window.
        foreach ($this->transients as $key => $value) {
            if (strpos($key, 'mayo_rl_') === 0) {
                $this->transients[$key]['start'] = time() - SubmissionGuard::DEFAULT_RATE_WINDOW - 1;
            }
        }

        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => $this->agedToken()]);
        $this->assertTrue(SubmissionGuard::check($request, 'announcement'));
    }

    public function testRejectedSubmissionDoesNotConsumeRateLimit(): void {
        $this->filters['mayo_submission_rate_limit'] = 1;

        // Bot requests without a token don't count against the IP.
        SubmissionGuard::check($this->submitRequest(['title' => 'spam']), 'announcement');
        SubmissionGuard::check($this->submitRequest(['title' => 'spam']), 'announcement');

        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => $this->agedToken()]);
        $this->assertTrue(SubmissionGuard::check($request, 'announcement'));
    }

    public function testCustomValidationFilterCanRejectSubmission(): void {
        $this->filters['mayo_validate_submission'] = new \WP_Error('captcha_failed', 'Captcha failed', ['status' => 400]);
        $request = $this->submitRequest([SubmissionGuard::TOKEN_FIELD => $this->agedToken()]);

        $this->assertRejected(SubmissionGuard::check($request, 'event'), 'captcha_failed');
    }

    public function testEditorsBypassTheGuard(): void {
        $this->loginAsEditor();
        $request = $this->submitRequest(['title' => 'From an integration']);

        $this->assertTrue(SubmissionGuard::check($request, 'event'));
    }

    public function testGuardCanBeDisabledByFilter(): void {
        $this->filters['mayo_submission_guard_enabled'] = false;
        $request = $this->submitRequest(['title' => 'No token']);

        $this->assertTrue(SubmissionGuard::check($request, 'event'));
    }

    public function testFormTokenEndpointReturnsUncachedValidToken(): void {
        $response = SubmissionGuard::get_form_token();

        $this->assertInstanceOf(\WP_REST_Response::class, $response);
        $data = $response->get_data();
        $this->assertArrayHasKey('token', $data);
        $this->assertSame(SubmissionGuard::DEFAULT_MIN_FILL_SECONDS, $data['min_fill_seconds']);
        $this->assertStringContainsString('no-store', $response->get_headers()['Cache-Control']);

        // Fresh tokens are well-formed but must age before use.
        $this->assertSame('mayo_form_too_fast', SubmissionGuard::verify_token($data['token'])->get_error_code());
    }

    public function testRegisterRoutesAddsFormTokenRoute(): void {
        $routes = [];
        Functions\when('register_rest_route')->alias(function ($namespace, $path, $args) use (&$routes) {
            $routes[] = $namespace . $path;
            return true;
        });

        SubmissionGuard::register_routes();

        $this->assertContains('event-manager/v1/form-token', $routes);
    }

    /**
     * The registered submit-announcement route rejects a direct POST.
     */
    public function testSubmitAnnouncementRouteRejectsDirectPost(): void {
        $permission = $this->permissionCallbackFor([AnnouncementsController::class, 'register_routes'], '/submit-announcement');

        $bare = $this->submitRequest(['title' => 'R99PROBE-16', 'description' => 'r99']);
        $this->assertRejected($permission($bare), 'mayo_form_token_missing');

        $fromForm = $this->submitRequest(['title' => 'Real', SubmissionGuard::TOKEN_FIELD => $this->agedToken()]);
        $this->assertTrue($permission($fromForm));
    }

    /**
     * The registered submit-event route rejects a direct POST.
     */
    public function testSubmitEventRouteRejectsDirectPost(): void {
        $permission = $this->permissionCallbackFor([EventsController::class, 'register_routes'], '/submit-event');

        $bare = $this->submitRequest(['event_name' => 'Probe'], '/event-manager/v1/submit-event');
        $this->assertRejected($permission($bare), 'mayo_form_token_missing');

        $fromForm = $this->submitRequest(
            ['event_name' => 'Real', SubmissionGuard::TOKEN_FIELD => $this->agedToken()],
            '/event-manager/v1/submit-event'
        );
        $this->assertTrue($permission($fromForm));
    }
}
