#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * PLACE BET WIRING AUDIT
 *
 * The question it answers, with evidence instead of a promise: is every wire between the Place Bet page (browser)
 * and the code behind it (server) connected at BOTH ends?
 *
 * It reads the project's source files. No database, no framework boot, no network. It checks:
 *
 *   R  every Place Bet route reaches a controller class and a method that exist, and sits behind the middleware a
 *      bet needs (login, active account, adult, current legal documents, throttle); the route file is really loaded
 *   N  every route name the page, the games list and the controllers use is declared by a route
 *   D  every id, data-attribute and class the page's JavaScript looks up is provided by the page's HTML (or created
 *      by the script itself)
 *   E  every browser event one script listens for is fired by another, and the data the listener reads from
 *      the event (the selection the player makes -> the bet slip) is data the firing script sends
 *   L  every translation key the code uses exists in every language, and the languages carry the same keys
 *   C  every config key the code reads exists
 *   P  every App\ class the Place Bet files import exists in this tree
 *   M  every class and method the Place Bet code CALLS in the rest of the project (the manifest below) exists, with
 *      a signature that takes the arguments it is called with. With vendor/autoload.php present this is real
 *      reflection; without it, a read of the class files
 *   A  every image and font the page and its stylesheet use exists
 *   V  every script the page loads and every import inside those scripts exists
 *   G  every game on the Place Bet tabs has its page, purchase route, state route, board provider, logo, and a lane
 *      declaration (a lane game that is not declared stays closed by design: that is reported, not hidden)
 *   K  every lane game declared in config/lottery_games.php has bet types the page can use (a whole-number width, a
 *      known match mode, a positive payout multiplier) and none pays at or above fair odds by mistake; PCSO 6D, when
 *      declared, offers the official prize tiers
 *
 * Statuses
 *   PASS  connected at both ends
 *   FAIL  a wire is broken
 *   EXT   the other end is a file that is not in this tree (the zip alone). In the FULL project it must resolve, so
 *         --strict turns every EXT into a FAIL
 *   WARN  connected, with a fallback or a gap you should know about (never fails the run)
 *   INFO  facts
 *
 * Run it from the project root:
 *   php tools/place-bet-wiring-audit.php              report; exit code 1 when anything FAILs
 *   php tools/place-bet-wiring-audit.php --strict     in the FULL project: anything not found is a FAIL
 *   php tools/place-bet-wiring-audit.php --verbose    list every check, not only the ones that are not PASS
 *   php tools/place-bet-wiring-audit.php --json       the same, machine readable
 *   php tools/place-bet-wiring-audit.php --all        also check every other route's controller in the project
 *   php tools/place-bet-wiring-audit.php --root=DIR   audit another tree
 *   php tools/place-bet-wiring-audit.php --list-focus the files this audit reads (its own test copies them)
 *   php tools/place-bet-wiring-audit.php --print-manifest  what the Place Bet code calls elsewhere, as JSON (its own test builds stand-ins from it)
 *
 * WHAT IT CANNOT PROVE: that a service does the right thing. It proves the wires exist and fit; the tests prove
 * behaviour.
 */
if (PHP_VERSION_ID < 80100) {
    fwrite(STDERR, "The wiring audit needs PHP 8.1 or newer.\n");
    exit(2);
}

final class WiringAudit
{
    private const PASS = 'PASS';

    private const FAIL = 'FAIL';

    private const EXT = 'EXT';

    private const WARN = 'WARN';

    private const INFO = 'INFO';

    /** Controllers whose routes are the Place Bet wires. */
    private const PLACE_BET_CONTROLLERS = ['PlaceBetGameController', 'PlaceBetGamePurchaseController', 'PlaceBetStateController', 'GameSlipController'];

    /**
     * What the Place Bet code CALLS in the rest of the project: class => members as [kind, name, arguments passed].
     * kinds: method, static, case, const, property, construct. Taken from the code, not from memory: every entry is
     * a call or a reference that exists in this tree's Place Bet files.
     *
     * @var array<string, list<array{0: string, 1: string, 2?: int|string}>>
     */
    private const MANIFEST = [
        'App\\DTOs\\LotteryGames\\DigitBetSelection' => [['construct', '__construct', 4]],
        'App\\DTOs\\LotteryGames\\GameDefinition' => [['static', 'fromConfig', 2], ['method', 'betTypeKeys', 0], ['method', 'matchModeFor', 1], ['method', 'selectionDigitsFor', 1], ['method', 'payoutMultiplierFor', 1], ['property', 'minStake'], ['property', 'maxStake']],
        'App\\Enums\\BetStatus' => [['case', 'Cancelled'], ['case', 'Refunded']],
        'App\\Enums\\BetType' => [],
        'App\\Enums\\Currency' => [['case', 'THB'], ['method', 'symbol', 0], ['method', 'format', 1]],
        'App\\Enums\\GameMatchMode' => [['case', 'Exact', 'exact'], ['case', 'AnyOrder', 'any_order'], ['case', 'Prefix', 'prefix'], ['case', 'Suffix', 'suffix']],
        'App\\Exceptions\\BetDomainException' => [],
        'App\\Exceptions\\BetPurchaseException' => [['method', 'context', 0], ['method', 'errorCode', 0]],
        'App\\Exceptions\\FinancialException' => [],
        'App\\Exceptions\\LotteryGameException' => [['static', 'unknownGame', 1], ['method', 'errorCode', 0]],
        'App\\Http\\Controllers\\Api\\V1\\Concerns\\RendersGameResponses' => [['method', 'gameError', 1], ['method', 'gameSuccess', 4]],
        'App\\Http\\Controllers\\Controller' => [],
        'App\\Http\\Controllers\\Web\\PlayerWebController' => [['method', 'betSlip', 1]],
        'App\\Http\\Responses\\ApiResponse' => [['static', 'error', 4]],
        'App\\Http\\Support\\GameErrorStatus' => [['static', 'for', 1], ['static', 'codes', 0]],
        'App\\Models\\Bet' => [['static', 'query', 0]],
        'App\\Models\\Draw' => [['method', 'getKey', 0]],
        'App\\Models\\GameResultImport' => [['const', 'STATUS_PUBLISHED']],
        'App\\Models\\User' => [],
        'App\\Models\\Wallet' => [['method', 'getAvailableBalance', 0]],
        'App\\Services\\Betting\\BetAmountService' => [['method', 'currency', 0]],
        'App\\Services\\Betting\\BetPurchaseWalletService' => [['method', 'resolveWallet', 2], ['method', 'assertBettingWallet', 1]],
        'App\\Services\\Finance\\Money' => [['static', 'of', 2], ['method', 'format', 0]],
        'App\\Services\\Lottery\\PcsoLotteryService' => [['method', 'latestResult', 0]],
        'App\\Services\\LotteryGames\\GameAvailabilityService' => [['method', 'capability', 1]],
        'App\\Services\\LotteryGames\\GameBetPlacementService' => [['method', 'place', 4], ['method', 'quote', 7]],
        'App\\Services\\LotteryGames\\GameRegistry' => [['method', 'codes', 0], ['method', 'declares', 1], ['method', 'definition', 1]],
        'App\\Services\\LotteryGames\\GameResultIngestionService' => [['method', 'recent', 2]],
        'App\\Services\\LotteryGames\\UpcomingDrawsService' => [['method', 'drawForPlacement', 1]],
    ];

    /** Manifest classes that are not plain classes. */
    private const MANIFEST_TYPES = [
        'App\\Enums\\BetStatus' => 'enum',
        'App\\Enums\\BetType' => 'enum',
        'App\\Enums\\Currency' => 'enum',
        'App\\Enums\\GameMatchMode' => 'enum',
        'App\\Http\\Controllers\\Api\\V1\\Concerns\\RendersGameResponses' => 'trait',
    ];

    /** @var list<array{section: string, status: string, what: string, detail: string}> */
    private array $rows = [];

    /** @var array<string, string|null> */
    private array $cache = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $routeTable = [];

    private ?bool $autoloaded = null;

    public function __construct(
        private readonly string $root,
        private readonly bool $strict,
        private readonly bool $all,
    ) {}

    /**
     * @return list<array{section: string, status: string, what: string, detail: string}>
     */
    public function run(): array
    {
        $this->rows = [];

        $this->sectionRoutes();
        $this->sectionRouteNames();
        $this->sectionDom();
        $this->sectionEvents();
        $this->sectionEventDetails();
        $this->sectionLang();
        $this->sectionConfig();
        $this->sectionClasses();
        $this->sectionManifest();
        $this->sectionAssets();
        $this->sectionVite();
        $this->sectionGames();
        $this->sectionDeclarations();

        return $this->rows;
    }

    /**
     * What the Place Bet code calls elsewhere in the project, with the kind of each class.
     *
     * @return array<string, array{type: string, members: list<array{0: string, 1: string, 2?: int|string}>}>
     */
    public static function manifest(): array
    {
        $out = [];

        foreach (self::MANIFEST as $fqcn => $members) {
            $out[$fqcn] = ['type' => self::MANIFEST_TYPES[$fqcn] ?? 'class', 'members' => $members];
        }

        return $out;
    }

