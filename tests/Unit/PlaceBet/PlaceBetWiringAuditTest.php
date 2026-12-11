<?php

declare(strict_types=1);

namespace Tests\Unit\PlaceBet;

use PHPUnit\Framework\TestCase;

/**
 * tools/place-bet-wiring-audit.php proves that every wire between the Place Bet page and the code behind it is
 * connected at both ends. This test does two things with it:
 *
 *  1. It runs the audit on THIS project (strict, with real reflection, when vendor/autoload.php is here): a wire
 *     that breaks fails the build instead of failing a player.
 *  2. It proves the audit has teeth: it breaks one wire of each kind on purpose, in a throwaway copy of the files
 *     the audit reads, and asserts that the audit says so. An audit that cannot fail proves nothing.
 *
 * The reflection mode is tested with stand-in classes generated from the audit's own manifest.
 */
final class PlaceBetWiringAuditTest extends TestCase
{
    private string $project;

    /** @var list<string> */
    private array $temp = [];

    protected function setUp(): void
    {
        $this->project = str_replace('\\', '/', dirname(__DIR__, 3));
    }

    protected function tearDown(): void
    {
        foreach ($this->temp as $dir) {
            $this->remove($dir);
        }
    }

    public function test_every_wire_of_this_project_is_connected(): void
    {
        $full = is_file($this->project.'/vendor/autoload.php');
        $report = $this->audit($this->project, $full ? ['--strict'] : []);

        $this->assertSame(
            [],
            $this->failures($report),
            'These Place Bet wires are broken. Run: php tools/place-bet-wiring-audit.php'.($full ? ' --strict' : '')."\n".$this->describe($report),
        );
    }

    public function test_the_audit_catches_a_broken_wire_of_each_kind(): void
    {
        $tree = $this->copyOfFocusFiles();
        $baseline = $this->audit($tree);

        $this->assertSame([], $this->failures($baseline), "The untouched copy must be clean before it is broken on purpose.\n".$this->describe($baseline));

        foreach ($this->breakages() as $label => $breakage) {
            [$files, $edit, $section, $needle, $statuses] = $breakage;
            $originals = [];

            foreach ($files as $file) {
                $path = $tree.'/'.$file;
                $this->assertFileExists($path, $label.': the file to break is not in the copy');
                $originals[$file] = (string) file_get_contents($path);

                if ($edit === 'delete') {
                    unlink($path);

                    continue;
                }

                $broken = $edit($originals[$file]);

                $this->assertNotSame($originals[$file], $broken, $label.': the edit changed nothing, so the test would prove nothing');
                file_put_contents($path, $broken);
            }

            $rows = array_values(array_filter(
                $this->audit($tree)['rows'],
                static fn (array $row): bool => $row['section'] === $section
                    && in_array($row['status'], $statuses, true)
                    && str_contains($row['what'].' '.$row['detail'], $needle),
            ));

            $this->assertNotEmpty($rows, $label.': the audit did not report it (looked for a '.implode('/', $statuses).' in section '.$section.' mentioning "'.$needle.'")');

            foreach ($originals as $file => $text) {
                file_put_contents($tree.'/'.$file, $text);
            }
        }
    }

    public function test_it_compares_what_the_selector_sends_with_what_the_slip_reads(): void
    {
        $tree = $this->copyOfFocusFiles();
        $selector = $tree.'/resources/js/lottery/ticket-selector.js';

        // The real selector is a file of the site that is not part of this package; a stand-in fires the event.
        $send = static fn (string $detail): string => "document.dispatchEvent(new CustomEvent('lottery:selection-added', { detail: $detail }));\n";
        $detailRows = fn (): array => array_values(array_filter(
            $this->rowsOf($this->audit($tree), 'E'),
            static fn (array $row): bool => str_contains($row['what'], 'lottery:selection-added: ') && str_contains($row['what'], 'reads detail.'),
        ));

        file_put_contents($selector, $send('{ market: m, label: l, number: n, stake: s, multiplier: x }'));
        $rows = $detailRows();

        $this->assertNotEmpty($rows, 'the slip reads the selection detail, so the audit must report on it');
        $this->assertSame(['PASS'], array_values(array_unique(array_column($rows, 'status'))), 'a selector that sends every key the slip reads is connected');

        file_put_contents($selector, $send('{ market: m, label: l, number: n, stake: s }'));
        $rows = $detailRows();

        $this->assertSame('FAIL', $rows[0]['status'], 'a selector that forgets a key the slip reads is a broken wire');
        $this->assertStringContainsString('never sends: multiplier', $rows[0]['detail']);

        file_put_contents($selector, $send('{ market: m, label: l, number: n }'));

        $this->assertStringContainsString('never sends: stake, multiplier', $detailRows()[0]['detail']);

        file_put_contents($selector, "document.dispatchEvent(new CustomEvent('lottery:selection-added'));\n");

        $this->assertSame('FAIL', $detailRows()[0]['status'], 'an event with no data at all cannot satisfy a listener that reads it');

        file_put_contents($selector, $send('{ ...base }'));

        $this->assertSame('WARN', $detailRows()[0]['status'], 'data this audit cannot read is flagged, never passed');
    }

