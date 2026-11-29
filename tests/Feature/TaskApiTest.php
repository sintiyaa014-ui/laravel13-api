<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class TaskApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_cannot_access_tasks_api(): void
    {
        $response = $this->getJson('/api/tasks');

        $response->assertUnauthorized();
    }

    public function test_authenticated_user_can_create_a_task(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/tasks', [
                'title' => 'Belajar Sanctum Laravel 13',
                'status' => 'in_progress',
            ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.title', 'Belajar Sanctum Laravel 13');

        $this->assertDatabaseHas('tasks', [
            'user_id' => $user->id,
            'title' => 'Belajar Sanctum Laravel 13',
            'status' => 'in_progress',
        ]);
    }

    public function test_authenticated_user_can_list_their_tasks(): void
    {
        $user = User::factory()->create();
        $user->tasks()->create([
            'title' => 'Belajar Sanctum Laravel 13',
            'status' => 'in_progress',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/tasks');

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