    /**
     * The files this audit reads, one per line.
     *
     * @return list<string>
     */
    public function focusFiles(): array
    {
        $focus = $this->focus();
        $files = array_merge($focus['php'], $focus['blade'], $focus['js'], $focus['lang'], $this->files('routes', '.php'));

        foreach (['config/lottery_games.php', 'config/lottery.php', 'resources/css/place-bet-gold.css', 'app/Http/Controllers/Web/PlayerWebController.php'] as $file) {
            if ($this->has($file)) {
                $files[] = $file;
            }
        }

        foreach (['public/images/gd', 'resources/fonts/roboto'] as $dir) {
            foreach ($this->files($dir, '') as $file) {
                $files[] = $file;
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    // ------------------------------------------------------------------------------------------------------------
    // R  routes -> controllers -> methods, middleware, the route file being loaded
    // ------------------------------------------------------------------------------------------------------------

    private function sectionRoutes(): void
    {
        foreach ($this->files('routes', '.php') as $file) {
            $this->routeTable[$file] = $this->parseRoutes($file);
        }

        $relevant = 0;
        $others = ['total' => 0, 'present' => 0, 'missing' => []];

        foreach ($this->routeTable as $file => $statements) {
            foreach ($statements as $route) {
                if (! $this->isPlaceBetRoute($route)) {
                    $this->checkOtherRoute($route, $others);

                    continue;
                }

                $relevant++;
                $this->checkRoute('R', $route);
            }
        }

        if ($relevant === 0) {
            $this->add('R', self::FAIL, 'Place Bet routes', 'no Place Bet route was found in routes/*.php');
        }

        if ($others['total'] > 0) {
            $this->summariseOtherRoutes($others);
        }

        $this->checkRouteFileLoaded();
    }

    /**
     * @param  array<string, mixed>  $route
     */
    private function isPlaceBetRoute(array $route): bool
    {
        $controller = $route['controller'] === null ? '' : $this->short((string) $route['controller']);
        $name = (string) ($route['name'] ?? '');

        return in_array($controller, self::PLACE_BET_CONTROLLERS, true)
            || str_starts_with($name, 'player.bet')
            || str_contains((string) $route['uri'], 'bet-state')
            || ($controller === 'BetPurchaseController' && str_contains((string) $route['file'], 'web.php'));
    }

    /**
     * @param  array<string, mixed>  $route
     */
    private function checkRoute(string $section, array $route): void
    {
        $label = strtoupper((string) $route['verb']).' /'.ltrim((string) $route['uri'], '/');
        $middleware = implode(', ', (array) $route['middleware']);
        $target = $route['controller'] === null ? 'closure' : $this->short((string) $route['controller']).'@'.$route['method'];
        $what = $label.' → '.$target.($route['name'] !== null ? '  ['.$route['name'].']' : '');

        if ($route['controller'] === null) {
            $this->add($section, self::INFO, $what, 'handled by a closure; nothing to resolve');

            return;
        }

        $fqcn = (string) $route['controller'];
        $file = $this->classFile($fqcn);
        $loaded = $this->autoloaded() && class_exists($fqcn);

        if ($file === null && ! $loaded) {
            $this->add($section, $this->missing(), $what, 'controller '.$route['controller'].' is not in this tree');

            return;
        }

        $hasMethod = ($loaded && method_exists($fqcn, (string) $route['method']))
            || ($file !== null && preg_match('~function\s+'.preg_quote((string) $route['method'], '~').'\s*\(~', $this->read($file) ?? '') === 1);

        if (! $hasMethod) {
            $this->add($section, self::FAIL, $what, 'controller '.($file ?? $fqcn).' has no method '.$route['method'].'()');

            return;
        }

        $problems = $this->middlewareProblems($route);

        if ($problems !== []) {
            $this->add($section, self::FAIL, $what, 'missing middleware: '.implode(', ', $problems).' (has: '.$middleware.')');

            return;
        }

        $this->add($section, self::PASS, $what, 'controller and method exist; middleware: '.$middleware);
    }

    /**
     * The middleware a route that takes or reads bets must be behind.
     *
     * @param  array<string, mixed>  $route
     * @return list<string>
     */
    private function middlewareProblems(array $route): array
    {
        $have = (array) $route['middleware'];
        $name = (string) ($route['name'] ?? '');
        $controller = $route['controller'] === null ? '' : $this->short((string) $route['controller']);
        $need = [];

        if (str_ends_with((string) $route['file'], 'api.php') && $controller === 'GameSlipController') {
            $need = ['auth:sanctum'];
        } elseif ($name === 'player.bet.game.purchase') {
            $need = ['auth', 'active', 'adult', 'legal.current'];
        } elseif (str_starts_with($name, 'player.bet')) {
            $need = ['auth'];
        }

        $missing = [];

        foreach ($need as $middleware) {
            if (! in_array($middleware, $have, true)) {
                $missing[] = $middleware;
            }
        }

        if ($name === 'player.bet.game.purchase' && count(array_filter($have, static fn (string $m): bool => str_starts_with($m, 'throttle:'))) === 0) {
            $missing[] = 'throttle:*';
        }

        return $missing;
    }

    /**
     * @param  array<string, mixed>  $route
     * @param  array{total: int, present: int, missing: list<string>}  $others
     */
    private function checkOtherRoute(array $route, array &$others): void
    {
        if ($route['controller'] === null) {
            return;
        }

        $others['total']++;

        $fqcn = (string) $route['controller'];
        $file = $this->classFile($fqcn);
        $loaded = $this->autoloaded() && class_exists($fqcn);

        if ($file === null && ! $loaded) {
            $others['missing'][$fqcn] = $fqcn;

            return;
        }

        $others['present']++;

        if (! $this->all && ! $this->strict) {
            return;
        }

        if ($loaded) {
            if (! method_exists($fqcn, (string) $route['method'])) {
                $this->add('R', self::FAIL, strtoupper((string) $route['verb']).' /'.ltrim((string) $route['uri'], '/').' → '.$this->short($fqcn).'@'.$route['method'], 'controller '.$fqcn.' has no method '.$route['method'].'()');
            }

            return;
        }

        $source = $this->read((string) $file) ?? '';

        if (preg_match('~function\s+'.preg_quote((string) $route['method'], '~').'\s*\(~', $source) !== 1 && ! $this->usesTraitOrParent($source)) {
            $this->add('R', self::FAIL, strtoupper((string) $route['verb']).' /'.ltrim((string) $route['uri'], '/').' → '.$this->short((string) $route['controller']).'@'.$route['method'], 'controller '.$file.' has no method '.$route['method'].'()');
        }
    }

    /**
     * @param  array{total: int, present: int, missing: array<string, string>}  $others
     */
    private function summariseOtherRoutes(array $others): void
    {
        $missing = array_values($others['missing']);
        $detail = $others['present'].' of '.$others['total'].' other routes have their controller in this tree'.($this->all || $this->strict ? ' (methods checked)' : '');

        if ($missing === []) {
            $this->add('R', self::PASS, 'all other routes of the project', $detail);

            return;
        }

        $list = implode(', ', array_map(fn (string $c): string => $this->short($c), array_slice($missing, 0, 6))).(count($missing) > 6 ? ', … +'.(count($missing) - 6).' more' : '');

        $this->add('R', $this->missing(), 'other routes of the project ('.count($missing).' controllers not in this tree)', $detail.'; not here: '.$list);
    }

    private function checkRouteFileLoaded(): void
    {
        $web = $this->read('routes/web.php');

        if ($web === null) {
            $this->add('R', $this->missing(), 'routes/web.php loads routes/place-bet-games.php inside the login group', 'routes/web.php is not in this tree');

            return;
        }

        if (! $this->has('routes/place-bet-games.php')) {
            $this->add('R', self::FAIL, 'routes/place-bet-games.php', 'the file is missing');

            return;
        }

        $src = $this->stripPhpComments($web);

        if (preg_match('~require(?:_once)?\s+(?:base_path\(\s*[\'"]routes/place-bet-games\.php[\'"]\s*\)|__DIR__\s*\.\s*[\'"]/place-bet-games\.php[\'"])~', $src, $m, PREG_OFFSET_CAPTURE) !== 1) {
            $this->add('R', self::FAIL, 'routes/web.php loads routes/place-bet-games.php', 'no require of routes/place-bet-games.php in routes/web.php: the game routes would never be registered');

            return;
        }

        $offset = (int) $m[0][1];
        $middleware = [];

        foreach ($this->routeGroups($src) as $group) {
            if ($group['start'] <= $offset && $offset < $group['end']) {
                $middleware = array_merge($middleware, $this->middlewareOf($group['header']));
            }
        }

        if (! in_array('auth', $middleware, true)) {
            $this->add('R', self::FAIL, 'routes/web.php loads routes/place-bet-games.php inside the login group', 'the require is not inside a group with the auth middleware (has: '.implode(', ', $middleware).')');

            return;
        }

        $this->add('R', self::PASS, 'routes/web.php loads routes/place-bet-games.php inside the login group', 'middleware of the group: '.implode(', ', $middleware));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseRoutes(string $rel): array
    {
        $raw = $this->read($rel);

        if ($raw === null) {
            return [];
        }

        $src = $this->stripPhpComments($raw);
        $uses = $this->useMap($src);
        $groups = $this->routeGroups($src);
        $inherited = $this->inheritedMiddleware($rel);
        $routes = [];

        if (preg_match_all('~Route::(get|post|put|patch|delete|any|options)\s*\(~', $src, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return [];
        }

        foreach ($matches[0] as $i => $hit) {
            $offset = (int) $hit[1];
            $text = substr($src, $offset, $this->statementEnd($src, $offset) - $offset);
            $uri = preg_match('~^Route::\w+\s*\(\s*([\'"])(.*?)\1~s', $text, $u) === 1 ? $u[2] : '';
            $controller = null;
            $method = null;

            if (preg_match('~^Route::\w+\s*\([^,]*,\s*\[\s*([A-Za-z0-9_\\\\]+)::class\s*,\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\]~s', $text, $h) === 1) {
                $controller = $this->resolveClass($h[1], $uses);
                $method = $h[2];
            } elseif (preg_match('~^Route::\w+\s*\([^,]*,\s*([A-Za-z0-9_\\\\]+)::class\s*[,)]~s', $text, $h) === 1) {
                $controller = $this->resolveClass($h[1], $uses);
                $method = '__invoke';
            }

            $prefix = '';
            $middleware = [];

            foreach ($groups as $group) {
                if ($group['start'] <= $offset && $offset < $group['end']) {
                    if (preg_match_all('~name\(\s*[\'"]([^\'"]*)[\'"]\s*\)~', $group['header'], $gn) > 0) {
                        $prefix .= implode('', $gn[1]);
                    }

                    $middleware = array_merge($middleware, $this->middlewareOf($group['header']));
                }
            }

            $middleware = array_merge($inherited, $middleware, $this->middlewareOf($text));
            $name = null;

            if (preg_match_all('~->name\(\s*[\'"]([^\'"]*)[\'"]\s*\)~', $text, $nm) > 0) {
                $name = $prefix.end($nm[1]);
            }

            $routes[] = [
                'file' => $rel,
                'line' => substr_count(substr($src, 0, $offset), "\n") + 1,
                'verb' => $matches[1][$i][0],
                'uri' => $uri,
                'controller' => $controller,
                'method' => $method,
                'name' => $name,
                'middleware' => array_values(array_unique($middleware)),
            ];
        }

        return $routes;
    }

    /**
     * The middleware a route file inherits from the group it is required in: routes/web.php requires
     * routes/place-bet-games.php inside its login group, so every route of that file is behind that group.
     *
     * @return list<string>
     */
    private function inheritedMiddleware(string $rel): array
    {
        $base = preg_quote(basename($rel), '~');
        $middleware = [];

        foreach ($this->files('routes', '.php') as $other) {
            $raw = $other === $rel ? null : $this->read($other);

            if ($raw === null) {
                continue;
            }

            $src = $this->stripPhpComments($raw);

            if (preg_match('~require(?:_once)?\s+(?:base_path\(\s*[\'"]routes/'.$base.'[\'"]\s*\)|__DIR__\s*\.\s*[\'"]/'.$base.'[\'"])~', $src, $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            foreach ($this->routeGroups($src) as $group) {
                if ($group['start'] <= (int) $m[0][1] && (int) $m[0][1] < $group['end']) {
                    $middleware = array_merge($middleware, $this->middlewareOf($group['header']));
                }
            }
        }

        return $middleware;
    }

    /**
     * @return list<string>
     */
    private function middlewareOf(string $text): array
    {
        $found = [];

        if (preg_match_all('~middleware\(\s*(\[[^\]]*\]|[^()]*)\)~s', $text, $blocks) > 0) {
            foreach ($blocks[1] as $block) {
                if (preg_match_all('~[\'"]([^\'"]+)[\'"]~', $block, $strings) > 0) {
                    array_push($found, ...$strings[1]);
                }

                if (preg_match_all('~([A-Za-z0-9_\\\\]+)::class~', $block, $classes) > 0) {
                    array_push($found, ...$classes[1]);
                }
            }
        }

        return $found;
    }

    /**
     * @return list<array{start: int, end: int, header: string}>
     */
    private function routeGroups(string $src): array
    {
        $groups = [];
        $offset = 0;

        while (($pos = strpos($src, '->group(', $offset)) !== false) {
            $offset = $pos + 8;
            $open = strpos($src, '{', $pos);

            if ($open === false || preg_match('~^\s*(?:static\s+)?(?:function|fn)\b~', substr($src, $pos + 8, $open - $pos - 8)) !== 1) {
                continue;
            }

            $head = strrpos(substr($src, 0, $pos), 'Route::');

            if ($head === false) {
                continue;
            }

            $groups[] = ['start' => $open, 'end' => $this->matchingBrace($src, $open), 'header' => substr($src, $head, $pos - $head)];
        }

        return $groups;
    }

    private function matchingBrace(string $src, int $open): int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($src);

        for ($i = $open; $i < $length; $i++) {
            $c = $src[$i];

            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($c === '\'' || $c === '"') {
                $quote = $c;
            } elseif ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;

                if ($depth === 0) {
                    return $i + 1;
                }
            }
        }

        return $length;
    }

    private function statementEnd(string $src, int $from): int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($src);

        for ($i = $from; $i < $length; $i++) {
            $c = $src[$i];

            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($c === '\'' || $c === '"') {
                $quote = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === ';' && $depth <= 0) {
                return $i + 1;
            }
        }

        return $length;
    }

    // ------------------------------------------------------------------------------------------------------------
    // N  route names used vs declared
    // ------------------------------------------------------------------------------------------------------------

    private function sectionRouteNames(): void
    {
        $declared = [];

        foreach ($this->routeTable as $statements) {
            foreach ($statements as $route) {
                if ($route['name'] !== null) {
                    $declared[(string) $route['name']] = true;
                }
            }
        }

        $focus = $this->focus();
        $files = array_merge($focus['php'], $focus['blade']);

        if ($this->all) {
            $files = array_merge($files, $this->files('resources/views', '.blade.php'), $this->files('app', '.php'));
            $files = array_values(array_unique($files));
        }

        $hard = [];
        $optional = [];

        foreach ($files as $file) {
            $src = $this->read($file);

            if ($src === null) {
                continue;
            }

            if (preg_match_all('~(?<![A-Za-z0-9_>])route\(\s*[\'"]([A-Za-z0-9_.\-]+)[\'"]~', $src, $m) > 0) {
                foreach ($m[1] as $name) {
                    $hard[$name][$file] = true;
                }
            }

            if (preg_match_all('~(?:Route::has\(|\$r\()\s*[\'"]([A-Za-z0-9_.\-]+)[\'"]~', $src, $m) > 0) {
                foreach ($m[1] as $name) {
                    $optional[$name][$file] = true;
                }
            }
        }

        $ok = 0;

        foreach ($hard as $name => $where) {
            if (isset($declared[$name])) {
                $ok++;
                $this->add('N', self::PASS, "route('$name')", 'declared; used in '.implode(', ', array_map('basename', array_keys($where))));

                continue;
            }

            $this->add('N', $this->missingRoute($name), "route('$name')", 'no route has this name; used in '.implode(', ', array_keys($where)));
        }

        foreach ($optional as $name => $where) {
            if (isset($declared[$name])) {
                $this->add('N', self::PASS, "optional route '$name'", 'declared; the feature behind it is on');

                continue;
            }

            if (isset($hard[$name])) {
                continue;
            }

            $this->add('N', self::WARN, "optional route '$name'", 'not declared: the code guards for this and the feature behind it is off; used in '.implode(', ', array_keys($where)));
        }

        if ($hard === [] && $optional === []) {
            $this->add('N', self::FAIL, 'route names', 'no route() call was found in the Place Bet files');
        }
    }

    private function missingRoute(string $name): string
    {
        // Routes of the rest of the project (header links, the layout) may live in route files that are not here.
        return $this->has('routes/web.php') && ! $this->strict && ! str_starts_with($name, 'player.bet') ? self::EXT : self::FAIL;
    }

    // ------------------------------------------------------------------------------------------------------------
    // D  JavaScript hooks vs the page's HTML
    // ------------------------------------------------------------------------------------------------------------

    private function sectionDom(): void
    {
        $focus = $this->focus();
        $blade = '';

        foreach (array_unique(array_merge($focus['blade'], $this->files('resources/views', '.blade.php'))) as $file) {
            $blade .= "\n".($this->read($file) ?? '');
        }

        $allJs = [];

        foreach ($this->files('resources/js', '.js') as $file) {
            $allJs[$file] = $this->stripJs($this->read($file) ?? '');
        }

        foreach ($focus['js'] as $file) {
            $js = $allJs[$file] ?? $this->stripJs($this->read($file) ?? '');
            $hooks = $this->jsHooks($js);
            $writtenElsewhere = $this->jsWithoutLookups(implode("\n", $allJs));
            $checked = 0;
            $problems = [];

            foreach ($hooks as $hook) {
                $checked++;
                $where = $this->hookStatus($hook, $blade, $writtenElsewhere);

                if ($where === 'blade' || $where === 'js') {
                    continue;
                }

                $problems[] = [$hook, $where];
            }

            if ($problems === []) {
                $this->add('D', self::PASS, basename($file), $checked.' hooks looked up; every one is provided by the page HTML or created by the script');

                continue;
            }

            foreach ($problems as [$hook, $where]) {
                if ($hook['optional']) {
                    $this->add('D', self::INFO, basename($file).': '.$hook['kind'].' '.$hook['name'], 'optional: the script reads it with a fallback and works without it (the page does not set it)');

                    continue;
                }

                $this->add('D', $where === 'layout' ? $this->missing() : self::FAIL, basename($file).': '.$hook['kind'].' '.$hook['name'], $where === 'layout' ? 'must be provided by the site layout, which is not in this tree' : 'looked up by the script but present in no Blade view and created by no script');
            }

            $this->add('D', self::INFO, basename($file), $checked.' hooks looked up, '.count($problems).' not provided by this tree\'s HTML');
        }
    }

    /**
     * @return list<array{kind: string, name: string, optional: bool}>
     */
    private function jsHooks(string $js): array
    {
        $hooks = [];
        $add = static function (string $kind, string $name, bool $optional = false) use (&$hooks): void {
            $key = $kind.'|'.$name;
            // Looked up anywhere without a fallback, it is required.
            $hooks[$key] = ['kind' => $kind, 'name' => $name, 'optional' => $optional && ($hooks[$key]['optional'] ?? true)];
        };

        if (preg_match_all('~getElementById\(\s*([\'"])([^\'"]+)\1\s*\)~', $js, $m) > 0) {
            foreach ($m[2] as $id) {
                $add('#', $id);
            }
        }

        if (preg_match_all('~(?:querySelector|querySelectorAll|closest|matches)\(\s*([\'"`])((?:(?!\1).)*)\1\s*\)~s', $js, $m) > 0) {
            foreach ($m[2] as $selector) {
                if (str_contains($selector, '${')) {
                    continue;
                }

                foreach (preg_split('~\s*,\s*~', $selector) ?: [] as $part) {
                    if (preg_match('~^meta\[~', trim($part)) === 1) {
                        $add('layout', trim($part));

                        continue;
                    }

                    if (preg_match_all('~\[\s*(data-[A-Za-z0-9_-]+)\s*(?:[\~|^$*]?=\s*(?:"[^"]*"|\'[^\']*\'|[^\]\s]*))?\s*\]~', $part, $attrs) > 0) {
                        foreach ($attrs[1] as $attribute) {
                            $add('attr', $attribute);
                        }
                    }

                    $bare = preg_replace('~\[[^\]]*\]~', '', $part) ?? $part;

                    if (preg_match_all('~#([A-Za-z_][-A-Za-z0-9_]*)~', $bare, $ids) > 0) {
                        foreach ($ids[1] as $id) {
                            $add('#', $id);
                        }
                    }

                    if (preg_match_all('~\.([A-Za-z_][-A-Za-z0-9_]*)~', $bare, $classes) > 0) {
                        foreach ($classes[1] as $class) {
                            $add('.', $class);
                        }
                    }
                }
            }
        }

        if (preg_match_all('~(getAttribute|hasAttribute)\(\s*[\'"](data-[A-Za-z0-9_-]+)[\'"]\s*\)(\s*(?:\|\||\?\?|!==|===|!=|==))?~', $js, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                // A presence test, or a read with a fallback, tolerates the attribute being absent.
                $add('attr', $hit[2], $hit[1] === 'hasAttribute' || ($hit[3] ?? '') !== '');
            }
        }

        return array_values($hooks);
    }

    /**
     * The scripts' text without the arguments of the calls that LOOK UP a hook, so that what is left is what the
     * scripts WRITE (setAttribute, classList.add, markup in strings).
     */
    private function jsWithoutLookups(string $js): string
    {
        $js = preg_replace('~(?:getElementById|querySelectorAll|querySelector|closest|matches|getAttribute|hasAttribute)\(\s*([\'"`])(?:(?!\1).)*\1\s*\)~s', '', $js) ?? $js;

        return $js;
    }

    /**
     * @param  array{kind: string, name: string, optional: bool}  $hook
     */
    private function hookStatus(array $hook, string $blade, string $writtenByScripts): string
    {
        $name = preg_quote($hook['name'], '~');

        if ($hook['kind'] === 'layout') {
            return preg_match('~<meta\s+name=["\']csrf-token["\']~', $blade) === 1 ? 'blade' : 'layout';
        }

        if ($hook['kind'] === '#') {
            if (preg_match('~\bid\s*=\s*["\']'.$name.'["\']~', $blade) === 1) {
                return 'blade';
            }
        } elseif (preg_match('~(?<![A-Za-z0-9_-])'.$name.'(?![A-Za-z0-9_-])~', $blade) === 1) {
            return 'blade';
        }

        if (preg_match('~(?<![A-Za-z0-9_-])'.$name.'(?![A-Za-z0-9_-])~', $writtenByScripts) === 1) {
            return 'js';
        }

        return 'none';
    }

    // ------------------------------------------------------------------------------------------------------------
    // E  browser events
    // ------------------------------------------------------------------------------------------------------------

    private function sectionEvents(): void
    {
        $producers = [];
        $consumers = [];

        foreach ($this->files('resources/js', '.js') as $file) {
            $js = $this->stripJs($this->read($file) ?? '');

            if (preg_match_all('~new\s+(?:Custom)?Event\(\s*[\'"]([a-z0-9_-]+:[a-z0-9:_-]+)[\'"]~', $js, $m) > 0) {
                foreach ($m[1] as $event) {
                    $producers[$event][basename($file)] = true;
                }
            }

            if (preg_match_all('~addEventListener\(\s*[\'"]([a-z0-9_-]+:[a-z0-9:_-]+)[\'"]~', $js, $m) > 0) {
                foreach ($m[1] as $event) {
                    $consumers[$event][basename($file)] = true;
                }
            }
        }

        $events = array_unique(array_merge(array_keys($producers), array_keys($consumers)));
        sort($events);

        foreach ($events as $event) {
            $from = isset($producers[$event]) ? implode(', ', array_keys($producers[$event])) : null;
            $to = isset($consumers[$event]) ? implode(', ', array_keys($consumers[$event])) : null;

            if ($from !== null && $to !== null) {
                $this->add('E', self::PASS, $event, 'fired by '.$from.'; heard by '.$to);
            } elseif ($to !== null) {
                $this->add('E', $this->missing(), $event, 'heard by '.$to.' but fired by no script in this tree (the firing script is a file that is not here)');
            } else {
                $this->add('E', self::INFO, $event, 'fired by '.$from.'; nothing in this tree listens (the site layout may)');
            }
        }

        if ($events === []) {
            $this->add('E', self::FAIL, 'browser events', 'no event found in resources/js');
        }
    }

    /**
     * The data of an event: what a listener READS from event.detail must be what the script that fires the event
     * SENDS (the keys the listener writes back, such as `accepted`, are its own answer and are not expected from
     * the sender). Read with a fallback (`detail.x || ''`) it is optional.
     */
    private function sectionEventDetails(): void
    {
        $scripts = [];

        foreach ($this->files('resources/js', '.js') as $file) {
            $scripts[$file] = $this->stripJs($this->read($file) ?? '');
        }

        $listeners = [];
        $producers = [];

        foreach ($scripts as $file => $js) {
            if (preg_match_all('~addEventListener\(\s*[\'"]([a-z0-9_-]+:[a-z0-9:_-]+)[\'"]\s*,\s*(?:function\s*\(\s*(\w+)\s*\)|\(\s*(\w+)\s*\)\s*=>|(\w+)\s*=>)\s*\{~', $js, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches as $hit) {
                    $group = static fn (int $i): string => isset($hit[$i]) && $hit[$i][1] >= 0 ? $hit[$i][0] : '';
                    $parameter = $group(2) !== '' ? $group(2) : ($group(3) !== '' ? $group(3) : $group(4));
                    $open = (int) $hit[0][1] + strlen($hit[0][0]) - 1;
                    $body = substr($js, $open, $this->matchingBrace($js, $open) - $open);
                    [$reads, $writes] = $this->detailAccess($body, $parameter);

                    if ($reads !== []) {
                        $listeners[$group(1)][] = ['file' => $file, 'reads' => $reads, 'writes' => $writes];
                    }
                }
            }

            if (preg_match_all('~new\s+CustomEvent\(\s*[\'"]([a-z0-9_-]+:[a-z0-9:_-]+)[\'"]~', $js, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches as $hit) {
                    $open = strpos($js, '(', (int) $hit[0][1]);
                    $call = substr($js, (int) $open, $this->matchingParen($js, (int) $open) - (int) $open);
                    $producers[$hit[1][0]][] = ['file' => $file, 'keys' => $this->detailKeysOfCall($call)];
                }
            }
        }

        foreach ($listeners as $event => $heard) {
            foreach ($heard as $listener) {
                $needed = array_values(array_diff($listener['reads'], $listener['writes']));
                $label = $event.': '.basename($listener['file']).' reads detail.'.implode(', detail.', $needed);

                if (! isset($producers[$event])) {
                    $this->add('E', $this->missing(), $label, 'no script in this tree fires this event, so the data it must carry cannot be compared (the firing script is a file that is not here)');

                    continue;
                }

                foreach ($producers[$event] as $producer) {
                    if ($producer['keys'] === null) {
                        $this->add('E', self::WARN, $label, basename($producer['file']).' builds the event data in a way this audit cannot read (not an object literal); compare by hand');

                        continue;
                    }

                    $missing = array_values(array_diff($needed, $producer['keys']));

                    if ($missing === []) {
                        $this->add('E', self::PASS, $label, basename($producer['file']).' sends '.implode(', ', $producer['keys']));
                    } else {
                        $this->add('E', self::FAIL, $label, basename($producer['file']).' never sends: '.implode(', ', $missing).' (it sends '.($producer['keys'] === [] ? 'no data' : implode(', ', $producer['keys'])).')');
                    }
                }
            }
        }
    }

    /**
     * What a listener body reads from, and writes to, event.detail.
     *
     * @return array{0: list<string>, 1: list<string>} [reads without a fallback, writes]
     */
    private function detailAccess(string $body, string $parameter): array
    {
        $bases = [preg_quote($parameter, '~').'\.detail'];

        if ($parameter !== '' && preg_match_all('~(?:var|let|const)\s+(\w+)\s*=\s*'.preg_quote($parameter, '~').'\.detail\b~', $body, $aliases) > 0) {
            foreach ($aliases[1] as $alias) {
                $bases[] = '(?<![\w.])'.preg_quote($alias, '~');
            }
        }

        $reads = [];
        $optional = [];
        $writes = [];

        foreach ($bases as $base) {
            if (preg_match_all('~'.$base.'\.(\w+)(\s*=(?!=)|\s*(?:\|\||\?\?))?~', $body, $hits, PREG_SET_ORDER) === 0) {
                continue;
            }

            foreach ($hits as $hit) {
                $tail = trim($hit[2] ?? '');

                if ($tail === '=') {
                    $writes[$hit[1]] = true;
                } elseif ($tail !== '') {
                    $optional[$hit[1]] = true;
                } else {
                    $reads[$hit[1]] = true;
                }
            }
        }

        return [array_keys($reads), array_keys($writes)];
    }

    /**
     * The keys of the object literal given as `detail:` in a `new CustomEvent(...)` call: [] when there is no
     * detail, null when it is not an object literal this audit can read.
     *
     * @return list<string>|null
     */
    private function detailKeysOfCall(string $call): ?array
    {
        if (preg_match('~\bdetail\s*:\s*~', $call, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return [];
        }

        $start = (int) $m[0][1] + strlen($m[0][0]);

        if (! isset($call[$start]) || $call[$start] !== '{') {
            return null;
        }

        $literal = substr($call, $start, $this->matchingBrace($call, $start) - $start);
        $inner = substr($literal, 1, -1);
        $keys = [];

        foreach ($this->splitTopLevel($inner) as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            if (str_starts_with($entry, '...')) {
                return null;
            }

            if (preg_match('~^([\'"]?)([A-Za-z_$][\w$]*)\1\s*:~', $entry, $k) === 1 || preg_match('~^([A-Za-z_$][\w$]*)\s*\(~', $entry, $k) === 1) {
                $keys[] = $k[2] ?? $k[1];
            } elseif (preg_match('~^[A-Za-z_$][\w$]*$~', $entry) === 1) {
                $keys[] = $entry;
            } else {
                return null;
            }
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function splitTopLevel(string $text): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $current = '';
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];

            if ($quote !== null) {
                $current .= $c;

                if ($c === '\\' && $i + 1 < $length) {
                    $current .= $text[++$i];
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($c === '\'' || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';

                continue;
            }

            $current .= $c;
        }

        $parts[] = $current;

        return $parts;
    }

    private function matchingParen(string $src, int $open): int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($src);

        for ($i = $open; $i < $length; $i++) {
            $c = $src[$i];

            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($c === '\'' || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;

                if ($depth === 0) {
                    return $i + 1;
                }
            }
        }

        return $length;
    }

    // ------------------------------------------------------------------------------------------------------------
    // L  translations
    // ------------------------------------------------------------------------------------------------------------

    private function sectionLang(): void
    {
        $locales = [];

        foreach ($this->focus()['lang'] as $file) {
            $locale = basename(dirname($file));
            $loaded = $this->loadArray($file);

            if (! is_array($loaded)) {
                $this->add('L', self::FAIL, $file, 'does not load as a PHP array');

                continue;
            }

            $locales[$locale] = $loaded;
        }

        if (count($locales) < 2) {
            $this->add('L', self::FAIL, 'placebet translations', 'fewer than two languages found under lang/*/placebet.php');

            return;
        }

        $reference = array_keys($locales['en'] ?? reset($locales));

        foreach ($locales as $locale => $strings) {
            $missing = array_diff($reference, array_keys($strings));
            $extra = array_diff(array_keys($strings), $reference);

            if ($missing === [] && $extra === []) {
                $this->add('L', self::PASS, "lang/$locale/placebet.php", count($strings).' keys; the same keys as the reference language');

                continue;
            }

            $this->add('L', self::FAIL, "lang/$locale/placebet.php", ($missing !== [] ? 'missing: '.implode(', ', $missing).'. ' : '').($extra !== [] ? 'not in the reference: '.implode(', ', $extra).'.' : ''));
        }

        $used = $this->usedLangKeys();
        $unknown = array_diff(array_keys($used), $reference);

        if ($unknown === []) {
            $this->add('L', self::PASS, 'placebet.* keys used by the code', count($used).' keys used; every one exists in every language');
        } else {
            foreach ($unknown as $key) {
                $this->add('L', self::FAIL, "placebet.$key", 'used in '.implode(', ', array_keys($used[$key])).' but defined in no language file');
            }
        }

        $this->checkClosedReasons($reference);
        $this->checkLaneRefusals($reference);
    }

    /**
     * @return array<string, array<string, true>>
     */
    private function usedLangKeys(): array
    {
        $focus = $this->focus();
        $used = [];

        foreach (array_merge($focus['php'], $focus['blade']) as $file) {
            $src = $this->read($file);

            if ($src === null) {
                continue;
            }

            $patterns = ['~[\'"]placebet\.([A-Za-z0-9_.]+)[\'"]~'];

            if (str_ends_with($file, '.blade.php')) {
                $patterns[] = '~\$t\(\s*[\'"]([A-Za-z0-9_.]+)[\'"]~';
            }

            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $src, $m) > 0) {
                    foreach ($m[1] as $key) {
                        if (! str_ends_with($key, '_') && ! str_ends_with($key, '.')) {
                            $used[$key][$file] = true;
                        }
                    }
                }
            }
        }

        return $used;
    }

    /**
     * @param  list<string>  $keys
     */
    private function checkClosedReasons(array $keys): void
    {
        $reasons = [];

        foreach ($this->focus()['php'] as $file) {
            $src = $this->read($file);

            if ($src !== null && preg_match_all('~(?:closedReason\'\s*=>|_REASON\s*=|\$reason\s*=)\s*[\'"]([a-z0-9_]+)[\'"]~', $src, $m) > 0) {
                foreach ($m[1] as $reason) {
                    $reasons[$reason] = $file;
                }
            }
        }

        $missing = [];

        foreach ($reasons as $reason => $file) {
            $key = $reason === 'preview' ? 'preview_notice' : 'closed_'.$reason;

            if (! in_array($key, $keys, true)) {
                $missing[] = $key.' (reason "'.$reason.'" in '.basename($file).')';
            }
        }

        if ($missing === []) {
            $this->add('L', self::PASS, 'closed reasons the code names', count($reasons).' reasons; each has a player sentence in every language');
        } else {
            $this->add('L', self::FAIL, 'closed reasons the code names', 'no sentence for: '.implode('; ', $missing));
        }

        $gate = $this->read('app/Services/LotteryGames/GameAvailabilityService.php');

        if ($gate === null) {
            $this->add('L', self::EXT, 'closed reasons of the lane gates', 'GameAvailabilityService is not in this tree, so its reasons cannot be listed');

            return;
        }

        $laneReasons = [];

        if (preg_match_all('~[\'"]((?:game_|real_money|legal_)[a-z0-9_]*)[\'"]~', $gate, $m) > 0) {
            $laneReasons = array_values(array_unique($m[1]));
        }

        $noSentence = array_values(array_filter($laneReasons, static fn (string $r): bool => ! in_array('closed_'.$r, $keys, true)));

        $this->add('L', $noSentence === [] ? self::PASS : self::WARN, 'closed reasons of the lane gates', $noSentence === []
            ? count($laneReasons).' reasons found in GameAvailabilityService; each has a player sentence'
            : count($noSentence).' of '.count($laneReasons).' lane reasons have no dedicated sentence and fall back to the generic one: '.implode(', ', $noSentence));
    }

    /**
     * @param  list<string>  $keys
     */
    private function checkLaneRefusals(array $keys): void
    {
        if (! $this->autoloaded()) {
            $this->add('L', self::EXT, 'lane refusal codes', 'needs the full project (vendor/autoload.php) to list GameErrorStatus::codes()');

            return;
        }

        if (! class_exists('App\\Http\\Support\\GameErrorStatus') || ! method_exists('App\\Http\\Support\\GameErrorStatus', 'codes')) {
            $this->add('L', self::FAIL, 'lane refusal codes', 'App\\Http\\Support\\GameErrorStatus::codes() does not exist');

            return;
        }

        // Named in a variable: the class is the project's, not this script's, so it is called, never imported.
        $status = 'App\\Http\\Support\\GameErrorStatus';
        $codes = $status::codes();

        if (! is_array($codes)) {
            $this->add('L', self::FAIL, 'lane refusal codes', 'GameErrorStatus::codes() did not return a list');

            return;
        }

        $shown = ['game_number_invalid', 'stake_not_positive', 'stake_below_minimum', 'stake_above_maximum'];
        $without = [];

        foreach ($codes as $code) {
            if (! in_array($code, $shown, true) && ! in_array('refusal_'.$code, $keys, true)) {
                $without[] = $code;
            }
        }

        $this->add('L', $without === [] ? self::PASS : self::WARN, 'lane refusal codes', $without === []
            ? count($codes).' codes; each is shown as written or has a player sentence'
            : count($without).' of '.count($codes).' lane refusals fall back to the generic "slip refused" sentence: '.implode(', ', $without));
    }

    // ------------------------------------------------------------------------------------------------------------
    // C  config keys
    // ------------------------------------------------------------------------------------------------------------

    private function sectionConfig(): void
    {
        $config = $this->loadArray('config/place_bet.php');

        if (! is_array($config)) {
            $this->add('C', self::FAIL, 'config/place_bet.php', 'is missing or does not load as a PHP array');

            return;
        }

        $focus = $this->focus();
        $used = [];

        foreach (array_merge($focus['php'], $focus['blade']) as $file) {
            $src = $this->read($file);

            if ($src !== null && preg_match_all('~config\(\s*[\'"]place_bet\.([A-Za-z0-9_]+)~', $src, $m) > 0) {
                foreach ($m[1] as $key) {
                    $used[$key][$file] = true;
                }
            }
        }

        foreach ($used as $key => $where) {
            $this->add('C', array_key_exists($key, $config) ? self::PASS : self::FAIL, "config('place_bet.$key')", array_key_exists($key, $config) ? 'defined in config/place_bet.php' : 'not defined in config/place_bet.php; used in '.implode(', ', array_keys($where)));
        }

        if ($used === []) {
            $this->add('C', self::INFO, 'config', 'no place_bet.* config key is read');
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // P  imported classes
    // ------------------------------------------------------------------------------------------------------------

    private function sectionClasses(): void
    {
        $focus = $this->focus();
        $seen = [];

        foreach (array_merge($focus['php'], $focus['blade']) as $file) {
            $src = $this->read($file);

            if ($src === null) {
                continue;
            }

            $src = str_ends_with($file, '.blade.php') ? $src : $this->stripPhpComments($src);
            $found = [];

            if (preg_match_all('~^\s*use\s+(App\\\\[A-Za-z0-9_\\\\]+)(?:\s+as\s+[A-Za-z0-9_]+)?\s*;~m', $src, $m) > 0) {
                array_push($found, ...$m[1]);
            }

            if (preg_match_all('~(?<![A-Za-z0-9_])\\\\(App\\\\[A-Za-z0-9_\\\\]+)~', $src, $m) > 0) {
                array_push($found, ...$m[1]);
            }

            if (preg_match_all('~[\'"]\\\\?(App\\\\[A-Za-z0-9_\\\\]+)::class~', $src, $m) > 0) {
                array_push($found, ...$m[1]);
            }

            foreach ($found as $fqcn) {
                $seen[rtrim($fqcn, '\\')][$file] = true;
            }
        }

        $inTree = 0;
        $outside = [];

        foreach ($seen as $fqcn => $where) {
            if ($this->classFile($fqcn) !== null) {
                $inTree++;

                continue;
            }

            if (isset(self::MANIFEST[$fqcn])) {
                continue; // checked member by member in section M
            }

            $outside[$fqcn] = array_keys($where);
        }

        $this->add('P', self::PASS, 'imports that resolve inside this tree', $inTree.' App\\ classes imported by the Place Bet files are files of this tree');
        $this->add('P', self::PASS, 'imports listed in the manifest', count(array_intersect_key($seen, self::MANIFEST)).' App\\ classes are checked member by member in section M');

        foreach ($outside as $fqcn => $where) {
            $this->add('P', $this->missing(), $fqcn, 'imported by '.implode(', ', array_map('basename', $where)).' but not in this tree and not in the manifest');
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // M  the manifest: what the Place Bet code calls elsewhere in the project
    // ------------------------------------------------------------------------------------------------------------

    private function sectionManifest(): void
    {
        $reflect = $this->autoloaded();

        $absent = [];

        foreach (self::MANIFEST as $fqcn => $members) {
            $short = $this->short($fqcn);
            $file = $this->classFile($fqcn);
            $exists = $reflect
                ? (class_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn) || enum_exists($fqcn))
                : $file !== null;

            if (! $exists) {
                if ($reflect) {
                    $this->add('M', self::FAIL, $short, $fqcn.' does not exist (autoloader loaded)');
                } else {
                    $absent[] = $short;
                }

                continue;
            }

            $problems = [];

            foreach ($members as $member) {
                $problem = $reflect ? $this->reflectMember($fqcn, $member) : $this->readMember((string) $file, $member);

                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }

            if ($problems === []) {
                $this->add('M', self::PASS, $short, count($members) === 0 ? 'exists' : count($members).' members used by the Place Bet code exist'.($reflect ? ' (reflection)' : ' (file read)'));
            } else {
                $this->add('M', self::FAIL, $short, implode('; ', $problems));
            }
        }

        if ($absent !== []) {
            $this->add('M', $this->missing(), count($absent).' of '.count(self::MANIFEST).' classes the Place Bet code calls are not in this tree', 'they are part of the rest of your project: '.implode(', ', $absent).'. In the full project this becomes real reflection (vendor/autoload.php) and each one must exist with the signature the Place Bet code calls.');
        }
    }

    /**
     * @param  array{0: string, 1: string, 2?: int|string}  $member
     */
    private function reflectMember(string $fqcn, array $member): ?string
    {
        [$kind, $name] = $member;
        $given = is_int($member[2] ?? null) ? $member[2] : 0;

        switch ($kind) {
            case 'case':
                if (! enum_exists($fqcn) || ! defined($fqcn.'::'.$name)) {
                    return "no enum case $name";
                }

                $expected = $member[2] ?? null;

                if (is_string($expected)) {
                    $case = constant($fqcn.'::'.$name);

                    return $case instanceof BackedEnum && $case->value === $expected ? null : "enum case $name is not backed by '$expected'";
                }

                return null;
            case 'const':
                return defined($fqcn.'::'.$name) ? null : "no constant $name";
            case 'property':
                return property_exists($fqcn, $name) || method_exists($fqcn, '__get') ? null : "no property \$$name";
            case 'construct':
                $constructor = (new ReflectionClass($fqcn))->getConstructor();

                return $constructor !== null && $this->arityFits($constructor, $given) ? null : "constructor does not take $given arguments";
            default:
                if (! method_exists($fqcn, $name)) {
                    return "no method $name()";
                }

                $method = new ReflectionMethod($fqcn, $name);

                if ($kind === 'static' && ! $method->isStatic()) {
                    return "$name() is not static";
                }

                return $this->arityFits($method, $given) ? null : "$name() does not take $given arguments (needs ".$method->getNumberOfRequiredParameters().' to '.$method->getNumberOfParameters().')';
        }
    }

    private function arityFits(ReflectionFunctionAbstract $function, int $given): bool
    {
        return $given >= $function->getNumberOfRequiredParameters() && ($function->isVariadic() || $given <= $function->getNumberOfParameters());
    }

    /**
     * @param  array{0: string, 1: string, 2?: int|string}  $member
     */
    private function readMember(string $file, array $member): ?string
    {
        $src = $this->stripPhpComments($this->read($file) ?? '');
        [$kind, $name] = $member;
        $inherits = preg_match('~\b(?:extends|use)\s+[A-Za-z\\\\]+~', $src) === 1;

        switch ($kind) {
            case 'case':
                return preg_match('~\bcase\s+'.preg_quote($name, '~').'\b~', $src) === 1 ? null : "no enum case $name";
            case 'const':
                return preg_match('~\bconst\s+'.preg_quote($name, '~').'\b~', $src) === 1 || $inherits ? null : "no constant $name";
            case 'property':
                return preg_match('~\$'.preg_quote($name, '~').'\b~', $src) === 1 || $inherits ? null : "no property \$$name";
            case 'construct':
                return preg_match('~function\s+__construct\s*\(~', $src) === 1 || $inherits ? null : 'no constructor';
            default:
                if (preg_match('~function\s+'.preg_quote($name, '~').'\s*\(~', $src) === 1) {
                    return null;
                }

                return $inherits ? null : "no method $name()";
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // A  assets, V  scripts and imports
    // ------------------------------------------------------------------------------------------------------------

    private function sectionAssets(): void
    {
        $focus = $this->focus();
        $assets = [];

        foreach (array_merge($focus['blade'], $focus['php']) as $file) {
            $src = $this->read($file);

            if ($src !== null && preg_match_all('~asset\(\s*[\'"]([^\'"]+)[\'"]\s*\)~', $src, $m) > 0) {
                foreach ($m[1] as $path) {
                    $assets['public/'.ltrim($path, '/')] = $file;
                }
            }
        }

        $games = $this->read('app/Support/PlaceBet/Games.php');

        if ($games !== null && preg_match_all('~\'logo\'\s*=>\s*\'([^\']+)\'~', $games, $m) > 0) {
            foreach ($m[1] as $logo) {
                $assets['public/images/gd/'.$logo] = 'Games.php';
            }
        }

        $missing = [];

        foreach ($assets as $path => $file) {
            if (! $this->has($path)) {
                $missing[] = $path.' (used by '.basename($file).')';
            }
        }

        $this->add('A', $missing === [] ? self::PASS : self::FAIL, 'images used by the page and the games list', $missing === [] ? count($assets).' files referenced; every one exists' : 'missing: '.implode('; ', $missing));

        $css = $this->read('resources/css/place-bet-gold.css');

        if ($css === null) {
            $this->add('A', self::FAIL, 'resources/css/place-bet-gold.css', 'is missing');

            return;
        }

        $urls = preg_match_all('~url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)~', $css, $m) > 0 ? array_values(array_unique($m[1])) : [];
        $missing = [];

        foreach ($urls as $url) {
            if (str_starts_with($url, 'data:') || str_starts_with($url, 'http')) {
                continue;
            }

            $target = $this->normalizePath('resources/css/'.$url);

            if (! $this->has($target)) {
                $missing[] = $url;
            }
        }

        $this->add('A', $missing === [] ? self::PASS : self::FAIL, 'files the stylesheet loads (fonts)', $missing === [] ? count($urls).' url() references; every file exists' : 'missing: '.implode(', ', $missing));
    }

    private function sectionVite(): void
    {
        $page = $this->read('resources/views/player/bet.blade.php');

        if ($page === null) {
            $this->add('V', self::FAIL, 'resources/views/player/bet.blade.php', 'is missing');

            return;
        }

        $entries = [];

        if (preg_match('~@vite\(\s*\[(.*?)\]\s*\)~s', $page, $m) === 1 && preg_match_all('~[\'"]([^\'"]+)[\'"]~', $m[1], $paths) > 0) {
            $entries = $paths[1];
        }

        if ($entries === []) {
            $this->add('V', self::FAIL, '@vite entries of the page', 'none found in bet.blade.php');
        }

        foreach ($entries as $entry) {
            $this->add('V', $this->has($entry) ? self::PASS : $this->missing(), "@vite('$entry')", $this->has($entry) ? 'the file exists' : 'the file is not in this tree (it is a script of the site that this page loads)');
        }

        foreach ($this->focus()['js'] as $file) {
            $src = $this->stripJs($this->read($file) ?? '');

            if (preg_match_all('~import\s+(?:[^\'";]*?\bfrom\s+)?[\'"](\.{1,2}/[^\'"]+)[\'"]~', $src, $m) === 0) {
                continue;
            }

            foreach ($m[1] as $import) {
                $target = $this->normalizePath(dirname($file).'/'.$import);

                $this->add('V', $this->has($target) ? self::PASS : self::FAIL, basename($file)." imports '$import'", $this->has($target) ? 'resolves to '.$target : 'no file at '.$target);
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // G  every game on the tabs
    // ------------------------------------------------------------------------------------------------------------

    private function sectionGames(): void
    {
        $games = $this->read('app/Support/PlaceBet/Games.php');

        if ($games === null) {
            $this->add('G', self::FAIL, 'app/Support/PlaceBet/Games.php', 'is missing');

            return;
        }

        $uses = $this->useMap($this->stripPhpComments($games));

        if (preg_match_all('~\'([a-z0-9-]+)\'\s*=>\s*\[\'name\'\s*=>\s*\'([^\']+)\',\s*\'logo\'\s*=>\s*\'([^\']+)\',[^\]]*?\'lottery_game\'\s*=>\s*(null|\'[^\']+\'),\s*\'provider\'\s*=>\s*(null|[A-Za-z0-9_]+::class)\]~', $games, $m, PREG_SET_ORDER) === 0) {
            $this->add('G', self::FAIL, 'games list', 'no game entry could be read from Games.php');

            return;
        }

        $routeNames = [];

        foreach ($this->routeTable as $statements) {
            foreach ($statements as $route) {
                if ($route['name'] !== null) {
                    $routeNames[(string) $route['name']] = true;
                }
            }
        }

        $lane = $this->read('config/lottery_games.php');

        foreach ($m as [, $slug, $name, $logo, $code, $provider]) {
            $problems = [];
            $notes = [];

            if (! $this->has('public/images/gd/'.$logo)) {
                $problems[] = 'logo '.$logo.' is missing';
            }

            foreach (['player.bet', 'player.bet.game', 'player.bet.game.type', 'player.bet.game.purchase', 'player.bet.game.state'] as $routeName) {
                if (! isset($routeNames[$routeName])) {
                    $problems[] = 'no route named '.$routeName;
                }
            }

            if ($provider === 'null') {
                if ($slug !== 'glo-l6') {
                    $problems[] = 'no board provider';
                } else {
                    $notes[] = 'served by the existing player.bet controller';
                }
            } else {
                $class = $this->resolveClass(substr($provider, 0, -7), $uses);
                $file = $class === null ? null : $this->classFile($class);

                if ($file === null) {
                    $problems[] = 'board provider '.$provider.' does not exist';
                } elseif (! $this->implementsBoard($file)) {
                    $problems[] = 'board provider '.$provider.' does not implement PlaceBetBoardProvider';
                } else {
                    $notes[] = 'board '.$this->short((string) $class);
                }
            }

            $laneStatus = null;

            if ($code !== 'null') {
                $laneCode = trim($code, '\'');

                if ($lane === null) {
                    $laneStatus = [$this->missing(), 'lane game '.$laneCode.': config/lottery_games.php is not in this tree'];
                } elseif (str_contains($lane, "'".$laneCode."'") || str_contains($lane, '"'.$laneCode.'"')) {
                    $notes[] = 'lane game '.$laneCode.' is declared';
                } else {
                    $laneStatus = [self::WARN, 'lane game '.$laneCode.' is NOT declared in config/lottery_games.php: the page exists and stays closed (by design) until it is'];
                }
            }

            $this->add('G', $problems === [] ? self::PASS : self::FAIL, $name.' ('.$slug.')', $problems === [] ? 'page, purchase and state routes, logo and board are connected; '.implode('; ', $notes) : implode('; ', $problems));

            if ($laneStatus !== null) {
                $this->add('G', $laneStatus[0], $name.' lane declaration', $laneStatus[1]);
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // K  declared lane games
    // ------------------------------------------------------------------------------------------------------------

    /** The match modes of the lane, as the values their enum cases are backed by (checked in section M). */
    private const MATCH_MODES = ['exact', 'any_order', 'prefix', 'suffix'];

    /** The official prize tiers of PCSO 6D as [digits, match mode]: all six digits, and the first or last 5 to 2. */
    private const PCSO_6D_TIERS = [[6, 'exact'], [5, 'prefix'], [5, 'suffix'], [4, 'prefix'], [4, 'suffix'], [3, 'prefix'], [3, 'suffix'], [2, 'prefix'], [2, 'suffix']];

    private function sectionDeclarations(): void
    {
        if (! $this->has('config/lottery_games.php')) {
            $this->add('K', $this->missing(), 'lane declarations', 'config/lottery_games.php is not in this tree, so no declared game can be checked');

            return;
        }

        try {
            $config = $this->loadArray('config/lottery_games.php');
        } catch (Throwable $error) {
            $this->add('K', self::WARN, 'lane declarations', 'config/lottery_games.php could not be read without the framework ('.$error->getMessage().'); the declarations were not checked');

            return;
        }

        if ($config === null) {
            $this->add('K', self::WARN, 'lane declarations', 'config/lottery_games.php does not return an array; the declarations were not checked');

            return;
        }

        $codes = $this->laneCodes();
        $checked = 0;

        foreach ($codes as $code) {
            $entry = $this->findDeclaration($config, $code);

            if ($entry === null) {
                continue;
            }

            $checked++;
            $this->checkDeclaration($code, $entry);
        }

        if ($checked === 0) {
            $this->add('K', self::INFO, 'lane declarations', 'none of '.implode(', ', $codes).' is declared in config/lottery_games.php yet');
        }
    }

    /**
     * @return list<string>
     */
    private function laneCodes(): array
    {
        $games = $this->read('app/Support/PlaceBet/Games.php') ?? '';

        return preg_match_all('~\'lottery_game\'\s*=>\s*\'([a-z0-9_]+)\'~', $games, $m) > 0 ? array_values(array_unique($m[1])) : [];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|null
     */
    private function findDeclaration(array $node, string $code): ?array
    {
        foreach ($node as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            if ((string) $key === $code && isset($value['bet_types']) && is_array($value['bet_types'])) {
                return $value;
            }

            $found = $this->findDeclaration($value, $code);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function checkDeclaration(string $code, array $entry): void
    {
        $problems = [];
        $notes = [];
        $offered = [];

        foreach ((array) $entry['bet_types'] as $key => $type) {
            if (! is_array($type)) {
                $problems[] = "$key: is not an array";

                continue;
            }

            $digits = $type['selection_digits'] ?? null;
            $mode = $type['match_mode'] ?? null;
            $multiplier = $type['payout_multiplier'] ?? null;

            if ($digits === 'REQUIRED_INPUT' || $mode === 'REQUIRED_INPUT' || $multiplier === 'REQUIRED_INPUT') {
                $notes[] = "$key: still has REQUIRED_INPUT (the game stays closed until it is filled in)";

                continue;
            }

            if (! is_int($digits) && ! (is_string($digits) && ctype_digit($digits))) {
                $problems[] = "$key: selection_digits must be a whole number";

                continue;
            }

            $digits = (int) $digits;

            if ($digits < 1 || $digits > 6) {
                $problems[] = "$key: selection_digits $digits is outside 1 to 6";

                continue;
            }

            if (! is_string($mode) || ! in_array($mode, self::MATCH_MODES, true)) {
                $notes[] = "$key: match_mode '".(is_scalar($mode) ? (string) $mode : gettype($mode))."' is not one of ".implode(', ', self::MATCH_MODES);
            }

            if (! is_numeric($multiplier) || (float) $multiplier <= 0) {
                $problems[] = "$key: payout_multiplier must be a number above zero";

                continue;
            }

            if (is_string($mode)) {
                $offered[] = [$digits, $mode];
            }

            if (in_array($mode, ['exact', 'prefix', 'suffix'], true)) {
                // One number in 10^digits wins, so a fair payout multiplier is 10^digits.
                $return = (float) $multiplier / (10 ** $digits);

                if ($return > 1.0) {
                    $notes[] = "$key: pays ".$multiplier.' on odds of 1 in '.(10 ** $digits).' (a return of '.round($return * 100).'% of every stake): above fair odds, the house loses money on this bet';
                } elseif ($return >= 0.99) {
                    $notes[] = "$key: pays at fair odds (a return of ".round($return * 100).'%): the house has no edge';
                } elseif ($return < 0.5) {
                    $notes[] = "$key: returns only ".round($return * 100).'% of every stake on average: players lose half or more of what they stake';
                }
            }
        }

        if ($code === 'pcso_6d' && $problems === []) {
            $missing = array_filter(self::PCSO_6D_TIERS, static fn (array $tier): bool => ! in_array($tier, $offered, true));
            $extra = array_filter($offered, static fn (array $tier): bool => ! in_array($tier, self::PCSO_6D_TIERS, true));

            if ($missing !== []) {
                $notes[] = 'official PCSO 6D prize tiers not offered: '.implode(', ', array_map(static fn (array $t): string => $t[1].' '.$t[0].' digits', $missing)).' (leaving some out is a choice, not an error)';
            }

            if ($extra !== []) {
                $notes[] = 'bet types that are not a PCSO 6D prize tier: '.implode(', ', array_map(static fn (array $t): string => $t[1].' '.$t[0].' digits', $extra));
            }
        }

        $count = count((array) $entry['bet_types']);

        if ($problems !== []) {
            $this->add('K', self::FAIL, "$code declaration", implode('; ', $problems));
        } elseif ($notes !== []) {
            $this->add('K', self::WARN, "$code declaration", implode('; ', $notes));
        } else {
            $this->add('K', self::PASS, "$code declaration", "$count bet types; each has a whole-number width, a known match mode and a payout multiplier that leaves the house an edge");
        }
    }

    private function implementsBoard(string $file): bool
    {
        $src = $this->read($file) ?? '';

        if (str_contains($src, 'PlaceBetBoardProvider')) {
            return true;
        }

        if (preg_match('~\bextends\s+([A-Za-z0-9_]+)~', $src, $m) === 1) {
            $parent = $this->resolveClass($m[1], $this->useMap($src));
            $parentFile = $parent === null ? null : $this->classFile($parent);

            if ($parentFile === null && $parent === null) {
                $dir = dirname($file);
                $parentFile = $this->has($dir.'/'.$m[1].'.php') ? $dir.'/'.$m[1].'.php' : null;
            }

            return $parentFile !== null && $parentFile !== $file && $this->implementsBoard($parentFile);
        }

        return false;
    }

    // ------------------------------------------------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------------------------------------------------

    /**
     * @return array{php: list<string>, blade: list<string>, js: list<string>, lang: list<string>}
     */
    private function focus(): array
    {
        $php = array_merge($this->files('app/Services/PlaceBet', '.php'), $this->files('app/Support/PlaceBet', '.php'));

        foreach ($this->files('app/Http/Controllers/Player', '.php') as $file) {
            if (str_contains(basename($file), 'PlaceBet')) {
                $php[] = $file;
            }
        }

        $php = array_merge($php, $this->existing([
            'app/Http/Controllers/Api/V1/GameSlipController.php',
            'app/Http/Middleware/RejectLaneDrawOnGenericPurchase.php',
            'app/Http/Requests/Web/PlaceBetGamePurchaseRequest.php',
            'app/Http/Requests/Api/V1/GameSlipRequest.php',
            'app/Http/Requests/Api/V1/PlaceGameSlipRequest.php',
            'app/Http/Requests/Api/V1/QuoteGameSlipRequest.php',
            'app/Services/LotteryGames/GameSlipPlacementService.php',
            'app/Services/LotteryGames/GameSlipRunner.php',
            'routes/place-bet-games.php',
            'config/place_bet.php',
        ]));

        $lang = [];

        foreach ($this->files('lang', '.php') as $file) {
            if (str_ends_with($file, '/placebet.php')) {
                $lang[] = $file;
            }
        }

        return [
            'php' => array_values(array_unique($php)),
            'blade' => $this->existing(['resources/views/player/bet.blade.php', 'resources/views/player/partials/place-bet.blade.php']),
            'js' => $this->existing(['resources/js/place-bet.js', 'resources/js/place-bet-state.js', 'resources/js/lottery/bet-slip.js', 'resources/js/lottery/ticket-selector.js', 'resources/js/lottery/countdown.js']),
            'lang' => $lang,
        ];
    }

    /**
     * @param  list<string>  $files
     * @return list<string>
     */
    private function existing(array $files): array
    {
        return array_values(array_filter($files, fn (string $file): bool => $this->has($file)));
    }

    private function has(string $relative): bool
    {
        return is_file($this->root.'/'.$relative);
    }

    private function read(string $relative): ?string
    {
        if (array_key_exists($relative, $this->cache)) {
            return $this->cache[$relative];
        }

        $path = $this->root.'/'.$relative;
        $text = is_file($path) ? file_get_contents($path) : false;

        return $this->cache[$relative] = $text === false ? null : str_replace("\r\n", "\n", $text);
    }

    /**
     * @return list<string>
     */
    private function files(string $dir, string $suffix): array
    {
        $base = $this->root.'/'.$dir;

        if (! is_dir($base)) {
            return [];
        }

        $skip = ['node_modules', 'vendor', 'storage', '.git'];
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => ! in_array($file->getFilename(), $skip, true),
        ));
        $found = [];

        foreach ($iterator as $file) {
            if ($file->isFile() && ($suffix === '' || str_ends_with($file->getFilename(), $suffix))) {
                $found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($this->root) + 1));
            }
        }

        sort($found);

        return $found;
    }

    private function classFile(string $fqcn): ?string
    {
        if (! str_starts_with($fqcn, 'App\\')) {
            return null;
        }

        $relative = 'app/'.str_replace('\\', '/', substr($fqcn, 4)).'.php';

        return $this->has($relative) ? $relative : null;
    }

    private function short(string $fqcn): string
    {
        $position = strrpos($fqcn, '\\');

        return $position === false ? $fqcn : substr($fqcn, $position + 1);
    }

    /**
     * @param  array<string, string>  $uses
     */
    private function resolveClass(string $name, array $uses): ?string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        if (isset($uses[$name])) {
            return $uses[$name];
        }

        $head = explode('\\', $name, 2)[0];

        if (isset($uses[$head])) {
            return $uses[$head].substr($name, strlen($head));
        }

        return str_contains($name, '\\') ? $name : null;
    }

    /**
     * @return array<string, string>
     */
    private function useMap(string $src): array
    {
        $map = [];

        if (preg_match_all('~^\s*use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+([A-Za-z0-9_]+))?\s*;~m', $src, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $use) {
                $fqcn = ltrim($use[1], '\\');
                $short = ($use[2] ?? '') !== '' ? $use[2] : substr($fqcn, (int) strrpos($fqcn, '\\') + ((int) (strrpos($fqcn, '\\') !== false)));
                $map[$short] = $fqcn;
            }
        }

        return $map;
    }

    private function normalizePath(string $path): string
    {
        $parts = [];

        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    private function stripPhpComments(string $src): string
    {
        $out = '';

        foreach (token_get_all($src) as $token) {
            if (is_array($token)) {
                $out .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($token[1], "\n")) : $token[1];
            } else {
                $out .= $token;
            }
        }

        return $out;
    }

    private function stripJs(string $src): string
    {
        $out = '';
        $length = strlen($src);
        $quote = null;

        for ($i = 0; $i < $length; $i++) {
            $c = $src[$i];
            $next = $i + 1 < $length ? $src[$i + 1] : '';

            if ($quote !== null) {
                if ($c === '\\') {
                    $out .= $c.$next;
                    $i++;

                    continue;
                }

                if ($c === $quote) {
                    $quote = null;
                }

                $out .= $c;

                continue;
            }

            if ($c === '/' && $next === '/') {
                while ($i < $length && $src[$i] !== "\n") {
                    $i++;
                }

                $out .= "\n";

                continue;
            }

            if ($c === '/' && $next === '*') {
                $end = strpos($src, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $out .= str_repeat("\n", substr_count(substr($src, $i, $end - $i), "\n"));
                $i = $end - 1;

                continue;
            }

            if ($c === '\'' || $c === '"' || $c === '`') {
                $quote = $c;
            }

            $out .= $c;
        }

        // A script that leaves a string open was read wrongly (a regular expression with a quote in it, say):
        // use it as it is rather than a mangled copy.
        return $quote === null ? $out : $src;
    }

    private function usesTraitOrParent(string $source): bool
    {
        return preg_match('~\bextends\s+[A-Za-z\\\\]+~', $source) === 1 || preg_match('~^\s*use\s+[A-Za-z\\\\]+;\s*$~m', $source) === 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadArray(string $relative): ?array
    {
        $path = $this->root.'/'.$relative;

        if (! is_file($path)) {
            return null;
        }

        if (! function_exists('env')) {
            // config files read env(); the audit needs their shape, not the environment's values.
            eval('function env(string $key, mixed $default = null): mixed { return $default; }');
        }

        $loaded = (static fn (string $file): mixed => require $file)($path);

        return is_array($loaded) ? $loaded : null;
    }

    /**
     * Loads the project's Composer autoloader (once) and says whether it is there. With it, classes and methods
     * are checked by real reflection instead of by reading files.
     */
    private function autoloaded(): bool
    {
        if ($this->autoloaded === null) {
            $autoload = $this->root.'/vendor/autoload.php';
            $this->autoloaded = is_file($autoload);

            if ($this->autoloaded) {
                require_once $autoload;
            }
        }

        return $this->autoloaded;
    }

    private function missing(): string
    {
        return $this->strict ? self::FAIL : self::EXT;
    }

    private function add(string $section, string $status, string $what, string $detail = ''): void
    {
        if ($status === self::EXT && $this->strict) {
            $status = self::FAIL;
        }

        $this->rows[] = ['section' => $section, 'status' => $status, 'what' => $what, 'detail' => $detail];
    }
}

/**
 * @param  list<array{section: string, status: string, what: string, detail: string}>  $rows
 * @return array<string, int>
 */
function wiring_summary(array $rows): array
{
    $summary = ['PASS' => 0, 'WARN' => 0, 'EXT' => 0, 'INFO' => 0, 'FAIL' => 0];

    foreach ($rows as $row) {
        $summary[$row['status']]++;
    }

    return $summary;
}

$options = getopt('', ['root::', 'strict', 'json', 'all', 'verbose', 'list-focus', 'print-manifest', 'help']);

if (isset($options['help'])) {
    echo "Usage: php tools/place-bet-wiring-audit.php [--strict] [--verbose] [--json] [--all] [--root=DIR] [--list-focus]\n";
    exit(0);
}

$root = isset($options['root']) && is_string($options['root']) ? rtrim(str_replace('\\', '/', $options['root']), '/') : str_replace('\\', '/', dirname(__DIR__));

if (! is_dir($root)) {
    fwrite(STDERR, "No such directory: $root\n");
    exit(2);
}

if (isset($options['print-manifest'])) {
    echo json_encode(WiringAudit::manifest(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    exit(0);
}

$strict = isset($options['strict']);
$audit = new WiringAudit($root, $strict, isset($options['all']));

if (isset($options['list-focus'])) {
    echo implode("\n", $audit->focusFiles())."\n";
    exit(0);
}

$rows = $audit->run();
$summary = wiring_summary($rows);
$failed = $summary['FAIL'] > 0;

if (isset($options['json'])) {
    echo json_encode(['root' => $root, 'strict' => $strict, 'summary' => $summary, 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    exit($failed ? 1 : 0);
}

$titles = [
    'R' => 'Routes → controllers → methods, middleware',
    'N' => 'Route names used by the page and the code',
    'D' => 'Page HTML ↔ JavaScript hooks',
    'E' => 'Browser events (one script fires, another listens)',
    'L' => 'Translations',
    'C' => 'Config keys',
    'P' => 'Imported App\\ classes',
    'M' => 'What the Place Bet code calls in the rest of the project',
    'A' => 'Images and fonts',
    'V' => 'Scripts the page loads and their imports',
    'G' => 'Every game on the tabs',
    'K' => 'Declared lane games: bet types and payouts',
];

echo "PLACE BET WIRING AUDIT  ({$root}; ".($strict ? 'strict: anything not found fails' : 'lenient: what is not in this tree is reported as EXT').")\n";

foreach ($titles as $section => $title) {
    $mine = array_values(array_filter($rows, static fn (array $row): bool => $row['section'] === $section));

    if ($mine === []) {
        continue;
    }

    $counts = wiring_summary($mine);
    echo "\n[$section] $title   PASS {$counts['PASS']}  WARN {$counts['WARN']}  EXT {$counts['EXT']}  FAIL {$counts['FAIL']}\n";

    foreach ($mine as $row) {
        if ($row['status'] === 'PASS' && ! isset($options['verbose'])) {
            continue;
        }

        echo sprintf("  %-4s %s\n", $row['status'], $row['what']);

        if ($row['detail'] !== '') {
            echo '       '.$row['detail']."\n";
        }
    }
}

echo "\nSUMMARY  PASS {$summary['PASS']}  WARN {$summary['WARN']}  EXT {$summary['EXT']}  FAIL {$summary['FAIL']}  INFO {$summary['INFO']}\n";

if ($failed) {
    echo "RESULT   NOT CONNECTED: {$summary['FAIL']} wire(s) are broken (see FAIL above).\n";
} elseif ($summary['EXT'] > 0) {
    echo "RESULT   every wire that can be checked in this tree is connected; {$summary['EXT']} end(s) are files that are not here. Run with --strict in the full project to prove them.\n";
} else {
    echo 'RESULT   CONNECTED: every checked wire resolves at both ends'.($strict ? ' (strict, full project).' : '.')."\n";
}

exit($failed ? 1 : 0);