    public function test_it_checks_the_bet_types_of_every_declared_lane_game(): void
    {
        $tree = $this->copyOfFocusFiles();
        $pcso = require $this->project.'/docs/pcso-6d/pcso_6d.declaration.example.php';
        $speed = ['speed_88' => ['name' => 'Speed 88', 'bet_types' => ['exact_2d' => ['selection_digits' => 2, 'match_mode' => 'exact', 'payout_multiplier' => '90']]]];
        $write = static fn (array $games) => file_put_contents($tree.'/config/lottery_games.php', "<?php\n\nreturn ".var_export(['games' => $games], true).";\n");
        $rowsOf = fn (): array => $this->rowsOf($this->audit($tree), 'K');

        if (! is_dir($tree.'/config')) {
            mkdir($tree.'/config', 0777, true);
        }

        $write($speed + $pcso);

        $rows = $rowsOf();

        $this->assertSame(['PASS', 'PASS'], array_column($rows, 'status'), 'the example declaration and a sane Speed 88 are both fine');
        $this->assertSame(['speed_88 declaration', 'pcso_6d declaration'], array_column($rows, 'what'));

        $broken = [
            'a multiplier that is not a number' => [static fn (array $g): array => data_set_pcso($g, 'exact_6d', 'payout_multiplier', 'abc'), 'FAIL', 'payout_multiplier must be a number above zero'],
            'a width outside 1 to 6' => [static fn (array $g): array => data_set_pcso($g, 'exact_6d', 'selection_digits', 9), 'FAIL', 'outside 1 to 6'],
            'a width that is not a number' => [static fn (array $g): array => data_set_pcso($g, 'exact_6d', 'selection_digits', 'six'), 'FAIL', 'selection_digits must be a whole number'],
            'a value left as REQUIRED_INPUT' => [static fn (array $g): array => data_set_pcso($g, 'prefix_5d', 'payout_multiplier', 'REQUIRED_INPUT'), 'WARN', 'REQUIRED_INPUT'],
            'a payout above fair odds' => [static fn (array $g): array => data_set_pcso($g, 'exact_6d', 'payout_multiplier', '2000000'), 'WARN', 'above fair odds'],
            'a payout at fair odds' => [static fn (array $g): array => data_set_pcso($g, 'suffix_2d', 'payout_multiplier', '100'), 'WARN', 'no edge'],
            'a payout that takes almost everything' => [static fn (array $g): array => data_set_pcso($g, 'suffix_2d', 'payout_multiplier', '10'), 'WARN', 'returns only 10%'],
            'a match mode the lane does not have' => [static fn (array $g): array => data_set_pcso($g, 'prefix_3d', 'match_mode', 'diagonal'), 'WARN', "'diagonal' is not one of"],
            'an official tier left out' => [static function (array $g): array {
                unset($g['pcso_6d']['bet_types']['prefix_2d']);

                return $g;
            }, 'WARN', 'prize tiers not offered: prefix 2 digits'],
            'a bet type that is not a prize tier' => [static function (array $g): array {
                $g['pcso_6d']['bet_types']['exact_4d'] = ['selection_digits' => 4, 'match_mode' => 'exact', 'payout_multiplier' => '9000'];

                return $g;
            }, 'WARN', 'not a PCSO 6D prize tier: exact 4 digits'],
        ];

        foreach ($broken as $label => [$edit, $status, $needle]) {
            $write($edit($speed + $pcso));

            $found = array_values(array_filter($rowsOf(), static fn (array $row): bool => $row['what'] === 'pcso_6d declaration'));

            $this->assertSame($status, $found[0]['status'] ?? null, $label.': '.json_encode($found));
            $this->assertStringContainsString($needle, $found[0]['detail'], $label);
        }

        file_put_contents($tree.'/config/lottery_games.php', "<?php\n\nreturn ['games' => config('lottery_games.fixed')];\n");

        $this->assertSame('WARN', $rowsOf()[0]['status'], 'a config file that needs the framework is reported, not skipped silently');
        $this->assertStringContainsString('could not be read without the framework', $rowsOf()[0]['detail']);
    }

