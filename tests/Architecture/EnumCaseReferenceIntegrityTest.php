<?php

declare(strict_types=1);

namespace Tests\Architecture;

use FilesystemIterator;
use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A reference to an enum case that is not declared is invisible until the line
 * runs, and then it is a PHP Error ("Undefined constant App\Enums\X::Y"), not an
 * exception any catch block expects. ClassReferenceIntegrityTest proves every
 * class a file names exists; nothing proved that every CASE a file names exists.
 * This test does, for every enum declared in app/ and every Enum::Case written
 * anywhere in app/.
 *
 * What counts as a reference: `Name::Member` where Name resolves (through the
 * file's use statements or its own namespace) to an enum declared in app/, and
 * Member is not followed by "(" (that is a static method such as ::from or
 * ::cases) and is not `class`. What counts as declared: a `case` or a `const`
 * in the enum body.
 *
 * The first run on the repository found eight such references in four enums: a
 * coupon or loyalty redemption that succeeded in every check and then threw, a
 * wallet conversion for an inactive member that threw instead of denying, a chat
 * message with only attachments, and a settlement status that was never declared.
 * tools/patch-real-money-defects.php and tools/patch-remaining-defects.php repair
 * all of them, so the baseline below is empty and this test fails on ANY undeclared
 * member. The baseline mechanism stays for the day a reference has to be recorded
 * instead of fixed: it can only shrink, because an entry that no longer matches a real
 * reference fails the second test, so a fix is never forgotten in the list.
 */
final class EnumCaseReferenceIntegrityTest extends TestCase
{
    /**
     * Known, reported, not yet fixed: "Enum::Member" => what happens today.
     * Empty since the repairs in tools/patch-remaining-defects.php; add an entry here only for
     * a reference you have decided to carry, with the effect it has.
     *
     * @var array<string, string>
     */
    private const KNOWN_DEFECTS = [];

    public function test_every_enum_member_referenced_in_app_is_declared(): void
    {
        $violations = $this->undeclaredReferences($this->appDirectory());

        $unexpected = [];

        foreach ($violations as $violation) {
            if (! array_key_exists($violation['enum'].'::'.$violation['member'], self::KNOWN_DEFECTS)) {
                $unexpected[] = sprintf('%s::%s  at %s:%d', $violation['enum'], $violation['member'], $violation['file'], $violation['line']);
            }
        }

        $this->assertSame(
            [],
            $unexpected,
            "These enum members are referenced but not declared. Each is a PHP Error the first time the line runs:\n  "
            .implode("\n  ", $unexpected)
            ."\nDeclare the case in the enum (with its arms in every match over it), or reference one that exists.",
        );
    }

    public function test_the_known_defect_baseline_lists_only_references_that_still_exist(): void
    {
        $present = [];

        foreach ($this->undeclaredReferences($this->appDirectory()) as $violation) {
            $present[$violation['enum'].'::'.$violation['member']] = true;
        }

        $stale = array_values(array_diff(array_keys(self::KNOWN_DEFECTS), array_keys($present)));

        $this->assertSame(
            [],
            $stale,
            "These baseline entries no longer match an undeclared reference (fixed, or renamed). Delete them from KNOWN_DEFECTS:\n  ".implode("\n  ", $stale),
        );
    }

    public function test_the_scanner_detects_what_it_claims_to_detect(): void
    {
        $directory = sys_get_temp_dir().'/enum-case-scan-'.bin2hex(random_bytes(4));
        mkdir($directory.'/app/Enums', 0777, true);
        mkdir($directory.'/app/Services', 0777, true);

        file_put_contents($directory.'/app/Enums/Kind.php', <<<'PHP'
            <?php
            namespace App\Enums;
            enum Kind: string
            {
                case Text = 'text';
                case Note = 'note';
                public const DEFAULT = self::Text;
                public static function pick(): self { return self::Note; }
            }
            PHP);

        file_put_contents($directory.'/app/Services/Uses.php', <<<'PHP'
            <?php
            namespace App\Services;
            use App\Enums\Kind;
            use App\Enums\Kind as Alias;
            final class Uses
            {
                public function run(): array
                {
                    return [
                        Kind::Text,              // declared case
                        Kind::DEFAULT,           // declared constant
                        Kind::from('text'),      // static method, not a member reference
                        Kind::cases(),           // static method
                        Kind::class,             // not a member reference
                        \App\Enums\Kind::Missing,   // fully qualified, undeclared
                        Alias::Absent,           // through an alias, undeclared
                        Kind::Attachment,        // undeclared
                    ];
                }
            }
            PHP);

        try {
            $found = array_map(
                static fn (array $v): string => $v['enum'].'::'.$v['member'],
                $this->undeclaredReferences($directory.'/app'),
            );
            sort($found);
        } finally {
            unlink($directory.'/app/Enums/Kind.php');
            unlink($directory.'/app/Services/Uses.php');
            rmdir($directory.'/app/Enums');
            rmdir($directory.'/app/Services');
            rmdir($directory.'/app');
            rmdir($directory);
        }

        $this->assertSame(
            ['App\\Enums\\Kind::Absent', 'App\\Enums\\Kind::Attachment', 'App\\Enums\\Kind::Missing'],
            $found,
            'The scanner must flag exactly the three undeclared members: fully qualified, aliased and imported.',
        );
    }

    private function appDirectory(): string
    {
        return dirname(__DIR__, 2).'/app';
    }

    /**
     * @return list<array{enum: string, member: string, file: string, line: int}>
     */
    private function undeclaredReferences(string $appDirectory): array
    {
        $root = dirname($appDirectory);
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDirectory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        $enums = $this->declaredEnums($files);
        $violations = [];

        foreach ($files as $path) {
            $tokens = PhpToken::tokenize((string) file_get_contents($path));
            $namespace = '';
            $imports = [];
            $count = count($tokens);

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];

                if ($token->id === T_NAMESPACE) {
                    $name = $this->nextCode($tokens, $i + 1);

                    if ($name !== null && in_array($tokens[$name]->id, [T_NAME_QUALIFIED, T_STRING], true)) {
                        $namespace = $tokens[$name]->text;
                    }

                    continue;
                }

                if ($token->id === T_USE && $this->isTopLevelImport($tokens, $i)) {
                    $name = $this->nextCode($tokens, $i + 1);

                    if ($name !== null && in_array($tokens[$name]->id, [T_NAME_QUALIFIED, T_STRING], true)) {
                        $fqcn = ltrim($tokens[$name]->text, '\\');
                        $alias = substr($fqcn, (int) strrpos($fqcn, '\\') + (str_contains($fqcn, '\\') ? 1 : 0));
                        $after = $this->nextCode($tokens, $name + 1);

                        if ($after !== null && $tokens[$after]->id === T_AS) {
                            $aliasToken = $this->nextCode($tokens, $after + 1);
                            $alias = $aliasToken !== null ? $tokens[$aliasToken]->text : $alias;
                        }

                        $imports[$alias] = $fqcn;
                    }

                    continue;
                }

                if (! in_array($token->id, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING], true)) {
                    continue;
                }

                $colon = $this->nextCode($tokens, $i + 1);

                if ($colon === null || $tokens[$colon]->id !== T_DOUBLE_COLON) {
                    continue;
                }

                $member = $this->nextCode($tokens, $colon + 1);

                // ::class is T_CLASS and ::$property is T_VARIABLE, so neither gets here.
                if ($member === null || $tokens[$member]->id !== T_STRING) {
                    continue;
                }

                $after = $this->nextCode($tokens, $member + 1);

                if ($after !== null && $tokens[$after]->text === '(') {
                    continue; // a static method: ::from(), ::cases(), ::values()
                }

                $name = $token->text;

                if ($token->id === T_NAME_FULLY_QUALIFIED) {
                    $enum = ltrim($name, '\\');
                } elseif ($token->id === T_NAME_QUALIFIED) {
                    $first = substr($name, 0, (int) strpos($name, '\\'));
                    $enum = isset($imports[$first]) ? $imports[$first].substr($name, strlen($first)) : $namespace.'\\'.$name;
                } else {
                    if (in_array(strtolower($name), ['self', 'static', 'parent'], true)) {
                        continue;
                    }

                    $enum = $imports[$name] ?? ($namespace !== '' ? $namespace.'\\'.$name : $name);
                }

                if (! isset($enums[$enum])) {
                    continue;
                }

                if (! isset($enums[$enum][$tokens[$member]->text])) {
                    $violations[] = [
                        'enum' => $enum,
                        'member' => $tokens[$member]->text,
                        'file' => str_replace('\\', '/', substr($path, strlen($root) + 1)),
                        'line' => $tokens[$member]->line,
                    ];
                }
            }
        }

        return $violations;
    }

    /**
     * @param  list<string>  $files
     * @return array<string, array<string, true>>  enum FQCN => its declared cases and constants
     */
    private function declaredEnums(array $files): array
    {
        $enums = [];
        $enumToken = defined('T_ENUM') ? T_ENUM : -1;

        foreach ($files as $path) {
            $tokens = PhpToken::tokenize((string) file_get_contents($path));
            $namespace = '';
            $count = count($tokens);

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];

                if ($token->id === T_NAMESPACE) {
                    $name = $this->nextCode($tokens, $i + 1);

                    if ($name !== null && in_array($tokens[$name]->id, [T_NAME_QUALIFIED, T_STRING], true)) {
                        $namespace = $tokens[$name]->text;
                    }

                    continue;
                }

                if ($token->id !== $enumToken) {
                    continue;
                }

                $previous = $this->previousCode($tokens, $i - 1);

                if ($previous !== null && in_array($tokens[$previous]->id, [T_DOUBLE_COLON, T_NEW], true)) {
                    continue;
                }

                $name = $this->nextCode($tokens, $i + 1);

                if ($name === null || $tokens[$name]->id !== T_STRING) {
                    continue;
                }

                $open = $name;

                while ($open < $count && $tokens[$open]->text !== '{') {
                    $open++;
                }

                $members = [];
                $depth = 0;

                for ($m = $open; $m < $count; $m++) {
                    $inner = $tokens[$m];

                    if ($inner->text === '{' || $inner->id === T_CURLY_OPEN || $inner->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                        $depth++;

                        continue;
                    }

                    if ($inner->text === '}') {
                        $depth--;

                        if ($depth === 0) {
                            break;
                        }

                        continue;
                    }

                    if ($depth !== 1 || ! in_array($inner->id, [T_CASE, T_CONST], true)) {
                        continue;
                    }

                    // The declared name is the last identifier before "=", ";" or ":" (typed constants have a type first).
                    $declared = null;

                    for ($r = $m + 1; $r < $count && ! in_array($tokens[$r]->text, ['=', ';', ':'], true); $r++) {
                        if ($tokens[$r]->id === T_STRING) {
                            $declared = $tokens[$r]->text;
                        }
                    }

                    if ($declared !== null) {
                        $members[$declared] = true;
                    }
                }

                $enums[($namespace !== '' ? $namespace.'\\' : '').$tokens[$name]->text] = $members;
            }
        }

        return $enums;
    }

    /**
     * A `use` at file level is an import; inside a class body it is a trait.
     *
     * @param  list<PhpToken>  $tokens
     */
    private function isTopLevelImport(array $tokens, int $position): bool
    {
        $depth = 0;

        for ($i = 0; $i < $position; $i++) {
            if ($tokens[$i]->text === '{' || $tokens[$i]->id === T_CURLY_OPEN || $tokens[$i]->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($tokens[$i]->text === '}') {
                $depth--;
            }
        }

        return $depth === 0;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private function nextCode(array $tokens, int $from): ?int
    {
        for ($i = $from, $count = count($tokens); $i < $count; $i++) {
            if (! $tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    private function previousCode(array $tokens, int $from): ?int
    {
        for ($i = $from; $i >= 0; $i--) {
            if (! $tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }
}
