<?php

namespace Tests\Feature\Calendar;

use App\Exceptions\CalendarReauthRequired;
use App\Jobs\PullCalendarEventsJob;
use App\Models\CalendarSyncStatus;
use App\Models\Event;
use App\Models\ImmigrationCase;
use App\Models\OauthToken;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Calendar\CalendarSyncService;
use App\Services\Calendar\LegacyCalendarCleanup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Spec 76 F0 — containment of the Microsoft calendar sync (H1, H2, H3, M1, M2,
 * M10, M13, N4, N12, B1, B6; SEC-1, SEC-2, SEC-11…SEC-15, SEC-40; E5).
 */
class CalendarSyncContainmentTest extends TestCase
{
    use RefreshDatabase;

    private const DIRECTORY = '5dcfcd60-c5f5-446f-9df2-078baa854656';
    private const CLIENT_ID = 'system-client-id';
    private const TOKEN_URL = 'https://login.microsoftonline.com/' . self::DIRECTORY . '/oauth2/v2.0/token';
    private const GRAPH = 'https://graph.microsoft.com/v1.0/me/events*';

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        config([
            'services.microsoft.client_id'     => self::CLIENT_ID,
            'services.microsoft.client_secret' => 'system-secret',
            'services.microsoft.tenant'        => self::DIRECTORY,
        ]);

        Http::preventStrayRequests();