    public function test_reflection_mode_accepts_a_project_that_has_every_class_and_signature_the_code_calls(): void
    {
        $tree = $this->copyOfFocusFiles();
        $manifest = $this->manifest();

        $this->writeStandIns($tree, $manifest);

        $rows = $this->rowsOf($this->audit($tree), 'M');

        $this->assertSame([], array_values(array_filter($rows, static fn (array $row): bool => $row['status'] !== 'PASS')), 'every class of the manifest has been stood in for, so none may fail');
        $this->assertCount(count($manifest), $rows);
    }

    public function test_reflection_mode_rejects_what_does_not_match_what_the_code_calls(): void
    {
        $manifest = $this->manifest();
        $cases = [
            'a method that is gone' => [['drop_member' => [['App\\Services\\LotteryGames\\UpcomingDrawsService', 'drawForPlacement']]], 'no method drawForPlacement()'],
            'a method that needs more arguments than the code passes' => [['arity' => [['App\\Services\\LotteryGames\\GameBetPlacementService', 'place', 5]]], 'does not take 4 arguments'],
            'a method that takes fewer arguments than the code passes' => [['arity' => [['App\\Services\\LotteryGames\\GameRegistry', 'definition', 0]]], 'does not take 1 arguments'],
            'a class that is gone' => [['drop_class' => ['App\\Services\\LotteryGames\\GameRegistry']], 'GameRegistry'],
            'an enum case that is gone' => [['drop_member' => [['App\\Enums\\Currency', 'THB']]], 'no enum case THB'],
            'a constant that is gone' => [['drop_member' => [['App\\Models\\GameResultImport', 'STATUS_PUBLISHED']]], 'no constant STATUS_PUBLISHED'],
            'a static method that became an instance method' => [['non_static' => [['App\\Services\\Finance\\Money', 'of']]], 'is not static'],
            'an enum case backed by another value than the example declaration uses' => [['case_value' => [['App\\Enums\\GameMatchMode', 'Prefix', 'starts_with']]], "enum case Prefix is not backed by 'prefix'"],
            'a property that is gone' => [['drop_member' => [['App\\DTOs\\LotteryGames\\GameDefinition', 'minStake']]], 'no property $minStake'],
        ];

        foreach ($cases as $label => [$mods, $needle]) {
            $tree = $this->copyOfFocusFiles();

            $this->writeStandIns($tree, $manifest, $mods);

            $failed = array_values(array_filter(
                $this->rowsOf($this->audit($tree), 'M'),
                static fn (array $row): bool => $row['status'] === 'FAIL' && str_contains($row['what'].' '.$row['detail'], $needle),
            ));

            $this->assertNotEmpty($failed, $label.': the audit did not report "'.$needle.'"');
        }
    }

