<?php

namespace Tests\MyAdmin\Plugins;

use PHPUnit\Framework\TestCase;

/**
 * Pins what `tools/fleet-test.sh` does with its work dir, by running the real script.
 *
 *  - A `--work` dir that is not empty is refused (exit 2) before anything runs: an earlier run's
 *    results/ and logs/ there would be read as this run's, and a stale canary would count as a
 *    detection by a repo this run never tested.
 *  - `--verify-isolation` keeps the logs when the verdict fails, and removes its own temporary
 *    work dir only when the verdict passes.
 *
 * No network: the refusal tests stop before the manifest's repos are touched, and the end-to-end
 * tests run a copy of the runner whose manifest names a local git repository, with a stub
 * `composer` on PATH that installs a stub `vendor/bin/phpunit`. That phpunit fails on the canary
 * exactly when the copied harness holds it, as a real plugin suite does.
 *
 * @coversNothing
 */
class FleetTestRunnerTest extends TestCase
{
    /** @var string */
    private $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/fleet-runner-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/bin', 0777, true);
        mkdir($this->base.'/tmp', 0777, true);
        $composer = <<<'SH'
#!/usr/bin/env bash
# stub composer: every command succeeds; `require` fails when STUB_REQUIRE=fail, otherwise it
# installs a phpunit that fails on the canary exactly when the copied harness holds it
[ "$1" = require ] || exit 0
[ "${STUB_REQUIRE:-ok}" = ok ] || { echo "stub composer: install refused"; exit 1; }
for a in "$@"; do case "$a" in --working-dir=*) wd="${a#*=}" ;; esac; done
mkdir -p "$wd/vendor/bin"
cat >"$wd/vendor/bin/phpunit" <<'PHPUNIT'
#!/usr/bin/env bash
if grep -q 'HARNESS ISOLATION CANARY' "$SUBJECT/src/Testing/PluginContractTestCase.php"; then
  printf '1) Tests\\ContractTest::testPluginSatisfiesContractAssertion\nHARNESS ISOLATION CANARY\n\nFAILURES!\nTests: 1, Assertions: 0, Failures: 1.\n'
  exit 1
fi
printf 'OK (1 test, 1 assertion)\n'
exit 0
PHPUNIT
chmod +x "$wd/vendor/bin/phpunit"
exit 0

