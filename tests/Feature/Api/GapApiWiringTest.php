<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Countable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Tests\TestCase;
use Traversable;

/**
 * The mobile-app parity controllers are thin shells over services that already
 * existed. This test pins every contract those shells rely on, so a mismatch
 * names itself here instead of surfacing as a 500 from a controller.
 *
 * WHAT IT CATCHES (all of these are runtime-only failures; no other guard test
 * sees them, because the class-reference integrity test only reads qualified
 * names and these controllers also use same-namespace names and named arguments)
 *   - a collaborator class that does not exist under the namespace imported;
 *   - a named argument whose parameter name differs from the service signature
 *     ("Unknown named parameter" at runtime);
 *   - a service whose first parameter is an int id while the controller passes
 *     the User, or whose return type is not what the controller reads;
 *   - a model constant / relation / method the resources call;
 *   - a registered route that lost its auth middleware, its throttle or its
 *     name, or that is registered twice;
 *   - the named "account-grade" rate limiter missing (without it the throttle
 *     middleware treats the name as a number and rejects every request).
 *
 * Classes are named as STRINGS on purpose: a missing class must be reported by
 * this test with a clear message, not hidden behind a generic class-reference
 * failure.
 */
final class GapApiWiringTest extends TestCase
{
    private const USER = 'App\\Models\\User';

    /**
     * @return array<string, array{0: string}>
     */
    public static function collaboratorClasses(): array
    {
        $classes = [
            'App\\Http\\Responses\\ApiResponse',
            'App\\Exceptions\\FinancialException',
            'App\\Services\\Account\\AccountGradeService',
            'App\\Services\\Compliance\\RealMoneyGate',
            'App\\Services\\Promotions\\CouponRedemptionService',
            'App\\Services\\Notification\\PushNotificationService',
            'App\\Services\\Marketing\\SocialProofService',
            'App\\Services\\Support\\SupportCaseService',
            'App\\Http\\Requests\\Support\\CreateSupportCaseRequest',
            'App\\Http\\Requests\\Support\\ReplySupportCaseRequest',
            'App\\Http\\Resources\\FinancialTransactionResource',
            'App\\Models\\Bet',
            'App\\Models\\Deposit',
            'App\\Models\\FinancialTransaction',
            'App\\Models\\MemberTestimonial',
            'App\\Models\\Payout',
            'App\\Models\\PromoCoupon',
            'App\\Models\\PromoCouponRedemption',
            'App\\Models\\PushSubscription',
            'App\\Models\\SupportCase',
            'App\\Models\\SupportMessage',
            'App\\Models\\User',
            'App\\Models\\Withdrawal',
            'App\\Enums\\BetStatus',
            'App\\Enums\\Currency',
            'App\\Enums\\TransactionStatus',
            'App\\Enums\\TransactionType',
        ];

        $cases = [];

        foreach ($classes as $class) {
            $cases[$class] = [$class];
        }

        return $cases;
    }

    #[DataProvider('collaboratorClasses')]
    public function test_each_collaborator_class_exists(string $class): void
    {
        $this->assertTrue(
            class_exists($class) || interface_exists($class) || enum_exists($class),
            "{$class} does not exist. A gap-API controller, request, resource or service imports it; "
            .'fix the import to the real namespace (or add the class).',
        );
    }

    /**
     * Calls the controllers make with NAMED arguments: every name must exist.
     *
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function namedArgumentCalls(): array
    {
        return [
            'PushNotificationService::registerSubscription' => [
                'App\\Services\\Notification\\PushNotificationService',
                'registerSubscription',
                ['user', 'rawToken', 'platform', 'provider', 'locale'],
            ],
            'SocialProofService::submitTestimonial' => [
                'App\\Services\\Marketing\\SocialProofService',
                'submitTestimonial',
                ['author', 'rawQuote', 'rating', 'locale'],
            ],
        ];
    }

    /**
     * @param  list<string>  $names
     */
    #[DataProvider('namedArgumentCalls')]
    public function test_named_arguments_match_the_service_signature(string $class, string $method, array $names): void
    {
        $reflection = $this->method($class, $method);
        $declared = array_map(static fn (ReflectionParameter $p): string => $p->getName(), $reflection->getParameters());

        $this->assertSame(
            [],
            array_values(array_diff($names, $declared)),
            "{$class}::{$method}() has parameters [".implode(', ', $declared).'] but the controller passes '
            .'named arguments ['.implode(', ', $names).'].',
        );
    }

