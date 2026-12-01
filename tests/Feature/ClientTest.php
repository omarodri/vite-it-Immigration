<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $adminUser;

    protected User $regularUser;

    protected function setUp(): void
    {
        parent::setUp();

        // Run seeders for roles/permissions
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        // Create tenant and users
        $this->tenant = Tenant::factory()->create();
        $this->adminUser = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->adminUser->assignRole('admin');

        $this->regularUser = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->regularUser->assignRole('cliente'); // Only has profile permissions, no clients access
    }

    // ==================== List Clients ====================

    public function test_admin_can_list_clients(): void
    {
        Client::factory()->count(5)->create(['tenant_id' => $this->tenant->id]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/clients');

        $response->assertStatus(200)
            ->assertJsonCount(5, 'data');
    }

    public function test_clients_are_paginated(): void
    {
        Client::factory()->count(20)->create(['tenant_id' => $this->tenant->id]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/clients?per_page=10');

        $response->assertStatus(200)
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('total', 20);
    }

    public function test_can_search_clients_by_name(): void
    {
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ]);
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/clients?search=John');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.first_name', 'John');
    }

    public function test_can_search_clients_by_email(): void
    {
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email' => 'specific@example.com',
        ]);
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email' => 'other@example.com',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/clients?search=specific@example.com');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_can_filter_clients_by_status(): void
    {
        Client::factory()->count(3)->prospect()->create(['tenant_id' => $this->tenant->id]);
        Client::factory()->count(2)->active()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/clients?status=prospect');

        $response->assertStatus(200)
            ->assertJsonCount(3, 'data');
    }

    public function test_unauthorized_user_cannot_list_clients(): void
    {
        // The 'cliente' role doesn't have clients.view permission
        $response = $this->actingAs($this->regularUser, 'sanctum')
            ->getJson('/api/clients');

        $response->assertStatus(403);
    }

    // ==================== Create Client ====================

    public function test_admin_can_create_client(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'John',
                'last_name' => 'Doe',
                'email' => 'john.doe@example.com',
                'phone' => '+1234567890',
                'status' => 'prospect',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('client.first_name', 'John')
            ->assertJsonPath('client.last_name', 'Doe')
            ->assertJsonPath('client.status', 'prospect');

        $this->assertDatabaseHas('clients', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@example.com',
            'tenant_id' => $this->tenant->id,
        ]);
    }

    public function test_client_defaults_to_prospect_status(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'John',
                'last_name' => 'Doe',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('client.status', 'prospect');
    }

    public function test_create_client_requires_first_name(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'last_name' => 'Doe',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('first_name');
    }

    public function test_create_client_requires_last_name(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'John',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('last_name');
    }

    public function test_unauthorized_user_cannot_create_client(): void
    {
        // The 'cliente' role doesn't have clients.create permission
        $response = $this->actingAs($this->regularUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'John',
                'last_name' => 'Doe',
            ]);

        $response->assertStatus(403);
    }

    // ==================== Show Client ====================

    public function test_admin_can_view_client(): void
    {
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson("/api/clients/{$client->id}");

        $response->assertStatus(200)
            ->assertJsonPath('first_name', $client->first_name)
            ->assertJsonPath('last_name', $client->last_name);
    }

    public function test_cannot_view_client_from_another_tenant(): void
    {
        $otherTenant = Tenant::factory()->create();
        $client = Client::factory()->create(['tenant_id' => $otherTenant->id]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson("/api/clients/{$client->id}");

        $response->assertStatus(404);
    }

    // ==================== Update Client ====================

    public function test_admin_can_update_client(): void
    {
        $client = Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'John',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'first_name' => 'Jane',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('client.first_name', 'Jane');

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'first_name' => 'Jane',
        ]);
    }

    public function test_can_update_client_status(): void
    {
        $client = Client::factory()->prospect()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'status' => 'active',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('client.status', 'active');
    }

    public function test_unauthorized_user_cannot_update_client(): void
    {
        // The 'cliente' role doesn't have clients.update permission
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->actingAs($this->regularUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'first_name' => 'Jane',
            ]);

        $response->assertStatus(403);
    }

    // ==================== Delete Client ====================

    public function test_admin_can_delete_client(): void
    {
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->deleteJson("/api/clients/{$client->id}");

        $response->assertStatus(200)
            ->assertJsonPath('message', 'Client deleted successfully');

        $this->assertSoftDeleted('clients', ['id' => $client->id]);
    }

    public function test_admin_can_bulk_delete_clients(): void
    {
        $clients = Client::factory()->count(3)->create(['tenant_id' => $this->tenant->id]);
        $ids = $clients->pluck('id')->toArray();

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->deleteJson('/api/clients/bulk', ['ids' => $ids]);

        $response->assertStatus(200);

        foreach ($ids as $id) {
            $this->assertSoftDeleted('clients', ['id' => $id]);
        }
    }

    public function test_unauthorized_user_cannot_delete_client(): void
    {
        // The 'cliente' role doesn't have clients.delete permission
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->actingAs($this->regularUser, 'sanctum')
            ->deleteJson("/api/clients/{$client->id}");

        $response->assertStatus(403);
    }

    // ==================== Prospect Conversion ====================

    public function test_can_convert_prospect_to_active(): void
    {
        $client = Client::factory()->prospect()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/clients/{$client->id}/convert");

        $response->assertStatus(200)
            ->assertJsonPath('client.status', 'active')
            ->assertJsonPath('message', 'Prospect converted to active client successfully');

        $this->assertDatabaseHas('clients', [
            'id' => $client->id,
            'status' => 'active',
        ]);
    }

    public function test_cannot_convert_non_prospect_client(): void
    {
        $client = Client::factory()->active()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson("/api/clients/{$client->id}/convert");

        $response->assertStatus(422)
            ->assertJsonPath('message', 'Only prospects can be converted to active clients');
    }

    // ==================== Duplicate Prevention ====================

    public function test_cannot_create_client_with_duplicate_email_in_same_tenant(): void
    {
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email' => 'duplicate@example.com',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'John',
                'last_name' => 'Doe',
                'email' => 'duplicate@example.com',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_cannot_create_client_with_duplicate_phone_in_same_tenant(): void
    {
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'phone' => '+1234567890',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'John',
                'last_name' => 'Doe',
                'phone' => '+1234567890',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('phone');
    }

    public function test_can_create_client_with_same_email_in_different_tenant(): void
    {
        $otherTenant = Tenant::factory()->create();
        Client::factory()->create([
            'tenant_id' => $otherTenant->id,
            'email' => 'shared@example.com',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'John',
                'last_name' => 'Doe',
                'email' => 'shared@example.com',
            ]);

        $response->assertStatus(201);
    }

    public function test_cannot_update_client_with_duplicate_email(): void
    {
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email' => 'existing@example.com',
        ]);

        $client = Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email' => 'original@example.com',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'email' => 'existing@example.com',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_can_update_client_keeping_same_email(): void
    {
        $client = Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email' => 'unchanged@example.com',
        ]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'first_name' => 'Updated',
                'email' => 'unchanged@example.com',
            ]);

        $response->assertStatus(200);
    }

    // ==================== Spec 74 — Update uniqueness (self-ignore) ====================

    private function makeCompanyClient(array $overrides = []): Client
    {
        return Client::factory()->create(array_merge([
            'tenant_id'    => $this->tenant->id,
            'type'         => Client::TYPE_COMPANY,
            'first_name'   => null,
            'last_name'    => null,
            'company_name' => 'Acme Corp',
            'tax_id'       => 'TAX-'.fake()->unique()->numerify('######'),
        ], $overrides));
    }

    public function test_can_update_client_keeping_same_email_with_different_case(): void
    {
        $client = Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email'     => 'unchanged@example.com',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'email' => 'Unchanged@Example.com',
            ])
            ->assertStatus(200);
    }

    public function test_cannot_update_client_with_other_clients_email_in_different_case_and_spaces(): void
    {
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email'     => 'other@example.com',
        ]);
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'email' => '  OTHER@Example.com ',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_can_update_client_to_new_free_email(): void
    {
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", ['email' => 'brand.new@example.com'])
            ->assertStatus(200);

        $this->assertDatabaseHas('clients', ['id' => $client->id, 'email' => 'brand.new@example.com']);
    }

    public function test_can_update_client_with_email_of_trashed_client(): void
    {
        $trashed = Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email'     => 'trashed@example.com',
        ]);
        $trashed->delete();
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", ['email' => 'trashed@example.com'])
            ->assertStatus(200);
    }

    public function test_can_update_client_with_email_of_client_in_other_tenant(): void
    {
        $otherTenant = Tenant::factory()->create();
        Client::factory()->create([
            'tenant_id' => $otherTenant->id,
            'email'     => 'shared@example.com',
        ]);
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", ['email' => 'shared@example.com'])
            ->assertStatus(200);
    }

    public function test_can_update_person_client_keeping_same_phone(): void
    {
        $client = Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'phone'     => '5145550101',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'first_name' => 'Updated',
                'email'      => $client->email,
                'phone'      => '5145550101',
            ])
            ->assertStatus(200);
    }

    public function test_cannot_update_client_with_other_clients_phone(): void
    {
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'phone'     => '5145550199',
        ]);
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", ['phone' => '5145550199'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');
    }

    public function test_can_update_company_client_keeping_same_email_phone_and_tax_id(): void
    {
        $client = $this->makeCompanyClient([
            'email'  => 'company@example.com',
            'phone'  => '5145550202',
            'tax_id' => 'TAX-123456',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'company_name' => 'Acme Renamed',
                'tax_id'       => 'TAX-123456',
                'email'        => 'company@example.com',
                'phone'        => '5145550202',
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('clients', ['id' => $client->id, 'company_name' => 'Acme Renamed']);
    }

    public function test_cannot_update_company_client_with_other_companys_tax_id(): void
    {
        $this->makeCompanyClient(['tax_id' => 'TAX-999999']);
        $client = $this->makeCompanyClient();

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", ['tax_id' => 'TAX-999999'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tax_id');
    }

    // ==================== Spec 74 — Email normalization ====================

    public function test_create_client_normalizes_email(): void
    {
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'Juan',
                'last_name'  => 'Perez',
                'email'      => '  Juan.Perez@Gmail.COM ',
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('clients', ['tenant_id' => $this->tenant->id, 'email' => 'juan.perez@gmail.com']);
        $this->assertSame('juan.perez@gmail.com', Client::where('first_name', 'Juan')->value('email'));
    }

    public function test_update_client_normalizes_email_case_change_and_returns_it(): void
    {
        $client = Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email'     => 'ana@example.com',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", ['email' => 'ANA@Example.com'])
            ->assertStatus(200)
            ->assertJsonPath('client.email', 'ana@example.com');

        $this->assertSame('ana@example.com', $client->fresh()->email);
    }

    public function test_cannot_create_client_with_other_clients_email_in_different_case(): void
    {
        Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email'     => 'taken@example.com',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'Jane',
                'last_name'  => 'Doe',
                'email'      => 'TAKEN@Example.com',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_model_normalizes_email_outside_http(): void
    {
        $client = Client::factory()->create([
            'tenant_id' => $this->tenant->id,
            'email'     => '',
        ]);
        $this->assertNull($client->fresh()->email);

        $client->update(['email' => ' Mixed@Case.COM ']);
        $this->assertSame('mixed@case.com', $client->fresh()->email);
    }

    // ==================== Spec 74 — Optional phone & email ====================

    public function test_can_create_person_without_phone_and_email(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name'         => 'Sin',
                'last_name'          => 'Contacto',
                'email'              => '',
                'phone'              => '',
                'phone_country_code' => '+1',
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('clients', [
            'id'                           => $response->json('client.id'),
            'email'                        => null,
            'phone'                        => null,
            'phone_country_code'           => null,
            'secondary_phone_country_code' => null,
        ]);
    }

    public function test_can_create_company_without_phone_and_email(): void
    {
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'type'         => 'company',
                'company_name' => 'NoContact Inc',
                'tax_id'       => 'TAX-NOCONTACT',
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('clients', [
            'company_name'       => 'NoContact Inc',
            'email'              => null,
            'phone'              => null,
            'phone_country_code' => null,
        ]);
    }

    public function test_can_create_two_clients_without_phone_and_email_in_same_tenant(): void
    {
        foreach (['Uno', 'Dos'] as $name) {
            $this->actingAs($this->adminUser, 'sanctum')
                ->postJson('/api/clients', ['first_name' => $name, 'last_name' => 'Vacio'])
                ->assertStatus(201);
        }

        $this->assertSame(2, Client::where('last_name', 'Vacio')->whereNull('phone')->whereNull('email')->count());
    }

    public function test_create_client_with_phone_keeps_prefix(): void
    {
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name'         => 'Con',
                'last_name'          => 'Telefono',
                'phone'              => '5145550505',
                'phone_country_code' => '+33',
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('clients', ['phone' => '5145550505', 'phone_country_code' => '+33']);
    }

    public function test_can_clear_existing_phone_and_email_on_update(): void
    {
        $client = Client::factory()->create([
            'tenant_id'                    => $this->tenant->id,
            'email'                        => 'clear.me@example.com',
            'phone'                        => '5145550606',
            'phone_country_code'           => '+1',
            'secondary_phone'              => '5145550607',
            'secondary_phone_country_code' => '+1',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", [
                'email'           => null,
                'phone'           => null,
                'secondary_phone' => '',
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('clients', [
            'id'                           => $client->id,
            'email'                        => null,
            'phone'                        => null,
            'phone_country_code'           => null,
            'secondary_phone'              => null,
            'secondary_phone_country_code' => null,
        ]);
    }

    public function test_update_without_phone_in_payload_keeps_phone_and_prefix(): void
    {
        $client = Client::factory()->create([
            'tenant_id'          => $this->tenant->id,
            'phone'              => '5145550707',
            'phone_country_code' => '+44',
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", ['first_name' => 'Solo Nombre'])
            ->assertStatus(200);

        $this->assertDatabaseHas('clients', [
            'id'                 => $client->id,
            'phone'              => '5145550707',
            'phone_country_code' => '+44',
        ]);
    }

    public function test_prefix_only_update_on_client_without_phone_stays_null(): void
    {
        $client = Client::factory()->create([
            'tenant_id'          => $this->tenant->id,
            'phone'              => null,
            'phone_country_code' => null,
        ]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", ['phone_country_code' => '+33'])
            ->assertStatus(200);

        $this->assertDatabaseHas('clients', ['id' => $client->id, 'phone_country_code' => null]);
    }

    public function test_non_string_email_returns_422_not_500(): void
    {
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->adminUser, 'sanctum')
            ->putJson("/api/clients/{$client->id}", ['email' => ['x@example.com']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', ['first_name' => 'A', 'last_name' => 'B', 'email' => ['x@example.com']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_cannot_create_client_with_invalid_email_format(): void
    {
        $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', ['first_name' => 'Mal', 'last_name' => 'Email', 'email' => 'abc@'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    // ==================== Tenant Isolation ====================

    public function test_client_auto_assigned_to_user_tenant(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'John',
                'last_name' => 'Doe',
            ]);

        $response->assertStatus(201);

        $clientId = $response->json('client.id');
        $this->assertDatabaseHas('clients', [
            'id' => $clientId,
            'tenant_id' => $this->tenant->id,
        ]);
    }

    public function test_user_only_sees_own_tenant_clients(): void
    {
        Client::factory()->count(3)->create(['tenant_id' => $this->tenant->id]);

        $otherTenant = Tenant::factory()->create();
        Client::factory()->count(5)->create(['tenant_id' => $otherTenant->id]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/clients');

        $response->assertStatus(200)
            ->assertJsonCount(3, 'data');
    }

    // ==================== Statistics ====================

    public function test_can_get_client_statistics(): void
    {
        Client::factory()->count(2)->prospect()->create(['tenant_id' => $this->tenant->id]);
        Client::factory()->count(3)->active()->create(['tenant_id' => $this->tenant->id]);
        Client::factory()->count(1)->inactive()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->getJson('/api/clients/statistics');

        $response->assertStatus(200)
            ->assertJsonPath('prospect', 2)
            ->assertJsonPath('active', 3)
            ->assertJsonPath('inactive', 1)
            ->assertJsonPath('total', 6);
    }

    // ==================== Activity Logging ====================

    public function test_creating_client_logs_activity(): void
    {
        $response = $this->actingAs($this->adminUser, 'sanctum')
            ->postJson('/api/clients', [
                'first_name' => 'John',
                'last_name' => 'Doe',
            ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'clients',
            'causer_id' => $this->adminUser->id,
        ]);
    }
}
