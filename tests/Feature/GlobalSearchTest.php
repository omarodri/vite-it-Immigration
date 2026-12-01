<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Companion;
use App\Models\Event;
use App\Models\ImmigrationCase;
use App\Models\ScrumColumn;
use App\Models\ScrumTask;
use App\Models\Tenant;
use App\Models\Todo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/search — regression net for the existing groups + Spec 75 (scrumboard tasks).
 */
class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $consultor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolePermissionSeeder::class);

        $this->tenant = Tenant::factory()->create();
        $this->consultor = $this->userWithRole('consultor');
    }

    private function userWithRole(string $role, ?Tenant $tenant = null): User
    {
        $user = User::factory()->create(['tenant_id' => ($tenant ?? $this->tenant)->id]);
        $user->assignRole($role);

        return $user;
    }

    private function search(User $user, string $q, array $extra = [])
    {
        return $this->actingAs($user, 'sanctum')
            ->getJson('/api/search?'.http_build_query(array_merge(['q' => $q], $extra)));
    }

    /** @return array<int, string> */
    private function labels($response, string $group): array
    {
        return collect($response->json("results.{$group}") ?? [])->pluck('label')->all();
    }

    // ==================== Validation ====================

    public function test_query_shorter_than_two_chars_is_rejected(): void
    {
        $this->search($this->consultor, 'a')->assertStatus(422)->assertJsonValidationErrors('q');
    }

    public function test_guest_cannot_search(): void
    {
        $this->getJson('/api/search?q=abc')->assertUnauthorized();
    }

    // ==================== Existing groups (regression) ====================

    public function test_response_shape_and_group_order_for_privileged_user(): void
    {
        $response = $this->search($this->consultor, 'zzzz-nothing')->assertOk();

        $response->assertJsonStructure(['query', 'results', 'totals']);
        $this->assertSame(
            ['clients', 'cases', 'companions', 'events', 'todos', 'scrum_tasks', 'trash'],
            array_keys($response->json('results')),
        );
    }

    public function test_finds_clients_by_name_and_respects_permission(): void
    {
        Client::factory()->create(['tenant_id' => $this->tenant->id, 'first_name' => 'Rigoberta', 'last_name' => 'Menchu']);

        $response = $this->search($this->consultor, 'Rigob')->assertOk();
        $this->assertSame(['Rigoberta Menchu'], $this->labels($response, 'clients'));
        $response->assertJsonPath('results.clients.0.type', 'client');

        $cliente = $this->userWithRole('cliente');
        $this->assertArrayNotHasKey('clients', $this->search($cliente, 'Rigob')->json('results'));
    }

    public function test_finds_cases_by_case_number(): void
    {
        ImmigrationCase::factory()->create(['tenant_id' => $this->tenant->id, 'case_number' => 'QWE-2026-0042']);

        $response = $this->search($this->consultor, 'QWE-2026')->assertOk();
        $this->assertSame(['QWE-2026-0042'], $this->labels($response, 'cases'));
    }

    public function test_finds_companions_by_name(): void
    {
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id]);
        Companion::factory()->create(['tenant_id' => $this->tenant->id, 'client_id' => $client->id, 'first_name' => 'Xiomara', 'last_name' => 'Ruiz']);

        $response = $this->search($this->consultor, 'Xiomar')->assertOk();
        $this->assertCount(1, $response->json('results.companions'));
        $response->assertJsonPath('results.companions.0.route', "/clients/{$client->id}");
    }

    public function test_finds_events_by_title(): void
    {
        Event::factory()->create(['tenant_id' => $this->tenant->id, 'created_by' => $this->consultor->id, 'title' => 'Audiencia Quebec']);

        $this->assertSame(['Audiencia Quebec'], $this->labels($this->search($this->consultor, 'Audiencia'), 'events'));
    }

    public function test_finds_only_own_todos(): void
    {
        $other = $this->userWithRole('consultor');
        Todo::create(['tenant_id' => $this->tenant->id, 'title' => 'Llamar mío', 'assigned_to_id' => $this->consultor->id]);
        Todo::create(['tenant_id' => $this->tenant->id, 'title' => 'Llamar ajeno', 'assigned_to_id' => $other->id]);

        $this->assertSame(['Llamar mío'], $this->labels($this->search($this->consultor, 'Llamar'), 'todos'));
    }

    public function test_finds_trashed_clients_only_with_trash_permission(): void
    {
        $client = Client::factory()->create(['tenant_id' => $this->tenant->id, 'first_name' => 'Borrado', 'last_name' => 'Total']);
        $client->delete();

        $response = $this->search($this->consultor, 'Borrado')->assertOk();
        $this->assertSame([], $response->json('results.clients'));
        $response->assertJsonPath('results.trash.0.label', 'Borrado Total');

        $apoyo = $this->userWithRole('apoyo'); // no trash.view
        $this->assertArrayNotHasKey('trash', $this->search($apoyo, 'Borrado')->json('results'));
    }

    public function test_existing_groups_are_tenant_isolated(): void
    {
        $otherTenant = Tenant::factory()->create();
        Client::factory()->create(['tenant_id' => $otherTenant->id, 'first_name' => 'Forastero', 'last_name' => 'X']);

        $this->assertSame([], $this->search($this->consultor, 'Forastero')->json('results.clients'));
    }

    // ==================== Spec 75 — Scrumboard tasks ====================

    private function column(string $title = 'En curso', ?Tenant $tenant = null): ScrumColumn
    {
        return ScrumColumn::create(['tenant_id' => ($tenant ?? $this->tenant)->id, 'title' => $title, 'order_index' => 1000]);
    }

    private function task(string $title, array $attrs = [], ?ScrumColumn $column = null): ScrumTask
    {
        $column ??= $this->column();

        return ScrumTask::create(array_merge([
            'tenant_id'       => $column->tenant_id,
            'scrum_column_id' => $column->id,
            'title'           => $title,
            'order_index'     => 1000,
        ], $attrs));
    }

    public function test_finds_scrum_task_by_title_with_column_and_assignee(): void
    {
        $assignee = User::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Laura Gómez']);
        $task = $this->task('Renovar permiso de trabajo', ['assigned_to_id' => $assignee->id], $this->column('En curso'));

        $response = $this->search($this->consultor, 'renov')->assertOk();

        $response->assertJsonPath('results.scrum_tasks.0', [
            'id'          => $task->id,
            'type'        => 'scrum_task',
            'label'       => 'Renovar permiso de trabajo',
            'description' => 'En curso · Laura Gómez',
            'route'       => "/apps/scrumboard?task={$task->id}",
            'meta'        => ['completed' => false],
        ]);
        $response->assertJsonPath('totals.scrum_tasks', 1);
    }

    public function test_finds_scrum_task_by_linked_case_number_with_or_without_hash(): void
    {
        $case = ImmigrationCase::factory()->create(['tenant_id' => $this->tenant->id, 'case_number' => 'VIT-2026-0012']);
        $this->task('Enviar formulario', ['case_id' => $case->id]);

        foreach (['0012', '#VIT-2026-0012', 'vit-2026'] as $q) {
            $response = $this->search($this->consultor, $q)->assertOk();
            $this->assertSame(['Enviar formulario'], $this->labels($response, 'scrum_tasks'), "query: {$q}");
            $response->assertJsonPath('results.scrum_tasks.0.description', 'En curso · #VIT-2026-0012');
        }
    }

    public function test_scrum_search_is_case_and_accent_insensitive(): void
    {
        $this->task('Trámite IRCC');

        $this->assertSame(['Trámite IRCC'], $this->labels($this->search($this->consultor, 'tramite irc'), 'scrum_tasks'));
    }

    public function test_scrum_search_handles_special_characters_without_errors(): void
    {
        $this->task('50% pagado');
        $this->task('Año fiscal "2026"');

        $this->search($this->consultor, '50%')->assertOk();
        $this->assertSame(['Año fiscal "2026"'], $this->labels($this->search($this->consultor, '"2026"'), 'scrum_tasks'));
        $this->assertSame(['Año fiscal "2026"'], $this->labels($this->search($this->consultor, 'año'), 'scrum_tasks'));
    }

    public function test_hash_only_query_does_not_return_every_task(): void
    {
        $this->task('Cualquiera');

        foreach (['##', '#a'] as $q) {
            $this->assertSame([], $this->search($this->consultor, $q)->assertOk()->json('results.scrum_tasks'), "query: {$q}");
        }
    }

    public function test_cross_tenant_assignee_or_case_never_leaks(): void
    {
        $otherTenant = Tenant::factory()->create();
        $foreignUser = User::factory()->create(['tenant_id' => $otherTenant->id, 'name' => 'Ajeno Nombre']);
        $foreignCase = ImmigrationCase::factory()->create(['tenant_id' => $otherTenant->id, 'case_number' => 'FOR-2026-0001']);
        $this->task('Datos cruzados', ['assigned_to_id' => $foreignUser->id, 'case_id' => $foreignCase->id]);

        $this->search($this->consultor, 'Datos cruzados')->assertOk()
            ->assertJsonPath('results.scrum_tasks.0.description', 'En curso');
        $this->assertSame([], $this->search($this->consultor, 'FOR-2026')->json('results.scrum_tasks'));
    }

    public function test_scrum_search_does_not_match_description(): void
    {
        $this->task('Título neutro', ['description' => 'palabraclave escondida']);

        $this->assertSame([], $this->search($this->consultor, 'palabraclave')->json('results.scrum_tasks'));
    }

    public function test_completed_tasks_are_included_after_open_ones(): void
    {
        $this->task('Revisar A', ['is_completed' => true]);
        $this->task('Revisar B');

        $response = $this->search($this->consultor, 'Revisar')->assertOk();

        $this->assertSame(['Revisar B', 'Revisar A'], $this->labels($response, 'scrum_tasks'));
        $response->assertJsonPath('results.scrum_tasks.1.meta.completed', true);
    }

    public function test_user_without_scrum_view_gets_no_scrum_group(): void
    {
        $this->task('Secreto del tablero');

        foreach (['contador', 'cliente', 'user'] as $role) {
            $results = $this->search($this->userWithRole($role), 'Secreto')->assertOk()->json('results');
            $this->assertArrayNotHasKey('scrum_tasks', $results, "role: {$role}");
        }
    }

    public function test_admin_sees_scrum_tasks_via_gate_bypass(): void
    {
        $this->task('Tarea admin');

        $this->assertSame(['Tarea admin'], $this->labels($this->search($this->userWithRole('admin'), 'Tarea admin'), 'scrum_tasks'));
    }

    public function test_scrum_tasks_from_other_tenant_are_not_returned(): void
    {
        $otherTenant = Tenant::factory()->create();
        $this->task('Tarea ajena', [], $this->column('X', $otherTenant));

        $this->assertSame([], $this->search($this->consultor, 'Tarea ajena')->json('results.scrum_tasks'));
    }

    public function test_deleted_task_is_not_returned(): void
    {
        $this->task('Efímera')->delete();

        $this->assertSame([], $this->search($this->consultor, 'Efímera')->json('results.scrum_tasks'));
    }

    public function test_trashed_case_does_not_match_nor_show_its_code(): void
    {
        $case = ImmigrationCase::factory()->create(['tenant_id' => $this->tenant->id, 'case_number' => 'DEL-2026-0099']);
        $this->task('Seguimiento DEL', ['case_id' => $case->id]);
        $case->delete();

        $this->assertSame([], $this->search($this->consultor, '0099')->json('results.scrum_tasks'));

        $response = $this->search($this->consultor, 'Seguimiento DEL')->assertOk();
        $response->assertJsonPath('results.scrum_tasks.0.description', 'En curso');
    }

    public function test_scrum_results_are_limited(): void
    {
        $column = $this->column();
        for ($i = 1; $i <= 12; $i++) {
            $this->task("Lote {$i}", [], $column);
        }

        $this->assertCount(5, $this->search($this->consultor, 'Lote')->json('results.scrum_tasks'));
        // Different query: the 30 s cache key (all groups) does not include `limit`.
        $this->assertCount(10, $this->search($this->consultor, 'ote', ['limit' => 10])->json('results.scrum_tasks'));
    }

    public function test_scrum_group_adds_a_single_query(): void
    {
        $column = $this->column();
        for ($i = 1; $i <= 5; $i++) {
            $assignee = User::factory()->create(['tenant_id' => $this->tenant->id]);
            $case = ImmigrationCase::factory()->create(['tenant_id' => $this->tenant->id]);
            $this->task("Carga {$i}", ['assigned_to_id' => $assignee->id, 'case_id' => $case->id], $column);
        }

        $this->actingAs($this->consultor, 'sanctum');
        DB::enableQueryLog();
        $this->getJson('/api/search?q=Carga')->assertOk()->assertJsonCount(5, 'results.scrum_tasks');
        $scrumQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'scrum_tasks'));
        DB::disableQueryLog();

        $this->assertCount(1, $scrumQueries);
    }
}