    /**
     * Positional calls: [class, method, fewest arguments any call passes,
     * most arguments any call passes, first argument is the User].
     *
     * @return array<string, array{0: string, 1: string, 2: int, 3: int, 4: bool}>
     */
    public static function positionalCalls(): array
    {
        return [
            'AccountGradeService::history' => ['App\\Services\\Account\\AccountGradeService', 'history', 2, 2, true],
            'AccountGradeService::recalculate' => ['App\\Services\\Account\\AccountGradeService', 'recalculate', 1, 1, true],
            'CouponRedemptionService::redeem' => ['App\\Services\\Promotions\\CouponRedemptionService', 'redeem', 3, 3, true],
            'PushNotificationService::revokeSubscription' => ['App\\Services\\Notification\\PushNotificationService', 'revokeSubscription', 2, 2, true],
            'SupportCaseService::listFor' => ['App\\Services\\Support\\SupportCaseService', 'listFor', 1, 1, true],
            'SupportCaseService::findForOwner' => ['App\\Services\\Support\\SupportCaseService', 'findForOwner', 2, 2, true],
            'SupportCaseService::create' => ['App\\Services\\Support\\SupportCaseService', 'create', 2, 2, true],
            'SupportCaseService::reply' => ['App\\Services\\Support\\SupportCaseService', 'reply', 3, 3, true],
            'RealMoneyGate::assertOpen' => ['App\\Services\\Compliance\\RealMoneyGate', 'assertOpen', 1, 1, false],
            'ApiResponse::success' => ['App\\Http\\Responses\\ApiResponse', 'success', 2, 3, false],
            'ApiResponse::error' => ['App\\Http\\Responses\\ApiResponse', 'error', 3, 3, false],
        ];
    }

    #[DataProvider('positionalCalls')]
    public function test_positional_calls_fit_the_service_signature(string $class, string $method, int $least, int $most, bool $firstIsUser): void
    {
        $reflection = $this->method($class, $method);

        $this->assertGreaterThanOrEqual(
            $most,
            $reflection->getNumberOfParameters(),
            "{$class}::{$method}() takes {$reflection->getNumberOfParameters()} parameter(s); a controller passes {$most}.",
        );

        $this->assertLessThanOrEqual(
            $least,
            $reflection->getNumberOfRequiredParameters(),
            "{$class}::{$method}() requires {$reflection->getNumberOfRequiredParameters()} argument(s); a controller passes as few as {$least}.",
        );

        if ($firstIsUser) {
            $first = $reflection->getParameters()[0] ?? null;

            $this->assertNotNull($first, "{$class}::{$method}() has no parameters.");
            $this->assertTrue(
                $this->acceptsUser($first),
                "{$class}::{$method}() declares its first parameter as ".($first->getType() ?? 'untyped')
                .', but the controller passes an '.self::USER.'.',
            );
        }
    }

    /**
     * Return types the controllers read from. A declared type that cannot work is
     * a failure; an undeclared type cannot be judged here and passes.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function returnShapes(): array
    {
        return [
            'recalculate() is read as an array' => ['App\\Services\\Account\\AccountGradeService', 'recalculate', 'array'],
            'history() is counted' => ['App\\Services\\Account\\AccountGradeService', 'history', 'countable'],
            'listFor() is iterated' => ['App\\Services\\Support\\SupportCaseService', 'listFor', 'iterable'],
            'findForOwner() is a case or null' => ['App\\Services\\Support\\SupportCaseService', 'findForOwner', 'App\\Models\\SupportCase'],
            'create() is a case' => ['App\\Services\\Support\\SupportCaseService', 'create', 'App\\Models\\SupportCase'],
            'reply() is a case' => ['App\\Services\\Support\\SupportCaseService', 'reply', 'App\\Models\\SupportCase'],
            'redeem() is a redemption' => ['App\\Services\\Promotions\\CouponRedemptionService', 'redeem', 'App\\Models\\PromoCouponRedemption'],
            'registerSubscription() is a subscription' => ['App\\Services\\Notification\\PushNotificationService', 'registerSubscription', 'App\\Models\\PushSubscription'],
            'revokeSubscription() is a bool' => ['App\\Services\\Notification\\PushNotificationService', 'revokeSubscription', 'bool'],
            'submitTestimonial() is a testimonial' => ['App\\Services\\Marketing\\SocialProofService', 'submitTestimonial', 'App\\Models\\MemberTestimonial'],
        ];
    }

    #[DataProvider('returnShapes')]
    public function test_declared_return_types_are_what_the_controllers_read(string $class, string $method, string $expected): void
    {
        $type = $this->method($class, $method)->getReturnType();

        if ($type === null) {
            // Nothing declared, nothing to judge: the smoke test exercises the real value.
            $this->addToAssertionCount(1);

            return;
        }

        $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        $names = [];

        foreach ($members as $member) {
            if ($member instanceof ReflectionNamedType && $member->getName() !== 'null') {
                $names[] = $member->getName();
            }
        }

        $ok = false;

        foreach ($names as $name) {
            $ok = $ok || match ($expected) {
                'array' => $name === 'array',
                'bool' => $name === 'bool',
                'iterable' => in_array($name, ['array', 'iterable'], true) || is_a($name, Traversable::class, true),
                'countable' => $name === 'array' || is_a($name, Countable::class, true),
                default => $name === $expected || is_a($name, $expected, true),
            };
        }

        $this->assertTrue(
            $ok,
            "{$class}::{$method}() is declared to return ".implode('|', $names)." but the controller expects {$expected}.",
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function newControllers(): array
    {
        $cases = [];

        foreach ([
            'AccountGradeHistoryController',
            'BettingAnalyticsController',
            'CouponController',
            'PushTokenController',
            'SupportCaseController',
            'TestimonialController',
            'WalletTransactionController',
        ] as $controller) {
            $cases[$controller] = ['App\\Http\\Controllers\\Api\\V1\\'.$controller];
        }

        return $cases;
    }

    /**
     * A constructor the container cannot satisfy (an interface with no binding, a
     * scalar, a class that moved) only fails when the first request arrives.
     */
    #[DataProvider('newControllers')]
    public function test_each_new_controller_is_built_by_the_container(string $controller): void
    {
        $this->assertInstanceOf($controller, $this->app->make($controller));
    }

