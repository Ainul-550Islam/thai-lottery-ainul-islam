<?php

declare(strict_types=1);

namespace Tests\Unit\PlaceBet;

use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * tools/pack-lane-files.php makes the one zip of source files that is shared to finish the PCSO 6D lane work. The
 * property that matters is what it NEVER puts in: secrets, keys, .env files, vendor code and anything unrelated.
 */
final class PackLaneFilesTest extends TestCase
{
    private string $project;

    private string $tree = '';

    protected function setUp(): void
    {
        $this->project = str_replace('\\', '/', dirname(__DIR__, 3));
        $this->tree = sys_get_temp_dir().'/pack-lane-'.bin2hex(random_bytes(5));

        $files = [
            'app/Services/LotteryGames/GameRegistry.php' => '<?php // registry',
            'app/DTOs/LotteryGames/GameDefinition.php' => '<?php // definition',
            'app/Services/Lottery/PcsoLotteryService.php' => '<?php // pcso',
            'app/Models/Draw.php' => '<?php // draw',
            'app/Console/Commands/ImportGameResults.php' => '<?php // command',
            'app/Http/Controllers/Api/V1/GameBetController.php' => '<?php // controller',
            'config/lottery_games.php' => "<?php\nreturn ['speed_88' => []];\n",
            'config/lottery.php' => '<?php return [];',
            'config/app.php' => '<?php return [];',
            'config/services.php' => '<?php return [];',
            'database/migrations/2026_01_01_000000_create_game_draws_table.php' => '<?php // game draws',
            'database/migrations/2026_01_01_000001_create_blog_posts_table.php' => '<?php // unrelated',
            'routes/console.php' => '<?php // schedule',
            'bootstrap/app.php' => '<?php // bootstrap',
            'bootstrap/providers.php' => '<?php // other bootstrap file',
            'tests/Unit/LotteryGamesRegistryTest.php' => '<?php // lane test',
            'tests/Unit/BlogPostTest.php' => '<?php // unrelated test',
            // never packed:
            '.env' => "APP_KEY=base64:abc\nDB_PASSWORD=hunter2hunter2\n",
            'app/Models/.env.backup' => 'SECRET=1',
            'app/Models/.env.php' => '<?php return ["SECRET" => "1"];',
            'vendor/laravel/framework/src/Foo.php' => '<?php // vendor',
            'node_modules/pkg/index.php' => '<?php // node',
            'storage/logs/laravel.php' => '<?php // storage',
            'app/Models/Gateway.php' => "<?php\nreturn ['api_key' => 'sk_live_abcdefghijklmnopqrstuv'];\n",
            'app/Models/Hardcoded.php' => "<?php\nreturn ['password' => 'aVeryLongLiteralPassword123'];\n",
            'app/Models/Keys.php' => "<?php\n// -----BEGIN RSA PRIVATE KEY-----\n",
            'app/Models/server.pem' => '-----BEGIN PRIVATE KEY-----',
            'app/Models/Huge.php' => '<?php // '.str_repeat('x', 1_600_000),
            'app/Models/notes.txt' => 'not php',
        ];

        foreach ($files as $path => $content) {
            if (! is_dir(dirname($this->tree.'/'.$path))) {
                mkdir(dirname($this->tree.'/'.$path), 0777, true);
            }

            file_put_contents($this->tree.'/'.$path, $content);
        }
    }

    protected function tearDown(): void
    {
        $this->remove($this->tree);
    }

    public function test_it_packs_the_lane_source_and_what_surrounds_it(): void
    {
        $entries = $this->pack();

        foreach ([
            'app/Services/LotteryGames/GameRegistry.php',
            'app/DTOs/LotteryGames/GameDefinition.php',
            'app/Services/Lottery/PcsoLotteryService.php',
            'app/Models/Draw.php',
            'app/Console/Commands/ImportGameResults.php',
            'app/Http/Controllers/Api/V1/GameBetController.php',
            'config/lottery_games.php',
            'config/lottery.php',
            'database/migrations/2026_01_01_000000_create_game_draws_table.php',
            'routes/console.php',
            'bootstrap/app.php',
            'tests/Unit/LotteryGamesRegistryTest.php',
            'PACKED_FILES.txt',
        ] as $path) {
            $this->assertContains($path, $entries, $path.' must be in the zip');
        }
    }

    public function test_it_leaves_out_what_is_unrelated_to_the_lane(): void
    {
        $entries = $this->pack();

        foreach (['config/app.php', 'config/services.php', 'database/migrations/2026_01_01_000001_create_blog_posts_table.php', 'bootstrap/providers.php', 'tests/Unit/BlogPostTest.php'] as $path) {
            $this->assertNotContains($path, $entries, $path.' is not part of the lane');
        }
    }

