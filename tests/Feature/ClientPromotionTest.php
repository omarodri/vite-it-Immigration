<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Companion;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Spec 74 — email and phone are optional for clients, so promoting a companion
 * no longer requires them; duplicates against existing clients still block.
 */
class ClientPromotionTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $admin;

    protected Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        $this->tenant = Tenant::factory()->create();
        $this->admin = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->admin->assignRole('admin');

        $this->client = Client::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    private function makeAdultCompanion(array $overrides = []): Companion
    {
        return Companion::factory()->create(array_merge([
            'tenant_id'          => $this->tenant->id,
            'client_id'          => $this->client->id,
            'first_name'         => 'Ana',
            'last_name'          => 'Lopez',
            'date_of_birth'      => now()->subYears(30)->toDateString(),
            'email'              => null,
            'phone'              => null,
            'phone_country_code' => '+1',
        ], $overrides));
    }

    private function promote(Companion $companion)
    {
        return $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/companions/{$companion->id}/promote-to-client", ['confirmed' => true]);
    }

    public function test_companion_without_phone_and_email_is_eligible(): void
    {
        $companion = $this->makeAdultCompanion();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/companions/{$companion->id}/promotion-eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.reasons', []);
    }

    public function test_promote_companion_without_phone_creates_client_with_null_phone_and_prefix(): void
    {
        $companion = $this->makeAdultCompanion(['email' => 'ana.lopez@example.com']);

        $response = $this->promote($companion)->assertStatus(201);

        $this->assertDatabaseHas('clients', [
            'id'                 => $response->json('data.id'),
            'phone'              => null,
            'phone_country_code' => null,
        ]);
    }

    public function test_promote_companion_without_email_creates_client_with_null_email(): void
    {
        $companion = $this->makeAdultCompanion(['phone' => '5145550303']);

        $response = $this->promote($companion)->assertStatus(201);

        $this->assertDatabaseHas('clients', [
            'id'                 => $response->json('data.id'),
            'email'              => null,
            'phone'              => '5145550303',
            'phone_country_code' => '+1',
        ]);
    }

    public function test_promoted_client_email_is_normalized(): void
    {
        $companion = $this->makeAdultCompanion(['email' => 'Ana@X.com']);

        $response = $this->promote($companion)->assertStatus(201);

        $this->assertSame('ana@x.com', Client::find($response->json('data.id'))->email);
    }

    public function test_companion_with_email_of_existing_client_is_still_blocked(): void
    {
        Client::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'dup@example.com']);
        $companion = $this->makeAdultCompanion(['email' => 'dup@example.com']);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/companions/{$companion->id}/promotion-eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonFragment(['email_exists_in_clients']);
    }

    public function test_companion_with_phone_of_existing_client_is_still_blocked(): void
    {
        Client::factory()->create(['tenant_id' => $this->tenant->id, 'phone' => '5145550404']);
        $companion = $this->makeAdultCompanion(['phone' => '5145550404']);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/companions/{$companion->id}/promotion-eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonFragment(['phone_exists_in_clients']);
    }

    public function test_promoted_client_has_no_orphan_secondary_prefix(): void
    {
        $companion = $this->makeAdultCompanion(['phone' => '5145550808']);

        $response = $this->promote($companion)->assertStatus(201);

        $this->assertDatabaseHas('clients', [
            'id'                           => $response->json('data.id'),
            'secondary_phone'              => null,
            'secondary_phone_country_code' => null,
        ]);
    }

    public function test_duplicate_check_ignores_case_and_surrounding_spaces(): void
    {
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email'     => 'dup2@example.com',
            'phone'     => '5145550909',
        ]);
        $companion = $this->makeAdultCompanion(['email' => ' DUP2@Example.com', 'phone' => ' 5145550909']);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/companions/{$companion->id}/promotion-eligibility")
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonFragment(['email_exists_in_clients'])
            ->assertJsonFragment(['phone_exists_in_clients']);

        $this->promote($companion)->assertStatus(409);
    }

    public function test_companion_from_other_tenant_cannot_be_promoted(): void
    {
        $otherTenant = Tenant::factory()->create();
        $otherClient = Client::factory()->create(['tenant_id' => $otherTenant->id]);
        $companion = Companion::factory()->create([
            'tenant_id'     => $otherTenant->id,
            'client_id'     => $otherClient->id,
            'date_of_birth' => now()->subYears(30)->toDateString(),
        ]);

        $this->promote($companion)->assertNotFound();
    }

    public function test_user_without_permission_cannot_promote(): void
    {
        $user = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $user->assignRole('cliente');
        $companion = $this->makeAdultCompanion();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/companions/{$companion->id}/promote-to-client", ['confirmed' => true])
            ->assertForbidden();
    }
}