    public function test_the_models_and_resources_expose_what_the_new_resources_call(): void
    {
        $support = 'App\\Models\\SupportCase';
        $problems = [];

        if (! method_exists($support, 'messages')) {
            $problems[] = 'SupportCase needs a messages() relation (SupportCaseController loads the thread through it).';
        }

        foreach (['STATUS_RESOLVED', 'STATUS_CLOSED'] as $constant) {
            if (! defined($support.'::'.$constant)) {
                $problems[] = "SupportCase::{$constant} is read by SupportCaseResource (it mirrors SupportCaseService::reply(), which refuses a reply on a resolved or closed case).";
            }
        }

        if (! method_exists('App\\Models\\PromoCouponRedemption', 'coupon')) {
            $problems[] = 'PromoCouponRedemption needs a coupon() relation.';
        }

        if (! method_exists('App\\Models\\FinancialTransaction', 'isReversed')) {
            $problems[] = 'FinancialTransactionDetailResource calls FinancialTransaction::isReversed().';
        }

        if (! method_exists('App\\Http\\Resources\\FinancialTransactionResource', 'toArray')) {
            $problems[] = 'FinancialTransactionDetailResource reuses the existing list resource; '
                .'App\\Http\\Resources\\FinancialTransactionResource must exist and be a JsonResource.';
        }

        foreach (['PromoCouponRedemption', 'PushSubscription', 'MemberTestimonial', 'SupportCase', 'SupportMessage'] as $model) {
            if (! is_subclass_of('App\\Models\\'.$model, Model::class)) {
                $problems[] = "App\\Models\\{$model} must be an Eloquent model.";
            }
        }

        $this->assertSame([], $problems, "Model / resource contract problems:\n - ".implode("\n - ", $problems));
    }

    public function test_the_push_config_key_the_controller_reports_exists(): void
    {
        $push = config('conversion_tooling.push');

        $this->assertIsArray($push, 'config/conversion_tooling.php must define a "push" section.');
        $this->assertArrayHasKey('enabled', $push);
    }

    public function test_the_account_grade_rate_limiter_is_registered(): void
    {
        $this->assertNotNull(
            RateLimiter::limiter('account-grade'),
            'The named limiter "account-grade" is not registered. throttle:account-grade would then be read as a number '
            .'and every request to the grade history and refresh endpoints would be refused.',
        );
    }

