<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Currency;
use App\Enums\WalletConversionChannel;
use App\Enums\WalletConversionDirection;
use App\Events\Wallet\ConversionRejected;
use App\Events\Wallet\ConversionRequested;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Tests\TestCase;

/**
 * One registration path per listener, measured on the live dispatcher.
 *
 * WHY THIS FILE EXISTS
 * App\Providers\EventServiceProvider::shouldDiscoverEvents() returns false, and its own comments
 * (and the comment on the BetCancelled pair) read as "discovery is off, the $listen map is the
 * registry". It is not off: Application::configure() calls withEvents(), which registers the
 * FRAMEWORK's event provider with discovery over the whole of app/Listeners, and that is a
 * different instance from the one that method belongs to. So every listener in the $listen map was
 * registered twice, once as `Class` and once as `Class@handle`, and one event ran it twice.
 * `php artisan event:list` showed 26 such pairs. The dispatcher does not de-duplicate them.
 *
 * Most of the doubled listeners are audit writers that de-duplicate by anchor, which is why nothing
 * visibly broke. PublishConversionMetrics is not one of them: it increments a counter per call, so a
 * single ConversionRequested counted as 2, and AlertOnConversionFailureSpike reads that counter, so
 * the "25 refusals" alert fired after 13.
 *
 * WHAT IS PINNED
 *  1. No application listener class is registered twice for the same event, whatever the entry
 *     point is called. The map's `Class` and discovery's `Class@handle` collide; so do `Class` and
 *     `Class@__invoke`, and a class that has BOTH handle() and __invoke() for one event, which
 *     discovery alone registers twice.
 *  2. Every entry point that discovery would register is registered for each event class it
 *     type-hints, so narrowing discovery cannot silently orphan a listener (a new file in a new
 *     directory is caught here, not in production). An entry point is what Laravel's discovery
 *     looks for: a public method named handle*() or __invoke() whose first parameter is a class
 *     type, which covers handleDeposit(), an invokable listener and a union type, not only a
 *     method called exactly handle().
 *  3. The behavioural consequence, on the real dispatcher: one event, one count.
 *
 * An entry point is matched by name the way discovery matches it: `handle*` is a PREFIX match, so
 * a public helper called handler() or handled() with a class-typed first parameter counts, and in a
 * directory that is only mapped (not discovered) it is reported as unregistered. Rename such a
 * helper or make it non-public; do not map it.
 *
 * `Registered -> SendEmailVerificationNotification` is registered twice by the framework itself
 * (EventServiceProvider::configureEmailVerification() runs once per provider instance). The
 * application never dispatches Registered, so it is outside this file's scope: only App\ listeners
 * are checked.
 */
final class SingleRegistrationTest extends TestCase
{
    use DatabaseTruncation;

    /**
     * Event name => listener class names, with any `@method` suffix removed.
     *
     * The $listen map registers a bare `Class`; discovery registers `Class@handle`, `Class@__invoke` or
     * `Class@handleDeposit`. Both are the same listener class, so they are reduced to the class name:
     * that is what makes "registered twice" visible whichever method carries the registration.
     *
     * @return array<string, list<string>>
     */
    private function registry(): array
    {
        $registry = [];

        foreach (app('events')->getRawListeners() as $event => $listeners) {
            foreach ($listeners as $listener) {
                $class = is_array($listener) ? ($listener[0] ?? null) : $listener;

                if (! is_string($class)) {
                    continue; // a closure: not a class registration
                }

                $registry[(string) $event][] = explode('@', $class, 2)[0];
            }
        }

        return $registry;
    }

    /** @return list<class-string> */
    private function listenerClasses(): array
    {
        $root = app_path('Listeners');
        $classes = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1, -4);
            $class = 'App\\Listeners\\'.str_replace('/', '\\', $relative);

            if (class_exists($class)) { // false for traits and interfaces
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }

    /**
     * The public methods Laravel's discovery turns into listeners: a name that starts with `handle` or is
     * exactly `__invoke`, with at least one parameter (Illuminate\Foundation\Events\DiscoverEvents).
     * Inherited and trait methods count, as they do there.
     *
     * @param  ReflectionClass<object>  $class
     * @return list<ReflectionMethod>
     */
    private function discoverableMethods(ReflectionClass $class): array
    {
        $methods = [];

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();

            if ((str_starts_with($name, 'handle') || $name === '__invoke') && $method->getNumberOfParameters() > 0) {
                $methods[] = $method;
            }
        }