    public function test_it_never_packs_secrets_keys_vendor_code_or_what_is_not_php_source(): void
    {
        $entries = $this->pack();

        foreach ([
            '.env',
            'app/Models/.env.backup',
            'app/Models/.env.php',
            'vendor/laravel/framework/src/Foo.php',
            'node_modules/pkg/index.php',
            'storage/logs/laravel.php',
            'app/Models/Gateway.php',
            'app/Models/Hardcoded.php',
            'app/Models/Keys.php',
            'app/Models/server.pem',
            'app/Models/Huge.php',
            'app/Models/notes.txt',
        ] as $path) {
            $this->assertNotContains($path, $entries, $path.' must never be packed');
        }

        // and no byte of any secret is inside any packed file
        $zip = new ZipArchive;
        $zip->open($this->tree.'/out.zip');

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $content = (string) $zip->getFromIndex($i);

            foreach (['hunter2hunter2', 'sk_live_', 'PRIVATE KEY', 'aVeryLongLiteralPassword123', 'APP_KEY'] as $secret) {
                $this->assertStringNotContainsString($secret, $content, (string) $zip->getNameIndex($i).' holds '.$secret);
            }
        }

        $zip->close();
    }

    public function test_it_names_every_file_it_skipped_and_why(): void
    {
        $output = $this->runPacker(['--root='.$this->tree, '--out='.$this->tree.'/out.zip']);

        $this->assertStringContainsString('app/Models/Gateway.php  — looks like it contains a live payment key', $output);
        $this->assertStringContainsString('app/Models/Hardcoded.php  — looks like it contains a long password or secret written into the code', $output);
        $this->assertStringContainsString('app/Models/Keys.php  — looks like it contains a private key block', $output);
        $this->assertStringContainsString('app/Models/.env.php  — a file that may hold secrets or keys by its name', $output);
        $this->assertStringContainsString('app/Models/Huge.php  — larger than 1500 KB', $output);
    }

    public function test_the_list_option_writes_nothing(): void
    {
        $output = $this->runPacker(['--root='.$this->tree, '--list']);

        $this->assertStringContainsString('app/Models/Draw.php', $output);
        $this->assertFileDoesNotExist($this->tree.'/lane-files.zip');
    }

    public function test_the_manifest_inside_the_zip_lists_every_packed_file_with_its_hash(): void
    {
        $this->pack();

        $zip = new ZipArchive;
        $zip->open($this->tree.'/out.zip');
        $manifest = (string) $zip->getFromName('PACKED_FILES.txt');

        $this->assertStringContainsString('app/Models/Draw.php  '.strlen('<?php // draw').'  '.sha1('<?php // draw'), $manifest);
        $this->assertStringNotContainsString('.env', $manifest);
        $zip->close();
    }

    public function test_it_also_writes_the_zip_without_the_zip_extension(): void
    {
        $output = $this->runPacker(['--root='.$this->tree, '--out='.$this->tree.'/phar.zip', '--engine=phar']);

        $this->assertStringContainsString('phar)', $output);

        $zip = new ZipArchive;

        $this->assertTrue($zip->open($this->tree.'/phar.zip') === true, 'the phar-written file is a real zip');
        $this->assertNotFalse($zip->locateName('app/Models/Draw.php'));
        $this->assertNotFalse($zip->locateName('PACKED_FILES.txt'));
        $this->assertFalse($zip->locateName('.env'));
        $zip->close();
    }

    public function test_it_refuses_to_run_outside_a_project(): void
    {
        $empty = sys_get_temp_dir().'/pack-lane-empty-'.bin2hex(random_bytes(4));
        mkdir($empty);

        $output = $this->runPacker(['--root='.$empty], $code);
        rmdir($empty);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('run this from the project root', $output);
    }

    /**
     * @return list<string> the paths inside the zip
     */
    private function pack(): array
    {
        $this->runPacker(['--root='.$this->tree, '--out='.$this->tree.'/out.zip']);

        $zip = new ZipArchive;

        $this->assertTrue($zip->open($this->tree.'/out.zip') === true, 'the packer must write a zip');

        $entries = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = (string) $zip->getNameIndex($i);
        }

        $zip->close();

        return $entries;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function runPacker(array $arguments, ?int &$code = null): string
    {
        $process = proc_open(
            array_merge([PHP_BINARY, $this->project.'/tools/pack-lane-files.php'], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        $this->assertIsResource($process);

        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return $output;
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