    /**
     * name => [HTTP method, uri, controller@method, middleware that must be present beyond the group's]
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: list<string>}>
     */
    private function expectedRoutes(): array
    {
        $v1 = 'App\\Http\\Controllers\\Api\\V1\\';

        return [
            'api.v1.account.grade.history' => ['GET', 'api/v1/account/grade/history', $v1.'AccountGradeHistoryController@index', ['throttle:account-grade']],
            'api.v1.account.grade.refresh' => ['POST', 'api/v1/account/grade/refresh', $v1.'AccountGradeHistoryController@refresh', ['throttle:account-grade']],
            'api.v1.wallet.transactions.show' => ['GET', 'api/v1/wallet/transactions/{transaction}', $v1.'WalletTransactionController@show', []],
            'api.v1.me.analytics.betting' => ['GET', 'api/v1/me/analytics/betting', $v1.'BettingAnalyticsController@show', []],
            'api.v1.me.support.cases.index' => ['GET', 'api/v1/me/support/cases', $v1.'SupportCaseController@index', []],
            'api.v1.me.support.cases.store' => ['POST', 'api/v1/me/support/cases', $v1.'SupportCaseController@store', ['throttle:6,1,support-write']],
            'api.v1.me.support.cases.show' => ['GET', 'api/v1/me/support/cases/{reference}', $v1.'SupportCaseController@show', []],
            'api.v1.me.support.cases.reply' => ['POST', 'api/v1/me/support/cases/{reference}/reply', $v1.'SupportCaseController@reply', ['throttle:6,1,support-write']],
            'api.v1.me.push-tokens.store' => ['POST', 'api/v1/me/push-tokens', $v1.'PushTokenController@store', ['throttle:20,1,push-token']],
            'api.v1.me.push-tokens.revoke' => ['POST', 'api/v1/me/push-tokens/revoke', $v1.'PushTokenController@revoke', ['throttle:20,1,push-token']],
            'api.v1.me.coupons.index' => ['GET', 'api/v1/me/coupons', $v1.'CouponController@index', []],
            'api.v1.me.coupons.redeem' => ['POST', 'api/v1/me/coupons/redeem', $v1.'CouponController@redeem', ['throttle:10,1,coupon-redeem', 'adult', 'legal.current']],
            'api.v1.me.testimonials.store' => ['POST', 'api/v1/me/testimonials', $v1.'TestimonialController@store', ['throttle:5,1,testimonial-submit']],
        ];
    }

    public function test_the_thirteen_routes_are_registered_once_with_auth_and_their_own_throttles(): void
    {
        $byName = [];
        $names = [];
        $signatures = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = $route->getName();

            if ($name !== null) {
                $names[] = $name;
                $byName[$name] = $route;
            }

            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $signatures[] = $method.' '.$route->uri();
                }
            }
        }

        $counts = array_count_values($names);
        $signatureCounts = array_count_values($signatures);

        foreach ($this->expectedRoutes() as $name => [$method, $uri, $action, $extraMiddleware]) {
            $this->assertArrayHasKey($name, $byName, "Route {$name} is not registered. Was the routes/api.php patch applied?");
            $this->assertSame(1, $counts[$name], "Route name {$name} is registered more than once.");
            $this->assertSame(1, $signatureCounts[$method.' '.$uri] ?? 0, "{$method} {$uri} is registered more than once (the second one is unreachable).");

            $route = $byName[$name];

            $this->assertContains($method, $route->methods(), "{$name} must answer {$method}.");
            $this->assertSame($uri, $route->uri(), "{$name} has the wrong URI.");
            $this->assertSame($action, $route->getActionName(), "{$name} points at the wrong controller action.");

            $middleware = $route->gatherMiddleware();

            $this->assertContains('auth:sanctum', $middleware, "{$name} must be behind auth:sanctum.");

            foreach ($extraMiddleware as $expected) {
                $this->assertContains($expected, $middleware, "{$name} must carry the middleware {$expected}.");
            }
        }
    }

    public function test_the_support_reference_constraint_is_the_web_portals(): void
    {
        foreach (['api.v1.me.support.cases.show', 'api.v1.me.support.cases.reply'] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, "{$name} is not registered.");
            $this->assertSame(
                '[A-Za-z0-9_-]{1,120}',
                $route->wheres['reference'] ?? null,
                "{$name} must accept every reference the web portal accepts, or a valid case would 404 in the app.",
            );
        }
    }

    private function method(string $class, string $method): ReflectionMethod
    {
        $this->assertTrue(class_exists($class), "{$class} does not exist.");
        $this->assertTrue(method_exists($class, $method), "{$class}::{$method}() does not exist.");

        return (new ReflectionClass($class))->getMethod($method);
    }

    private function acceptsUser(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        if ($type === null) {
            return true;
        }

        $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

        foreach ($members as $member) {
            if (! $member instanceof ReflectionNamedType) {
                continue;
            }

            $name = $member->getName();

            if ($name === 'mixed' || $name === 'object') {
                return true;
            }

            if (! $member->isBuiltin() && is_a(self::USER, $name, true)) {
                return true;
            }
        }

        return false;
    }
}