        return $methods;
    }

    #[Test]
    public function no_application_listener_is_registered_twice_for_the_same_event(): void
    {
        $twice = [];

        foreach ($this->registry() as $event => $classes) {
            $own = array_filter($classes, static fn (string $class): bool => str_starts_with($class, 'App\\'));

            foreach (array_count_values($own) as $class => $times) {
                if ($times > 1) {
                    $twice[] = sprintf('%s is registered %d times for %s', $class, $times, $event);
                }
            }
        }

        $this->assertSame([], $twice, "A listener is registered by the \$listen map AND by discovery. Discovery is limited in\n"
            ."bootstrap/app.php to Listeners/{Analytics,Cashback,LotteryGames,Security}; map everything else once in\n"
            ."App\\Providers\\EventServiceProvider, and do not map a listener that lives in one of those four directories.\n"
            .'A class with both handle() and __invoke() (or two handle*() methods) for one event is registered twice by '
            .'discovery alone: keep one entry point.');
    }

    #[Test]
    public function every_listener_entry_point_is_registered_for_each_event_it_type_hints(): void
    {
        $registry = $this->registry();
        $listeners = $this->listenerClasses();

        $this->assertGreaterThan(20, count($listeners), 'the scan found almost no listeners; the test is broken, not the app');

        $orphaned = [];
        $checked = 0;

        foreach ($listeners as $class) {
            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract()) {
                continue;
            }

            // A class with no such method (a static scribe such as RecordPaymentWebhookAudit::from(), called
            // directly) simply has no entry point and is skipped here.
            foreach ($this->discoverableMethods($reflection) as $method) {
                $type = $method->getParameters()[0]->getType();
                $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

                foreach ($members as $member) {
                    if (! $member instanceof ReflectionNamedType || $member->isBuiltin()) {
                        continue; // untyped, a builtin or an intersection: discovery registers nothing for it
                    }

                    $checked++;

                    if (! in_array($class, $registry[$member->getName()] ?? [], true)) {
                        $orphaned[] = sprintf('%s::%s() takes %s but %s is not registered for it', $class, $method->getName(), $member->getName(), $class);
                    }
                }
            }
        }

        $this->assertGreaterThan(0, $checked, 'no listener entry point was examined; the test is broken, not the app');

        $this->assertSame([], $orphaned, "A listener that is registered nowhere never runs. Map it in App\\Providers\\EventServiceProvider\n"
            ."(`Class::class`, or 'Class@method' for a method other than handle()) or place it in a directory that bootstrap/app.php\n"
            .'discovers. If the method is a helper and not a listener, rename it so it does not start with "handle", or make it non-public.');
    }

    #[Test]
    public function one_conversion_event_is_counted_once(): void
    {
        Cache::flush();

        event(new ConversionRequested(
            userId: 1,
            direction: WalletConversionDirection::cases()[0],
            amount: '100.00',
            currency: Currency::THB,
            channel: WalletConversionChannel::Web,
        ));

        $this->assertSame(1, Cache::get('conversion:metrics:requested'),
            'PublishConversionMetrics ran more than once for a single ConversionRequested');
    }

    #[Test]
    public function the_refusal_spike_counter_counts_refusals_not_registrations(): void
    {
        Cache::flush();

        $threshold = (int) config('conversions.alerts.refusal_spike_threshold', 25);

        // One short of the threshold. Registered twice, this reaches 2 x 13 = 26 and the alert fires.
        for ($i = 0; $i < 13; $i++) {
            event(new ConversionRejected(
                userId: 1,
                direction: WalletConversionDirection::cases()[0],
                amount: '10.00',
                currency: Currency::THB,
                channel: WalletConversionChannel::Web,
                errorCode: 'insufficient_balance',
            ));
        }

        $this->assertSame(13, Cache::get('conversion:metrics:rejected:insufficient_balance'));
        $this->assertLessThan($threshold, (int) Cache::get('conversion:metrics:rejected:insufficient_balance'),
            '13 refusals must stay below the spike threshold of '.$threshold);
    }
}