SH;
        file_put_contents($this->base.'/bin/composer', $composer);
        chmod($this->base.'/bin/composer', 0755);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->base);
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path.'/'.$entry);
            }
        }
        rmdir($path);
    }

    /**
     * Runs a fleet-test.sh with the stub composer first on PATH and TMPDIR inside the fixture.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $env
     * @return array{0:int,1:string}
     */
    private function runScript(string $script, array $args, array $env = []): array
    {
        $env += [
            'PATH' => $this->base.'/bin:'.(string)getenv('PATH'),
            'TMPDIR' => $this->base.'/tmp',
            // the runner appends its matrix to $GITHUB_STEP_SUMMARY; under Actions that is the real job summary
            'GITHUB_STEP_SUMMARY' => '',
        ];
        $command = 'env';
        foreach ($env as $name => $value) {
            $command .= ' '.escapeshellarg($name.'='.$value);
        }
        $command .= ' bash '.escapeshellarg($script);
        foreach ($args as $arg) {
            $command .= ' '.escapeshellarg($arg);
        }
        exec($command.' 2>&1', $output, $code);
        return [$code, implode("\n", $output)];
    }

    private function realRunner(): string
    {
        return dirname(__DIR__).'/tools/fleet-test.sh';
    }

    /**
     * @param array<int,string> $args
     */
    private function git(string $dir, array $args): void
    {
        $command = 'git -C '.escapeshellarg($dir).' -c user.name=fleet-test -c user.email=fleet-test@example.invalid'
            .' -c commit.gpgsign=false';
        foreach ($args as $arg) {
            $command .= ' '.escapeshellarg($arg);
        }
        exec($command.' 2>&1', $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));
    }

    /**
     * A copy of the runner (with the verdict script and the real harness driver it plants the
     * canary in) under a tagged git root, whose manifest names one local plugin repository.
     *
     * @return string the copied runner
     */
    private function fixtureRunner(): string
    {
        if (trim((string)shell_exec('command -v git')) === '') {
            $this->markTestSkipped('git is not on PATH');
        }
        $source = dirname(__DIR__);
        $plugin = $this->base.'/plugin-module';
        mkdir($plugin);
        file_put_contents($plugin.'/phpunit.xml', "<phpunit/>\n");
        $this->git($plugin, ['init', '-q', '-b', 'master']);
        $this->git($plugin, ['add', '-A']);
        $this->git($plugin, ['commit', '-q', '-m', 'fixture plugin']);

        $root = $this->base.'/root';
        mkdir($root.'/tools', 0777, true);
        mkdir($root.'/src/Testing', 0777, true);
        copy($source.'/tools/fleet-test.sh', $root.'/tools/fleet-test.sh');
        copy($source.'/tools/fleet-isolation-verdict.php', $root.'/tools/fleet-isolation-verdict.php');
        copy($source.'/src/Testing/PluginContractTestCase.php', $root.'/src/Testing/PluginContractTestCase.php');
        file_put_contents($root.'/tools/fleet-repos.json', json_encode(['repos' => [
            ['repo' => $plugin, 'branch' => 'master', 'package' => 'detain/plugin-module'],
        ]]));
        $this->git($root, ['init', '-q']);
        $this->git($root, ['add', '-A']);
        $this->git($root, ['commit', '-q', '-m', 'fixture installer']);
        $this->git($root, ['tag', 'v9.9.9']);
        return $root.'/tools/fleet-test.sh';
    }

    /**
     * @return array<int,string> the runner's own work dirs left under TMPDIR
     */
    private function leftoverWorkDirs(): array
    {
        return glob($this->base.'/tmp/fleet-*') ?: [];
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function workDirLayoutsThatAreNotEmpty(): array
    {
        return [
            'an earlier run\'s canary result' => ['results/x-module.json'],
            'an earlier run\'s log only' => ['logs/x-module.log'],
            'any file at all' => ['notes.txt'],
        ];
    }

    /**
     * @dataProvider workDirLayoutsThatAreNotEmpty
     */
    public function testAWorkDirThatIsNotEmptyIsRefusedBeforeAnythingRuns(string $file): void
    {
        $work = $this->base.'/work';
        mkdir(dirname($work.'/'.$file), 0777, true);
        file_put_contents(
            $work.'/'.$file,
            '{"repo":"x-module","package":"detain/x-module","status":"fail","summary":""}'."\nHARNESS ISOLATION CANARY\n"
        );
        $before = self::listTree($work);

        // --only names no repo, so even a runner that skipped the check would stop before a clone
        [$code, $output] = $this->runScript($this->realRunner(), ['--verify-isolation', '--only=no-such-repo', '--work='.$work]);

        $this->assertSame(2, $code, $output);
        $this->assertStringContainsString('work dir '.$work.' is not empty', $output);
        $this->assertStringContainsString('pass a fresh --work', $output);
        $this->assertSame($before, self::listTree($work), 'a refused run writes nothing into the dir');
    }

    public function testAPlainFileGivenAsTheWorkDirIsRefused(): void
    {
        $work = $this->base.'/work';
        file_put_contents($work, "not a dir\n");

        [$code, $output] = $this->runScript($this->realRunner(), ['--only=no-such-repo', '--work='.$work]);

        $this->assertSame(2, $code, $output);
        $this->assertStringContainsString('is not empty', $output);
    }

    /**
     * A dir whose listing cannot be read may hold anything, so it is refused too (as root the
     * listing succeeds and shows the file, with the same result).
     */
    public function testAWorkDirThatCannotBeListedIsRefused(): void
    {
        $work = $this->base.'/work';
        mkdir($work);
        file_put_contents($work.'/old.log', "HARNESS ISOLATION CANARY\n");
        chmod($work, 0);
        try {
            [$code, $output] = $this->runScript($this->realRunner(), ['--only=no-such-repo', '--work='.$work]);
        } finally {
            chmod($work, 0755);
        }

        $this->assertSame(2, $code, $output);
        $this->assertStringContainsString('is not empty', $output);
    }

    /**
     * An empty dir is fresh (what `mktemp -d` gives), so it passes the check; the run then stops
     * at the selection, still before any clone.
     */
    public function testAnEmptyWorkDirIsAccepted(): void
    {
        $work = $this->base.'/work';
        mkdir($work);

        [$code, $output] = $this->runScript($this->realRunner(), ['--only=no-such-repo', '--work='.$work]);

        $this->assertSame(2, $code, $output);
        $this->assertStringContainsString('no repos selected', $output);
        $this->assertStringNotContainsString('is not empty', $output);
    }

    public function testAFailedIsolationVerdictKeepsTheLogs(): void
    {
        $runner = $this->fixtureRunner();

        [$code, $output] = $this->runScript($runner, ['--verify-isolation'], ['STUB_REQUIRE' => 'fail']);

        $this->assertSame(1, $code, $output);
        $this->assertMatchesRegularExpression('/plugin-module\s+install_failed/', $output);
        $this->assertStringContainsString('logs kept: ', $output);
        $work = $this->leftoverWorkDirs();
        $this->assertCount(1, $work, $output);
        $this->assertStringContainsString('logs kept: '.$work[0].'/logs/', $output);
        $this->assertStringContainsString('stub composer: install refused', (string)file_get_contents($work[0].'/logs/plugin-module.log'));
    }

    public function testAPassedIsolationVerdictRemovesItsOwnWorkDir(): void
    {
        $runner = $this->fixtureRunner();

        [$code, $output] = $this->runScript($runner, ['--verify-isolation']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('detected by 1 of 1 repos (each failed on the canary)', $output);
        $this->assertSame([], $this->leftoverWorkDirs(), $output);
    }

    public function testAPassedIsolationVerdictKeepsAGivenWorkDir(): void
    {
        $runner = $this->fixtureRunner();
        $work = $this->base.'/work';

        [$code, $output] = $this->runScript($runner, ['--verify-isolation', '--work='.$work]);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('HARNESS ISOLATION CANARY', (string)file_get_contents($work.'/logs/plugin-module.log'));
        $this->assertStringContainsString('"status":"fail"', (string)file_get_contents($work.'/results/plugin-module.json'));
    }

    /**
     * Without --verify-isolation nothing is planted, so the same fixture passes: the canary, and
     * nothing else, is what failed the run above.
     */
    public function testANormalRunOfTheSameFixturePasses(): void
    {
        $runner = $this->fixtureRunner();

        [$code, $output] = $this->runScript($runner, []);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('pass=1  not-pass=0  of 1', $output);
        $this->assertSame([], $this->leftoverWorkDirs(), $output);
    }

    /**
     * @return array<int,string>
     */
    private static function listTree(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $file) {
            $files[] = substr((string)$file, strlen($dir));
        }
        sort($files);
        return $files;
    }
}
