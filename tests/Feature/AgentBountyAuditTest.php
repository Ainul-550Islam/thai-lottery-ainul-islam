<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTOs\Agent\AgentOnboardingData;
use App\Enums\AgentStatus;
use App\Exceptions\FinancialException;
use App\Http\Middleware\EnsureActiveAgent;
use App\Models\Agent;
use App\Models\User;
use App\Services\Agent\AgentOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AgentBountyAuditTest extends TestCase
{
    use RefreshDatabase;

    private const PROTECTED_ROUTE = '/agent/commissions';

    public function test_every_agent_portal_route_carries_the_active_agent_gate(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with((string) $route->getName(), 'agent.'));

        $this->assertNotEmpty($routes);

        foreach ($routes as $route) {
            $this->assertContains('agent.active', $route->gatherMiddleware(), (string) $route->getName());
        }
    }

    public function test_user_without_an_agent_record_gets_403(): void
    {
        $this->actingAs(User::factory()->create())->get(self::PROTECTED_ROUTE)->assertForbidden();
    }

    public function test_active_agent_passes(): void
    {
        $agent = Agent::factory()->active()->create();

        $this->actingAs($agent->user)->get(self::PROTECTED_ROUTE)->assertOk();
    }

    /** @return array<string, array{AgentStatus}> */
    public static function blockedStatuses(): array
    {
        return [
            'inactive' => [AgentStatus::Inactive],
            'suspended' => [AgentStatus::Suspended],
            'terminated' => [AgentStatus::Terminated],
        ];
    }

    #[DataProvider('blockedStatuses')]
    public function test_non_active_agent_gets_403(AgentStatus $status): void
    {
        $agent = Agent::factory()->create(['status' => $status]);

        $this->actingAs($agent->user)->get(self::PROTECTED_ROUTE)->assertForbidden();
    }

    public function test_soft_deleted_agent_gets_403(): void
    {
        $agent = Agent::factory()->active()->create();
        $user = $agent->user;
        $agent->delete();

        $this->actingAs($user)->get(self::PROTECTED_ROUTE)->assertForbidden();
    }

    public function test_middleware_lets_an_active_agent_through(): void
    {
        $agent = Agent::factory()->active()->create();

        $response = (new EnsureActiveAgent)->handle($this->requestFor($agent->user), fn () => response('ok'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_middleware_refuses_a_user_without_an_agent_record(): void
    {
        $this->assertMiddlewareForbids(User::factory()->create());
    }

    public function test_middleware_refuses_a_soft_deleted_agent(): void
    {
        $agent = Agent::factory()->active()->create();
        $user = $agent->user;
        $agent->delete();

        $this->assertMiddlewareForbids($user);
    }

    public function test_onboarding_a_user_with_a_soft_deleted_agent_is_refused_cleanly(): void
    {
        $agent = Agent::factory()->active()->create();
        $userId = (int) $agent->user_id;
        $agent->delete();

        try {
            app(AgentOnboardingService::class)->onboard(new AgentOnboardingData(userId: $userId));
            $this->fail('a second agent record was created for the same user');
        } catch (FinancialException $e) {
            $this->assertSame('agent_already_exists', $e->errorCode());
        }
    }

    public function test_the_agent_code_of_a_soft_deleted_agent_cannot_be_reused(): void
    {
        Agent::factory()->create(['agent_code' => 'AGOLDCODE'])->delete();
        $userId = (int) User::factory()->create()->getKey();

        try {
            app(AgentOnboardingService::class)->onboard(
                new AgentOnboardingData(userId: $userId, customAgentCode: 'AGOLDCODE'),
            );
            $this->fail('a soft-deleted agent code was reused');
        } catch (FinancialException $e) {
            $this->assertSame('agent_code_already_exists', $e->errorCode());
        }
    }

    private function requestFor(User $user): Request
    {
        $request = Request::create('/t');
        $request->setUserResolver(fn (): User => $user);

        return $request;
    }

    private function assertMiddlewareForbids(User $user): void
    {
        try {
            (new EnsureActiveAgent)->handle($this->requestFor($user), fn () => response('ok'));
            $this->fail('the middleware let the request through');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }
}
