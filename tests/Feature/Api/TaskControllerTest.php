<?php

namespace Tests\Feature\Api;

use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class TaskControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_index_returns_tasks_in_latest_order(): void
    {
        $user = User::factory()->create();
        $olderTask = Task::create([
            'user_id' => $user->id,
            'title' => 'Older task',
        ]);
        Task::query()
            ->whereKey($olderTask->id)
            ->update(['created_at' => now()->subMinute()]);
        $newerTask = Task::create([
            'user_id' => $user->id,
            'title' => 'Newer task',
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/tasks');

        $response
            ->assertOk()
            ->assertJsonPath('data.0.id', $newerTask->id)
            ->assertJsonPath('data.1.id', $olderTask->id)
            ->assertJsonPath('meta.per_page', 10);
    }

    public function test_index_filters_by_status_and_search_and_preserves_filters_in_pagination(): void
    {
        $user = User::factory()->create();
        $titleMatch = Task::create([
            'user_id' => $user->id,
            'title' => 'needle in title',
            'status' => 'pending',
        ]);
        Task::query()
            ->whereKey($titleMatch->id)
            ->update(['created_at' => now()->subMinute()]);
        $descriptionMatch = Task::create([
            'user_id' => $user->id,
            'title' => 'description match',
            'description' => 'needle in description',
            'status' => 'pending',
        ]);
        Task::create([
            'user_id' => $user->id,
            'title' => 'needle but done',
            'status' => 'done',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/tasks?status=pending&search=needle&per_page=1&page=2');

        $response
            ->assertOk()
            ->assertJsonPath('data.0.id', $titleMatch->id)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2);

        $this->assertStringContainsString('status=pending', $response->json('links.prev'));
        $this->assertStringContainsString('search=needle', $response->json('links.prev'));
        $this->assertStringContainsString('per_page=1', $response->json('links.prev'));
    }

    public function test_index_caps_page_size_at_fifty(): void
    {
        $user = User::factory()->create();

        for ($index = 1; $index <= 51; $index++) {
            Task::create([
                'user_id' => $user->id,
                'title' => "Task {$index}",
            ]);
        }

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/tasks?per_page=100');

        $response
            ->assertOk()
            ->assertJsonPath('meta.per_page', 50)
            ->assertJsonPath('meta.total', 51);

        $this->assertCount(50, $response->json('data'));
    }

    public function test_index_rejects_a_nonpositive_page_size(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/tasks?per_page=0');

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['per_page']);
    }

    public function test_index_returns_only_authenticated_users_tasks(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $ownTask = Task::create([
            'user_id' => $user->id,
            'title' => 'My task',
        ]);
        Task::create([
            'user_id' => $otherUser->id,
            'title' => 'Other task',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/tasks');

        $response
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $ownTask->id);
    }

    public function test_index_returns_401_when_not_authenticated(): void
    {
        $response = $this->getJson('/api/tasks');

        $response->assertUnauthorized();
    }

    public function test_task_api_is_limited_to_sixty_requests_per_user_per_minute(): void
    {
        $user = User::factory()->create();

        for ($requestCount = 0; $requestCount < 61; $requestCount++) {
            $response = $this->actingAs($user, 'sanctum')->getJson('/api/tasks');
        }

        $response->assertTooManyRequests();
    }

    public function test_show_returns_the_requested_task(): void
    {
        $this->travelTo('2026-01-02 03:04:05');
        $user = User::factory()->create();
        $task = Task::create([
            'user_id' => $user->id,
            'title' => 'Review API',
            'description' => 'Check task endpoint output.',
            'due_date' => '2026-11-30',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson("/api/tasks/{$task->id}");

        $response->assertOk()->assertExactJson([
            'data' => [
                'id' => $task->id,
                'title' => 'Review API',
                'description' => 'Check task endpoint output.',
                'status' => 'pending',
                'due_date' => '2026-11-30',
                'created_at' => '2026-01-02T03:04:05+00:00',
            ],
        ]);
    }

    public function test_show_returns_404_for_a_missing_task(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/tasks/999999');

        $response->assertNotFound();
    }

    public function test_show_returns_403_when_task_belongs_to_another_user(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $task = Task::create([
            'user_id' => $owner->id,
            'title' => 'Private task',
        ]);

        $response = $this->actingAs($otherUser, 'sanctum')
            ->getJson("/api/tasks/{$task->id}");

        $response->assertForbidden();
    }

    public function test_store_returns_401_when_not_authenticated(): void
    {
        $response = $this->post('/api/tasks', [
            'title' => 'New task',
        ]);

        $response
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_store_creates_task_for_authenticated_user(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/tasks', [
                'title' => 'New task',
                'description' => 'Task description',
                'status' => 'in_progress',
                'user_id' => $otherUser->id,
            ]);

        $response
            ->assertCreated()
            ->assertJsonPath('message', 'Task berhasil dibuat.')
            ->assertJsonPath('data.title', 'New task')
            ->assertJsonMissingPath('data.user_id');

        $this->assertDatabaseHas('tasks', [
            'user_id' => $user->id,
            'title' => 'New task',
            'status' => 'in_progress',
        ]);
    }

    public function test_store_returns_validation_errors_for_invalid_input(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/tasks', [
                'status' => 'invalid',
                'due_date' => 'not-a-date',
            ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'status', 'due_date'])
            ->assertJsonPath('errors.title.0', 'The title field is required.');

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_update_returns_401_when_not_authenticated(): void
    {
        $user = User::factory()->create();
        $task = Task::create([
            'user_id' => $user->id,
            'title' => 'Original task',
        ]);

        $response = $this->patch("/api/tasks/{$task->id}", [
            'title' => 'Changed task',
        ]);

        $response->assertUnauthorized();
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'title' => 'Original task',
        ]);
    }

    public function test_update_changes_owned_task_and_ignores_submitted_user_id(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $task = Task::create([
            'user_id' => $user->id,
            'title' => 'Original task',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/tasks/{$task->id}", [
                'title' => 'Updated task',
                'user_id' => $otherUser->id,
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('message', 'Task berhasil diperbarui.')
            ->assertJsonPath('data.title', 'Updated task')
            ->assertJsonMissingPath('data.user_id');

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'user_id' => $user->id,
            'title' => 'Updated task',
        ]);
    }

    public function test_update_returns_403_when_task_belongs_to_another_user(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $task = Task::create([
            'user_id' => $owner->id,
            'title' => 'Original task',
        ]);

        $response = $this->actingAs($otherUser, 'sanctum')
            ->patchJson("/api/tasks/{$task->id}", [
                'title' => 'Changed task',
            ]);

        $response->assertForbidden();
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'title' => 'Original task',
        ]);
    }

    public function test_update_rejects_an_empty_title(): void
    {
        $user = User::factory()->create();
        $task = Task::create([
            'user_id' => $user->id,
            'title' => 'Original task',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson("/api/tasks/{$task->id}", [
                'title' => '',
            ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title']);

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'title' => 'Original task',
        ]);
    }

    public function test_destroy_returns_401_when_not_authenticated(): void
    {
        $user = User::factory()->create();
        $task = Task::create([
            'user_id' => $user->id,
            'title' => 'Task to keep',
        ]);

        $response = $this->delete("/api/tasks/{$task->id}");

        $response->assertUnauthorized();
        $this->assertModelExists($task);
    }

    public function test_destroy_deletes_owned_task(): void
    {
        $user = User::factory()->create();
        $task = Task::create([
            'user_id' => $user->id,
            'title' => 'Task to delete',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->deleteJson("/api/tasks/{$task->id}");

        $response
            ->assertOk()
            ->assertJsonPath('message', 'Task berhasil dihapus.');

        $this->assertDatabaseMissing('tasks', [
            'id' => $task->id,
        ]);
    }

    public function test_destroy_returns_403_when_task_belongs_to_another_user(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $task = Task::create([
            'user_id' => $owner->id,
            'title' => 'Task to keep',
        ]);

        $response = $this->actingAs($otherUser, 'sanctum')
            ->deleteJson("/api/tasks/{$task->id}");

        $response->assertForbidden();
        $this->assertModelExists($task);
    }
}