    /**
     * One wire broken per entry: [files, edit (callable or 'delete'), section, text the report must mention, statuses].
     *
     * @return array<string, array{0: list<string>, 1: callable|string, 2: string, 3: string, 4: list<string>}>
     */
    private function breakages(): array
    {
        $langs = ['lang/en/placebet.php', 'lang/th/placebet.php', 'lang/bn/placebet.php'];

        return [
            'a controller method that does not exist' => [['app/Http/Controllers/Player/PlaceBetGamePurchaseController.php'], static fn (string $s): string => str_replace('public function store(', 'public function storeRenamed(', $s), 'R', 'no method store()', ['FAIL']],
            'a purchase route without the adult check' => [['routes/place-bet-games.php'], static fn (string $s): string => str_replace("'adult', ", '', $s), 'R', 'missing middleware: adult', ['FAIL']],
            'a route file that is never loaded' => [['routes/web.php'], static fn (string $s): string => str_replace("require base_path('routes/place-bet-games.php');", '// require removed', $s), 'R', 'no require of routes/place-bet-games.php', ['FAIL']],
            'a route name that no route has' => [['routes/place-bet-games.php'], static fn (string $s): string => str_replace("->name('player.bet.game.purchase')", "->name('player.bet.game.purchase.renamed')", $s), 'N', "route('player.bet.game.purchase')", ['FAIL']],
            'a translation missing in one language' => [['lang/th/placebet.php'], static fn (string $s): string => (string) preg_replace("~^.*'state_closed'.*\n~m", '', $s), 'L', 'state_closed', ['FAIL']],
            'a closed reason with no player sentence' => [$langs, static fn (string $s): string => (string) preg_replace("~^.*'closed_game_no_open_draw'.*\n~m", '', $s), 'L', 'closed_game_no_open_draw', ['FAIL']],
            'an id the script looks up that the page no longer has' => [['resources/views/player/partials/place-bet.blade.php'], static fn (string $s): string => str_replace('id="btn-place-bet"', 'id="btn-place-bet-renamed"', $s), 'D', 'btn-place-bet', ['FAIL']],
            'a data attribute the script looks up that the page no longer has' => [['resources/views/player/partials/place-bet.blade.php'], static fn (string $s): string => str_replace('data-pb-state-notice', 'data-pb-state-renamed', $s), 'D', 'data-pb-state-notice', ['FAIL']],
            'an image that is gone' => [['public/images/gd/pb-logo-s88.png'], 'delete', 'A', 'pb-logo-s88.png', ['FAIL']],
            'a config key that is gone' => [['config/place_bet.php'], static fn (string $s): string => (string) preg_replace("~^.*'state_interval'.*\n~m", '', $s), 'C', 'state_interval', ['FAIL']],
            'a browser event that nothing fires' => [['resources/js/lottery/bet-slip.js'], static fn (string $s): string => str_replace("'wallet:balance-stale'", "'wallet:balance-stale-renamed'", $s), 'E', 'wallet:balance-stale', ['FAIL', 'EXT']],
            'a script import that does not resolve' => [['resources/js/lottery/bet-slip.js'], static fn (string $s): string => str_replace("import '../place-bet-state.js';", "import '../place-bet-state-renamed.js';", $s), 'V', 'place-bet-state-renamed.js', ['FAIL']],
            'an import of a class that does not exist' => [['app/Http/Controllers/Player/PlaceBetStateController.php'], static fn (string $s): string => str_replace('use App\\Support\\PlaceBet\\Games;', 'use App\\Support\\PlaceBet\\GamesRenamed;', $s), 'P', 'GamesRenamed', ['FAIL', 'EXT']],
            'a game whose board provider class is gone' => [['app/Services/PlaceBet/Boards/Pcso6DBoard.php'], 'delete', 'G', 'Pcso6DBoard', ['FAIL']],
            'a game page without its state route' => [['routes/place-bet-games.php'], static fn (string $s): string => str_replace("->name('player.bet.game.state')", "->name('player.bet.game.state-renamed')", $s), 'G', 'player.bet.game.state', ['FAIL']],
        ];
    }

    // ------------------------------------------------------------------------------------------------------------
    // running the audit
    // ------------------------------------------------------------------------------------------------------------

