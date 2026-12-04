<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AgentStatus;
use App\Exceptions\FinancialException;
use App\Models\Agent;
use App\Services\Agent\AgentOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AgentActivateBugTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function revivingActions(): array
    {
        return [
            'activate' => ['activate'],
            'approve' => ['approve'],
            'suspend' => ['suspend'],
        ];
    }

    #[DataProvider('revivingActions')]
    public function test_terminated_agent_cannot_change_status(string $action): void
    {
        $agent = Agent::factory()->active()->create();
        $service = app(AgentOnboardingService::class);
        $service->terminate($agent, 'fraud');

        $this->assertRefused($service, $action, $agent->fresh());
    }

    public function test_a_stale_model_loaded_before_termination_is_also_refused(): void
    {
        $agent = Agent::factory()->suspended()->create();
        $stale = Agent::query()->findOrFail($agent->getKey());

        $service = app(AgentOnboardingService::class);
        $service->terminate($agent, 'fraud');

        $this->assertRefused($service, 'activate', $stale);
    }

    public function test_suspending_a_parent_leaves_a_terminated_child_terminated(): void
    {
        Config::set('agent.hierarchy.cascade_suspension_to_children', true);

        $parent = Agent::factory()->active()->create();
        $child = Agent::factory()->active()->create(['parent_agent_id' => $parent->getKey()]);

        $service = app(AgentOnboardingService::class);
        $service->terminate($child, 'fraud');
        $service->suspend($parent, 'review');

        $this->assertSame(AgentStatus::Terminated, $child->fresh()->status);
    }

    public function test_a_suspended_agent_can_still_be_activated(): void
    {
        $agent = Agent::factory()->suspended()->create();

        $result = app(AgentOnboardingService::class)->activate($agent);

        $this->assertSame(AgentStatus::Active, $result->status);
        $this->assertSame(AgentStatus::Active, $agent->fresh()->status);
        $this->assertNull($agent->fresh()->suspended_at);
        $this->assertNull($agent->fresh()->suspension_reason);
    }

    private function assertRefused(AgentOnboardingService $service, string $action, Agent $agent): void
    {
        try {
            match ($action) {
                'activate' => $service->activate($agent),
                'approve' => $service->approve($agent),
                'suspend' => $service->suspend($agent, 'again'),
            };
            $this->fail($action.'() accepted a terminated agent');
        } catch (FinancialException $e) {
            $this->assertSame('agent_terminated', $e->errorCode());
        }

        $this->assertSame(AgentStatus::Terminated, Agent::query()->findOrFail($agent->getKey())->status);
    }
}
