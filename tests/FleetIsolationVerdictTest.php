<?php

namespace Tests\MyAdmin\Plugins;

use PHPUnit\Framework\TestCase;

/**
 * Pins the verdict of `tools/fleet-test.sh --verify-isolation`.
 *
 * The check exists to rule out a false pass, so the one thing it must never do is call a run
 * that tested nothing a pass. It used to count every repo that did not pass as "detected", so a
 * run with no GitHub access (every clone failed) reported "detected by 69 of 69" and exited 0.
 * These run the real verdict script against result and log files laid out as the runner writes
 * them; no clone, no network.
 *
 * @coversNothing
 */
class FleetIsolationVerdictTest extends TestCase
{
    /** @var string */
    private $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir().'/fleet-verdict-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($this->work.'/results', 0777, true);
        mkdir($this->work.'/logs', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->work.'/results/*') ?: [], glob($this->work.'/logs/*') ?: []) as $file) {
            unlink($file);
        }
        rmdir($this->work.'/results');
        rmdir($this->work.'/logs');
        rmdir($this->work);
    }

    private function repo(string $name, string $status, string $log): void
    {
        file_put_contents(
            $this->work.'/results/'.$name.'.json',
            json_encode(['repo' => $name, 'package' => 'detain/'.$name, 'status' => $status, 'summary' => ''])."\n"
        );
        file_put_contents($this->work.'/logs/'.$name.'.log', $log);
    }

    private function canaryFailure(): string
    {
        return "There was 1 failure:\n\n1) Tests\\ContractTest::testPluginSatisfiesContractAssertion\n"
            ."HARNESS ISOLATION CANARY\n\nFAILURES!\nTests: 40, Assertions: 0, Failures: 40.\n";
    }

    /**
     * @return array{0:int,1:string}
     */
    private function verdict(int $total): array
    {
        $script = dirname(__DIR__).'/tools/fleet-isolation-verdict.php';
        exec(
            escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' '.escapeshellarg($this->work).' '.$total.' 2>&1',
            $output,
            $code
        );
        return [$code, implode("\n", $output)];
    }

    public function testEveryRepoFailingOnTheCanaryPasses(): void
    {
        $this->repo('a-module', 'fail', $this->canaryFailure());
        $this->repo('b-module', 'fail', $this->canaryFailure());

        [$code, $output] = $this->verdict(2);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('detected by 2 of 2 repos', $output);
    }

    public function testACloneFailureIsNotADetection(): void
    {
        $this->repo('a-module', 'fail', $this->canaryFailure());
        $this->repo('b-module', 'clone_failed', "fatal: could not read Username for 'https://github.com'\n");

        [$code, $output] = $this->verdict(2);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('only 1 of 2 repos failed on the canary', $output);
        $this->assertMatchesRegularExpression('/b-module\s+clone_failed/', $output);
    }

    public function testARunWhereEveryCloneFailedIsNeverAPass(): void
    {
        foreach (['a-module', 'b-module', 'c-module'] as $name) {
            $this->repo($name, 'clone_failed', "fatal: repository not found\n");
        }

        [$code, $output] = $this->verdict(3);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('only 0 of 3 repos failed on the canary', $output);
    }

    public function testAnInstallFailureIsNotADetectionEvenIfItsLogMentionsTheCanary(): void
    {
        $this->repo('a-module', 'install_failed', "Problem 1\n  ... HARNESS ISOLATION CANARY ...\n");

        [$code, $output] = $this->verdict(1);

        $this->assertSame(1, $code, $output);
        $this->assertMatchesRegularExpression('/a-module\s+install_failed/', $output);
    }

    public function testARedThatIsNotTheCanaryIsNotADetection(): void
    {
        $this->repo('a-module', 'fail', "1) Tests\\ContractTest::testSomething\nFailed asserting that false is true.\n");

        [$code, $output] = $this->verdict(1);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('fail, but not on the canary', $output);
    }

    public function testAllGreenMeansTheClonesDoNotReadTheCopiedHarness(): void
    {
        $this->repo('a-module', 'pass', "OK (40 tests, 120 assertions)\n");
        $this->repo('b-module', 'pass', "OK (40 tests, 120 assertions)\n");

        [$code, $output] = $this->verdict(2);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('the clones are not', $output);
    }

    public function testASelectedRepoWithNoResultIsNotADetection(): void
    {
        $this->repo('a-module', 'fail', $this->canaryFailure());

        [$code, $output] = $this->verdict(2);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('1 selected repo(s) wrote no result at all', $output);
    }

    /**
     * A work dir reused from an earlier run still holds that run's results: a canary failure of a
     * repo this run never selected must not stand in for one this run could not test.
     */
    public function testResultsOfReposNotSelectedAreNeverADetection(): void
    {
        $this->repo('w-module', 'fail', $this->canaryFailure());
        $this->repo('y-module', 'fail', $this->canaryFailure());
        $this->repo('x-module', 'clone_failed', "fatal: repository not found\n");
        $this->repo('z-module', 'clone_failed', "fatal: repository not found\n");

        [$code, $output] = $this->verdict(2);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('4 results for 2 selected repos', $output);
        $this->assertStringContainsString('rerun with a fresh --work', $output);
        $this->assertStringNotContainsString('check passed', $output);
    }

    /**
     * Even when every result counts as a detection, one result too many means some of them are
     * not this run's.
     */
    public function testOneStaleCanaryResultTooManyFailsTheCheck(): void
    {
        $this->repo('a-module', 'fail', $this->canaryFailure());
        $this->repo('b-module', 'fail', $this->canaryFailure());

        [$code, $output] = $this->verdict(1);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('2 results for 1 selected repos', $output);
    }

    /**
     * "Detected by 0 of 0" would be a pass that tested nothing, so a selection of no repos is
     * bad usage.
     */
    public function testNoSelectedReposIsAUsageErrorNeverAPass(): void
    {
        [$code, $output] = $this->verdict(0);

        $this->assertSame(2, $code, $output);
        $this->assertStringContainsString('usage:', $output);
        $this->assertStringNotContainsString('check passed', $output);
    }

    /**
     * A result file that is not valid JSON (a run killed mid-write) says nothing about the repo,
     * even when its log holds the canary.
     */
    public function testAnUnreadableResultIsNotADetectionEvenNextToACanaryLog(): void
    {
        $this->repo('a-module', 'fail', $this->canaryFailure());
        file_put_contents($this->work.'/results/b-module.json', '{"repo":"b-module","status":"fa');
        file_put_contents($this->work.'/logs/b-module.log', $this->canaryFailure());

        [$code, $output] = $this->verdict(2);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('only 1 of 2 repos failed on the canary', $output);
        $this->assertMatchesRegularExpression('/b-module\s+unreadable_result/', $output);
    }

    public function testTheRunnerDelegatesItsIsolationVerdictToTheScript(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__).'/tools/fleet-test.sh');

        $this->assertStringContainsString('tools/fleet-isolation-verdict.php" "$WORK" "$total"', $source);
        $this->assertStringNotContainsString('detected by $bad of $total', $source, 'not-pass is not detected');
    }
}