        $this->tenant = Tenant::factory()->create(['is_active' => true]);
        $this->user = $this->makeUser();
    }

    // ==================== Helpers ====================

    private function makeUser(?Tenant $tenant = null, bool $active = true): User
    {
        $user = User::factory()->create(['tenant_id' => ($tenant ?? $this->tenant)->id, 'is_active' => $active]);
        $user->assignRole('consultor');

        return $user->fresh();
    }

    private function jwt(array $claims): string
    {
        $b64 = fn (array $a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');

        return $b64(['alg' => 'none']) . '.' . $b64($claims) . '.sig';
    }

    private function systemJwt(): string
    {
        return $this->jwt(['appid' => self::CLIENT_ID, 'tid' => self::DIRECTORY]);
    }

    private function connect(User $user, array $tokenOverrides = [], string $status = 'active'): OauthToken
    {
        CalendarSyncStatus::create([
            'tenant_id' => $user->tenant_id,
            'user_id'   => $user->id,
            'provider'  => 'microsoft',
            'status'    => $status,
        ]);

        return OauthToken::create(array_merge([
            'tenant_id'     => $user->tenant_id,
            'user_id'       => $user->id,
            'provider'      => 'microsoft',
            'purpose'       => 'calendar',
            'access_token'  => $this->systemJwt(),
            'refresh_token' => 'refresh-secret-value',
            'expires_at'    => now()->addHour(),
        ], $tokenOverrides));
    }

    private function syncStatusOf(User $user): ?CalendarSyncStatus
    {
        return CalendarSyncStatus::withoutGlobalScopes()->where('user_id', $user->id)->where('provider', 'microsoft')->first();
    }

    private function fakeGraphEmpty(): void
    {
        Http::fake([self::GRAPH => Http::response(['value' => []])]);
    }

    // ==================== H1 / SEC-1 / SEC-2: delegated only, system app, fixed directory ====================

    public function test_redirect_always_returns_delegated_url_for_the_configured_directory(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/calendar-oauth/microsoft/redirect')
            ->assertOk()
            ->assertJsonMissingPath('auto_connected');

        $url = $response->json('url');
        $this->assertStringStartsWith('https://login.microsoftonline.com/' . self::DIRECTORY . '/oauth2/v2.0/authorize?', $url);
        $this->assertStringContainsString('client_id=' . self::CLIENT_ID, $url);
        $this->assertStringNotContainsString('/common/', $url);
        Http::assertNothingSent(); // no client_credentials token request (application mode removed)
        $this->assertNull($this->syncStatusOf($this->user), 'redirect must not create a connection');
    }

    public function test_firm_own_microsoft_app_is_ignored_for_calendar(): void
    {
        $this->tenant->update(['ms_client_id' => 'firm-client-id', 'ms_client_secret' => 'firm-secret', 'ms_directory_id' => 'firm-directory']);

        $url = $this->actingAs($this->user->fresh(), 'sanctum')
            ->getJson('/api/calendar-oauth/microsoft/redirect')
            ->assertOk()
            ->json('url');

        $this->assertStringContainsString('client_id=' . self::CLIENT_ID, $url);
        $this->assertStringNotContainsString('firm-client-id', $url);
        $this->assertStringNotContainsString('firm-directory', $url);
    }

    public function test_multi_tenant_directory_alias_is_not_accepted(): void
    {
        config(['services.microsoft.tenant' => 'common']);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/calendar-oauth/microsoft/redirect')
            ->assertStatus(422)
            ->assertJsonPath('error', 'not_configured');

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/calendar-oauth/status')
            ->assertJsonPath('microsoft.credentials_configured', false);
    }

    public function test_callback_exchanges_code_against_the_configured_directory(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => $this->systemJwt(), 'refresh_token' => 'r1', 'expires_in' => 3600, 'scope' => 'Calendars.ReadWrite']),
            self::GRAPH     => Http::response(['value' => []]),
        ]);
        Cache::put('calendar_oauth_state:abc', $this->user->id, now()->addMinutes(10));

        $this->get('/api/calendar-oauth/microsoft/callback?code=the-code&state=abc')
            ->assertRedirectContains('calendar_connected=microsoft');

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::TOKEN_URL
            && $r['client_id'] === self::CLIENT_ID
            && $r['grant_type'] === 'authorization_code');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/common/'));
        $this->assertSame('active', $this->syncStatusOf($this->user)->status);
    }

    // ==================== H2: no auto-provisioning ====================

    public function test_on_demand_pull_never_creates_a_connection(): void
    {
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/calendar-oauth/pull')
            ->assertOk()
            ->assertJsonPath('reason', 'no_connection');

        $this->assertNull($this->syncStatusOf($this->user));
        Http::assertNothingSent();
    }

    public function test_scheduled_job_does_not_provision_users_of_tenants_with_microsoft_storage(): void
    {
        OauthToken::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'provider' => 'microsoft',
            'purpose' => 'storage', 'access_token' => 'storage-token', 'expires_at' => now()->addHour(),
        ]);

        (new PullCalendarEventsJob)->handle(app(CalendarSyncService::class));

        $this->assertSame(0, CalendarSyncStatus::withoutGlobalScopes()->count());
        Http::assertNothingSent();
    }

    // ==================== M10: "connected" requires a token ====================

    public function test_status_row_without_token_is_not_connected(): void
    {
        CalendarSyncStatus::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'provider' => 'microsoft', 'status' => 'active']);

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/calendar-oauth/status')
            ->assertOk()
            ->assertJsonPath('microsoft.connected', false)
            ->assertJsonPath('microsoft.sync_status', 'active');
    }

    public function test_status_exposes_no_tokens_and_tokens_are_encrypted_at_rest(): void
    {
        $this->connect($this->user);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/calendar-oauth/status')
            ->assertOk()
            ->assertJsonPath('microsoft.connected', true);

        $this->assertStringNotContainsString('refresh-secret-value', $response->getContent());
        $this->assertStringNotContainsString($this->systemJwt(), $response->getContent());
        $raw = DB::table('oauth_tokens')->where('user_id', $this->user->id)->first();
        $this->assertNotSame('refresh-secret-value', $raw->refresh_token);
        $this->assertStringNotContainsString('refresh-secret-value', $raw->refresh_token);
    }

    // ==================== H3 / SEC-14 / D7: disconnect really stops sync ====================

    public function test_disconnect_deletes_token_pauses_and_detaches_events(): void
    {
        $this->connect($this->user);
        $event = Event::factory()->create([
            'tenant_id' => $this->tenant->id, 'created_by' => $this->user->id, 'sync_source' => 'outlook',
            'external_id' => 'ext-1', 'synced_by_user_id' => $this->user->id,
        ]);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/calendar-oauth/microsoft/disconnect')
            ->assertOk();

        $this->assertSame(0, OauthToken::where('user_id', $this->user->id)->where('purpose', 'calendar')->count());
        $this->assertSame('paused', $this->syncStatusOf($this->user)->status);
        $this->assertNotNull($event->fresh()->sync_detached_at);
        $this->assertNull($event->fresh()->deleted_at, 'events are kept (D7)');
    }

    public function test_after_disconnect_there_is_no_push_nor_pull(): void
    {
        $this->connect($this->user);
        $this->actingAs($this->user, 'sanctum')->postJson('/api/calendar-oauth/microsoft/disconnect')->assertOk();

        $service = app(CalendarSyncService::class);
        $event = Event::factory()->create(['tenant_id' => $this->tenant->id, 'created_by' => $this->user->id]);

        $service->pushEvent($event, $this->user);
        $service->deleteExternalEvent('ext-1', $this->user);
        $service->pullEvents($this->user, 'microsoft');
        $this->actingAs($this->user, 'sanctum')->postJson('/api/calendar-oauth/pull')->assertJsonPath('reason', 'no_connection');

        Http::assertNothingSent();
    }

    public function test_disconnect_only_detaches_that_providers_events_and_not_trashed_ones(): void
    {
        $this->connect($this->user);
        $outlook = Event::factory()->create(['tenant_id' => $this->tenant->id, 'created_by' => $this->user->id,
            'sync_source' => 'outlook', 'external_id' => 'o-1', 'synced_by_user_id' => $this->user->id]);
        $google = Event::factory()->create(['tenant_id' => $this->tenant->id, 'created_by' => $this->user->id,
            'sync_source' => 'google', 'external_id' => 'g-1', 'synced_by_user_id' => $this->user->id]);
        $trashed = Event::factory()->create(['tenant_id' => $this->tenant->id, 'created_by' => $this->user->id,
            'sync_source' => 'outlook', 'external_id' => 'o-2', 'synced_by_user_id' => $this->user->id]);
        $trashed->deleteQuietly();

        $this->actingAs($this->user, 'sanctum')->postJson('/api/calendar-oauth/microsoft/disconnect')->assertOk();

        $this->assertNotNull($outlook->fresh()->sync_detached_at);
        $this->assertNull($google->fresh()->sync_detached_at);
        $this->assertNull(Event::withTrashed()->find($trashed->id)->sync_detached_at);
    }

    public function test_reconnecting_restarts_the_backfill_window(): void
    {
        $this->connect($this->user, status: 'paused');
        $this->syncStatusOf($this->user)->update(['last_pull_at' => now()->subMonth()]);
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => $this->systemJwt(), 'refresh_token' => 'r1', 'expires_in' => 3600]),
            self::GRAPH     => Http::response(['value' => []]),
        ]);
        Cache::put('calendar_oauth_state:re', $this->user->id, now()->addMinutes(10));

        $this->get('/api/calendar-oauth/microsoft/callback?code=c&state=re')->assertRedirectContains('calendar_connected=microsoft');

        // Backfill window (tenant default 6 months), not the stale last_pull_at (1 month ago)
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'graph.microsoft.com')
            && str_contains(urldecode($r->url()), now()->subMonths(6)->format('Y-m-d')));
    }

    public function test_graph_401_moves_the_connection_to_reauth_required(): void
    {
        $this->connect($this->user);
        Http::fake([self::GRAPH => Http::response(['error' => ['code' => 'InvalidAuthenticationToken']], 401)]);

        try {
            app(CalendarSyncService::class)->pullEvents($this->user, 'microsoft');
        } catch (CalendarReauthRequired) {
        }

        $this->assertSame('reauth_required', $this->syncStatusOf($this->user)->status);
        $this->assertSame(0, $this->syncStatusOf($this->user)->error_count);
    }

    public function test_graph_429_is_reported_as_throttled(): void
    {
        $this->connect($this->user);
        Http::fake([self::GRAPH => Http::response([], 429)]);

        try {
            app(CalendarSyncService::class)->pullEvents($this->user, 'microsoft');
        } catch (\RuntimeException) {
        }

        $this->assertSame('throttled', $this->syncStatusOf($this->user)->last_error_code);
    }

    public function test_callback_errors_are_enumerated_codes_never_provider_text(): void
    {
        $this->get('/api/calendar-oauth/microsoft/callback?error=access_denied&error_description=AADSTS65004+trace+id+secret')
            ->assertRedirect(rtrim(config('app.url'), '/') . '/users/profile?calendar_error=oauth_denied');

        $this->get('/api/calendar-oauth/microsoft/callback?code=x&state=unknown')
            ->assertRedirect(rtrim(config('app.url'), '/') . '/users/profile?calendar_error=state_mismatch');
    }

    // ==================== D13 / SEC-40: inactive users and tenants ====================

    public function test_job_skips_inactive_users_and_inactive_tenants(): void
    {
        $inactiveUser = $this->makeUser(active: false);
        $inactiveTenant = Tenant::factory()->create(['is_active' => false]);
        $userOfInactiveTenant = $this->makeUser($inactiveTenant);

        $this->connect($this->user);
        $this->connect($inactiveUser);
        $this->connect($userOfInactiveTenant);
        $this->fakeGraphEmpty();

        (new PullCalendarEventsJob)->handle(app(CalendarSyncService::class));

        Http::assertSentCount(1);
        $this->assertNotNull($this->syncStatusOf($this->user)->last_pull_at);
        $this->assertNull($this->syncStatusOf($inactiveUser)->last_pull_at);
        $this->assertNull($this->syncStatusOf($userOfInactiveTenant)->last_pull_at);
    }

    // ==================== M13 / SEC-2 / SEC-12: refresh ====================

    public function test_refresh_uses_the_configured_directory_and_rotates_the_refresh_token(): void
    {
        $this->connect($this->user, ['expires_at' => now()->addMinute()]);
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'new-access', 'refresh_token' => 'rotated', 'expires_in' => 3600]),
            self::GRAPH     => Http::response(['value' => []]),
        ]);

        app(CalendarSyncService::class)->pullEvents($this->user, 'microsoft');

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::TOKEN_URL
            && $r['grant_type'] === 'refresh_token' && $r['client_id'] === self::CLIENT_ID);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/common/'));
        $token = OauthToken::where('user_id', $this->user->id)->where('purpose', 'calendar')->first();
        $this->assertSame('new-access', $token->access_token);
        $this->assertSame('rotated', $token->refresh_token);
    }

    public function test_two_users_of_the_same_tenant_refresh_independently(): void
    {
        $other = $this->makeUser();
        $this->connect($this->user, ['expires_at' => now()->addMinute()]);
        $this->connect($other, ['expires_at' => now()->addMinute()]);
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'a1', 'expires_in' => 3600])
                ->push(['access_token' => 'a2', 'expires_in' => 3600]),
            self::GRAPH => Http::response(['value' => []]),
        ]);

        $service = app(CalendarSyncService::class);
        $service->pullEvents($this->user, 'microsoft');
        $service->pullEvents($other, 'microsoft');

        $this->assertSame(['a1', 'a2'], OauthToken::where('purpose', 'calendar')->orderBy('user_id')->get()->pluck('access_token')->all());
        $this->assertSame('active', $this->syncStatusOf($this->user)->status);
        $this->assertSame('active', $this->syncStatusOf($other)->status);
    }

    // ==================== M1 / SEC-13 / SEC-15: errors are visible, never silent ====================

    public function test_revoked_refresh_token_marks_reauth_required_and_deletes_the_token(): void
    {
        $this->connect($this->user, ['expires_at' => now()->subMinute()]);
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant', 'error_description' => 'AADSTS70000 secret detail'], 400)]);
        Log::spy();

        try {
            app(CalendarSyncService::class)->pullEvents($this->user, 'microsoft');
            $this->fail('CalendarReauthRequired expected');
        } catch (CalendarReauthRequired $e) {
            $this->assertSame('invalid_grant', $e->reason);
        }

        $status = $this->syncStatusOf($this->user);
        $this->assertSame('reauth_required', $status->status);
        $this->assertSame('invalid_grant', $status->last_error_code);
        $this->assertSame(0, OauthToken::where('user_id', $this->user->id)->where('purpose', 'calendar')->count());

        // SEC-15: neither tokens nor provider descriptions reach the logs.
        Log::shouldNotHaveReceived('error', fn ($msg, $ctx = []) => str_contains(json_encode($ctx), 'refresh-secret-value')
            || str_contains(json_encode($ctx), 'secret detail'));
        Log::shouldNotHaveReceived('warning', fn ($msg, $ctx = []) => str_contains(json_encode($ctx), 'refresh-secret-value')
            || str_contains(json_encode($ctx), 'secret detail'));

        $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/calendar-oauth/status')
            ->assertJsonPath('microsoft.connected', false)
            ->assertJsonPath('microsoft.sync_status', 'reauth_required')
            ->assertJsonPath('microsoft.last_error_code', 'invalid_grant');
    }

    public function test_interaction_required_is_a_reauth_reason(): void
    {
        $this->connect($this->user, ['expires_at' => now()->subMinute()]);
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant', 'error_description' => 'AADSTS50076: MFA required. interaction_required'], 400)]);

        $this->expectException(CalendarReauthRequired::class);

        try {
            app(CalendarSyncService::class)->pullEvents($this->user, 'microsoft');
        } finally {
            $this->assertSame('interaction_required', $this->syncStatusOf($this->user)->last_error_code);
        }
    }

    public function test_transient_refresh_failure_counts_for_the_circuit_breaker_and_keeps_the_token(): void
    {
        $this->connect($this->user, ['expires_at' => now()->subMinute()]);
        Http::fake([self::TOKEN_URL => Http::response('Service Unavailable', 503)]);

        try {
            app(CalendarSyncService::class)->pullEvents($this->user, 'microsoft');
        } catch (\RuntimeException) {
        }

        $status = $this->syncStatusOf($this->user);
        $this->assertSame('active', $status->status);
        $this->assertSame(1, $status->error_count);
        $this->assertSame('sync_failed', $status->last_error_code);
        $this->assertNull($status->last_error);
        $this->assertSame(1, OauthToken::where('user_id', $this->user->id)->where('purpose', 'calendar')->count());
    }

    public function test_push_with_unusable_token_marks_reauth_without_throwing(): void
    {
        CalendarSyncStatus::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'provider' => 'microsoft', 'status' => 'active']);
        $event = Event::factory()->create(['tenant_id' => $this->tenant->id, 'created_by' => $this->user->id]);

        app(CalendarSyncService::class)->pushEvent($event, $this->user);

        $this->assertSame('reauth_required', $this->syncStatusOf($this->user)->status);
        $this->assertSame('no_token', $this->syncStatusOf($this->user)->last_error_code);
        Http::assertNothingSent();
    }

    public function test_retry_returns_codes_never_exception_messages(): void
    {
        $this->connect($this->user, status: 'error');
        Http::fake([self::GRAPH => Http::response(['error' => ['message' => 'internal graph detail']], 500)]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/calendar-oauth/microsoft/retry')
            ->assertStatus(502)
            ->assertJsonPath('error', 'sync_failed')
            ->assertJsonMissingPath('message');

        $this->assertStringNotContainsString('graph detail', $response->getContent());
    }

    public function test_retry_is_refused_when_reauth_is_required(): void
    {
        CalendarSyncStatus::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'provider' => 'microsoft', 'status' => 'reauth_required']);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/calendar-oauth/microsoft/retry')
            ->assertStatus(409)
            ->assertJsonPath('error', 'reauth_required');

        Http::assertNothingSent();
    }

    // ==================== Tenant isolation of the endpoints ====================

    public function test_status_and_disconnect_only_touch_the_current_users_connection(): void
    {
        $otherTenantUser = $this->makeUser(Tenant::factory()->create(['is_active' => true]));
        $this->connect($otherTenantUser);

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/calendar-oauth/microsoft/disconnect')
            ->assertNotFound();

        $this->assertSame('active', $this->syncStatusOf($otherTenantUser)->status);
        // withoutGlobalScopes: we are authenticated as a user of another tenant.
        $this->assertSame(1, OauthToken::withoutGlobalScopes()->where('user_id', $otherTenantUser->id)->count());
    }

    // ==================== Legacy cleanup (migration data) and E5 purge ====================

    public function test_cleanup_pauses_auto_provisioned_rows_and_keeps_consented_ones(): void
    {
        $consented = $this->makeUser();
        $this->connect($consented);
        CalendarSyncStatus::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'provider' => 'microsoft', 'status' => 'active']);

        $this->assertSame(1, app(LegacyCalendarCleanup::class)->pauseAutoProvisioned());
        $this->assertSame(0, app(LegacyCalendarCleanup::class)->pauseAutoProvisioned(), 'idempotent');

        $this->assertSame('paused', $this->syncStatusOf($this->user)->status);
        $this->assertSame(LegacyCalendarCleanup::AUTO_PROVISIONED, $this->syncStatusOf($this->user)->last_error_code);
        $this->assertSame('active', $this->syncStatusOf($consented)->status);
    }

    public function test_cleanup_invalidates_tokens_of_another_app_or_directory(): void
    {
        $firmApp = $this->makeUser();
        $otherDir = $this->makeUser();
        $opaque = $this->makeUser();
        $this->connect($this->user); // system app, right directory → kept
        $this->connect($firmApp, ['access_token' => $this->jwt(['appid' => 'firm-client-id', 'tid' => self::DIRECTORY])]);
        $this->connect($otherDir, ['access_token' => $this->jwt(['appid' => self::CLIENT_ID, 'tid' => 'other-directory'])]);
        $this->connect($opaque, ['access_token' => 'EwBwA8l6BAAU-opaque']);

        $this->assertSame(3, app(LegacyCalendarCleanup::class)->invalidateForeignTokens());

        $this->assertSame('active', $this->syncStatusOf($this->user)->status);
        foreach ([$firmApp, $otherDir, $opaque] as $user) {
            $this->assertSame('reauth_required', $this->syncStatusOf($user)->status);
            $this->assertSame('app_changed', $this->syncStatusOf($user)->last_error_code);
            $this->assertSame(0, OauthToken::where('user_id', $user->id)->where('purpose', 'calendar')->count());
        }
    }

    public function test_purge_command_dry_run_then_soft_deletes_unconsented_imports_keeping_case_linked(): void
    {
        CalendarSyncStatus::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'provider' => 'microsoft',
            'status' => 'paused', 'last_error_code' => LegacyCalendarCleanup::AUTO_PROVISIONED,
        ]);
        $case = ImmigrationCase::factory()->create(['tenant_id' => $this->tenant->id]);
        $imported = Event::factory()->count(2)->create([
            'tenant_id' => $this->tenant->id, 'created_by' => $this->user->id, 'sync_source' => 'outlook',
            'synced_by_user_id' => $this->user->id, 'case_id' => null,
        ]);
        $linked = Event::factory()->create([
            'tenant_id' => $this->tenant->id, 'created_by' => $this->user->id, 'sync_source' => 'outlook',
            'synced_by_user_id' => $this->user->id, 'case_id' => $case->id,
        ]);
        $local = Event::factory()->create(['tenant_id' => $this->tenant->id, 'created_by' => $this->user->id, 'sync_source' => 'local']);

        Artisan::call('calendar:purge-unconsented', ['--dry-run' => true]);
        $this->assertSame(4, Event::withoutGlobalScopes()->count(), 'dry run changes nothing');

        Artisan::call('calendar:purge-unconsented');

        foreach ($imported as $event) {
            $this->assertSoftDeleted('events', ['id' => $event->id]);
        }
        $this->assertNotSoftDeleted('events', ['id' => $linked->id]);
        $this->assertNotSoftDeleted('events', ['id' => $local->id]);
        Http::assertNothingSent(); // nothing pushed back to Outlook
    }

    public function test_purge_is_idempotent_and_ignores_already_trashed_events(): void
    {
        CalendarSyncStatus::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'provider' => 'microsoft',
            'status' => 'paused', 'last_error_code' => LegacyCalendarCleanup::AUTO_PROVISIONED,
        ]);
        Event::factory()->count(2)->create(['tenant_id' => $this->tenant->id, 'created_by' => $this->user->id,
            'sync_source' => 'outlook', 'synced_by_user_id' => $this->user->id]);

        $cleanup = app(LegacyCalendarCleanup::class);
        $this->assertSame(2, $cleanup->purgeUnconsentedEvents(false)['deleted']);
        $firstDeletedAt = Event::onlyTrashed()->pluck('deleted_at')->all();

        $this->travel(1)->days();
        $this->assertSame(0, $cleanup->purgeUnconsentedEvents(false)['deleted']);
        $this->assertSame(0, $cleanup->purgeUnconsentedEvents(true)['deleted']);
        $this->assertEquals($firstDeletedAt, Event::onlyTrashed()->pluck('deleted_at')->all(), 'trash clock not restarted');
    }

    // ==================== N12 / R-D19: queue drained from the scheduler ====================

    public function test_scheduler_runs_the_queue_worker_every_minute(): void
    {
        Artisan::call('schedule:list');

        $lines = array_values(array_filter(array_map('trim', explode("\n", Artisan::output()))));

        // Every minute, and the LAST entry (it must also drain what earlier entries dispatched).
        $this->assertMatchesRegularExpression('/^\*\s+\*\s+\*\s+\*\s+\*\s+php artisan queue:work --stop-when-empty --max-time=50/', end($lines));
    }
}