    /**
     * @param  list<string>  $flags
     * @return array{summary: array<string, int>, rows: list<array{section: string, status: string, what: string, detail: string}>}
     */
    private function audit(string $root, array $flags = []): array
    {
        $output = $this->runTool(array_merge(['--root='.$root, '--json'], $flags));
        $report = json_decode($output, true);

        $this->assertIsArray($report, "The audit did not print JSON:\n".$output);

        return $report;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function runTool(array $arguments): string
    {
        $process = proc_open(
            array_merge([PHP_BINARY, $this->project.'/tools/place-bet-wiring-audit.php'], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        $this->assertIsResource($process, 'could not start PHP to run the audit');

        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertSame('', trim($errors), "The audit wrote to stderr:\n".$errors);

        return $output;
    }

    /**
     * @return array<string, array{type: string, members: list<array<int, mixed>>}>
     */
    private function manifest(): array
    {
        $manifest = json_decode($this->runTool(['--print-manifest']), true);

        $this->assertIsArray($manifest);

        return $manifest;
    }

    /**
     * @param  array{rows: list<array{section: string, status: string, what: string, detail: string}>}  $report
     * @return list<array{section: string, status: string, what: string, detail: string}>
     */
    private function failures(array $report): array
    {
        return array_values(array_filter($report['rows'], static fn (array $row): bool => $row['status'] === 'FAIL'));
    }

    /**
     * @param  array{rows: list<array{section: string, status: string, what: string, detail: string}>}  $report
     * @return list<array{section: string, status: string, what: string, detail: string}>
     */
    private function rowsOf(array $report, string $section): array
    {
        return array_values(array_filter($report['rows'], static fn (array $row): bool => $row['section'] === $section));
    }

    /**
     * @param  array{rows: list<array{section: string, status: string, what: string, detail: string}>}  $report
     */
    private function describe(array $report): string
    {
        $lines = [];

        foreach ($this->failures($report) as $row) {
            $lines[] = '['.$row['section'].'] '.$row['what'].' — '.$row['detail'];
        }

        return implode("\n", $lines);
    }

    // ------------------------------------------------------------------------------------------------------------
    // throwaway copies
    // ------------------------------------------------------------------------------------------------------------

    private function copyOfFocusFiles(): string
    {
        $tree = sys_get_temp_dir().'/place-bet-wiring-'.bin2hex(random_bytes(5));
        $this->temp[] = $tree;

        foreach (array_filter(explode("\n", $this->runTool(['--root='.$this->project, '--list-focus']))) as $file) {
            $file = trim($file);
            $target = $tree.'/'.$file;

            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0777, true);
            }

            copy($this->project.'/'.$file, $target);
        }

        return $tree;
    }

    /**
     * A vendor/autoload.php that defines every class of the manifest with exactly the members (and the number of
     * arguments) the Place Bet code calls, so the audit runs in reflection mode. $mods then breaks one thing.
     *
     * @param  array<string, array{type: string, members: list<array<int, mixed>>}>  $manifest
     * @param  array<string, list<mixed>>  $mods  drop_class, drop_member, arity, non_static, case_value
     */
    private function writeStandIns(string $tree, array $manifest, array $mods = []): void
    {
        $code = "<?php\n";

        foreach ($manifest as $fqcn => $spec) {
            if (in_array($fqcn, $mods['drop_class'] ?? [], true)) {
                continue;
            }

            $position = (int) strrpos($fqcn, '\\');
            $namespace = substr($fqcn, 0, $position);
            $short = substr($fqcn, $position + 1);
            $body = '';

            foreach ($spec['members'] as $member) {
                [$kind, $name] = $member;
                $arguments = is_int($member[2] ?? null) ? $member[2] : 0;

                if (in_array([$fqcn, $name], $mods['drop_member'] ?? [], true)) {
                    continue;
                }

                foreach ($mods['arity'] ?? [] as [$class, $method, $count]) {
                    if ($class === $fqcn && $method === $name) {
                        $arguments = $count;
                    }
                }

                $parameters = implode(', ', array_map(static fn (int $i): string => '$a'.$i, $arguments > 0 ? range(1, $arguments) : []));
                $return = $fqcn === 'App\\Http\\Support\\GameErrorStatus' && $name === 'codes' ? "['game_not_sellable']" : 'null';

                $value = is_string($member[2] ?? null) ? $member[2] : null;

                foreach ($mods['case_value'] ?? [] as [$class, $case, $other]) {
                    if ($class === $fqcn && $case === $name) {
                        $value = $other;
                    }
                }

                $body .= match ($kind) {
                    'case' => $spec['type'] === 'enum' ? '    case '.$name.($value !== null ? " = '$value'" : '').";\n" : '',
                    'const' => "    public const $name = 'x';\n",
                    'property' => "    public \$$name = null;\n",
                    'construct' => "    public function __construct($parameters) {}\n",
                    'static' => '    public '.(in_array([$fqcn, $name], $mods['non_static'] ?? [], true) ? '' : 'static ')."function $name($parameters) { return $return; }\n",
                    default => "    public function $name($parameters) { return $return; }\n",
                };
            }

            $backed = $spec['type'] === 'enum' && count(array_filter($spec['members'], static fn (array $m): bool => $m[0] === 'case' && is_string($m[2] ?? null))) > 0;

            $code .= "namespace $namespace {\n    ".$spec['type']." $short".($backed ? ': string' : '')." {\n$body    }\n}\n";
        }

        $vendor = $tree.'/vendor';

        if (! is_dir($vendor)) {
            mkdir($vendor, 0777, true);
        }

        file_put_contents($vendor.'/stand-ins.php', $code);
        file_put_contents($vendor.'/autoload.php', "<?php\nrequire __DIR__.'/stand-ins.php';\n");
    }

    private function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path.'/'.$entry);
            }
        }

        rmdir($path);
    }
}

/**
 * Sets one field of one bet type of the pcso_6d declaration in a games array.
 *
 * @param  array<string, array<string, mixed>>  $games
 * @return array<string, array<string, mixed>>
 */
function data_set_pcso(array $games, string $betType, string $field, mixed $value): array
{
    $games['pcso_6d']['bet_types'][$betType][$field] = $value;

    return $games;
}
