<?php

namespace Tests\MyAdmin\Plugins\Testing\Contract;

use MyAdmin\Plugins\Loader;
use MyAdmin\Plugins\Testing\Contract\Finding;
use MyAdmin\Plugins\Testing\Contract\PluginSubject;
use MyAdmin\Plugins\Testing\Contract\TierB11RecordingLoader;
use MyAdmin\Plugins\Testing\Contract\TierB11RouteCallScanner;
use MyAdmin\Plugins\Testing\Contract\TierB11RoutesWellFormed;
use MyAdmin\Plugins\Testing\FleetMatrix;
use PHPUnit\Framework\TestCase;

/**
 * Test suite for Tier-B-11.
 *
 * Fixture plugins are written to real files under sys_get_temp_dir() rather than declared
 * inline, for two reasons. The inspector's source-scan mode reads
 * `ReflectionClass::getFileName()`, so inline fixtures would all share this test file and
 * every scan would see every other fixture's route calls. And a plugin package is what the
 * inspector is modelled on, so a fixture that is one is a truer test than one that is not.
 *
 * @covers \MyAdmin\Plugins\Testing\Contract\TierB11RoutesWellFormed
 * @covers \MyAdmin\Plugins\Testing\Contract\TierB11RecordingLoader
 * @covers \MyAdmin\Plugins\Testing\Contract\TierB11RouteCallScanner
 * @covers \MyAdmin\Plugins\Testing\Contract\SubjectEvent
 */
class TierB11RoutesWellFormedTest extends TestCase
{
    /** @var string */
    private $root;

    /** @var TierB11RoutesWellFormed */
    private $inspector;

    /** @var int keeps every fixture class name unique; a collision in one process is fatal */
    private static $seq = 0;

    /** @var \Composer\Autoload\ClassLoader[] fixture autoloaders, unregistered in tearDown() */
    private $classLoaders = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/tierb11_'.getmypid().'_'.uniqid();
        mkdir($this->root, 0777, true);
        $this->inspector = new TierB11RoutesWellFormed();
        TierB11RouteCallScanner::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->classLoaders as $loader) {
            $loader->unregister();
        }
        $this->classLoaders = [];
        $this->rrmdir($this->root);
        TierB11RouteCallScanner::reset();
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $entry) {
            $path = $dir.'/'.$entry;
            is_dir($path) && !is_link($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * Writes and loads a fixture plugin package, returning its class name.
     *
     * @param string $body    statements for the requirements handler; `$loader` is in scope
     * @param array  $options paramType, handlerName, hooks, extra, uses (statements after the
     *                        namespace line), after (code after the Plugin class)
     */
    private function makePlugin(string $body, array $options = []): string
    {
        $namespace = 'TierB11Fixture'.getmypid().'x'.(++self::$seq);
        $dir = $this->root.'/pkg'.self::$seq.'/src';
        mkdir($dir, 0777, true);
        $paramType = $options['paramType'] ?? '';
        $handler = $options['handlerName'] ?? 'getRequirements';
        $hooks = isset($options['hooks'])
            ? "public static function getHooks() { return {$options['hooks']}; }"
            : '';
        $extra = $options['extra'] ?? '';
        $uses = $options['uses'] ?? '';
        $after = $options['after'] ?? '';
        $source = "<?php\nnamespace {$namespace};\n{$uses}\nclass Plugin\n{\n"
            ."    public static \$type = 'plugin';\n"
            .'    '.$extra."\n"
            .'    '.$hooks."\n"
            ."    public static function {$handler}({$paramType}\$event)\n"
            ."    {\n"
            ."        \$loader = \$event->getSubject();\n"
            .$body."\n"
            ."    }\n"
            ."}\n"
            .$after."\n";
        $file = $dir.'/Plugin.php';
        file_put_contents($file, $source);
        require $file;
        return $namespace.'\\Plugin';
    }

    /**
     * A plugin with no handler at all: nothing to require, nothing to load.
     */
    private function makeHandlerlessPlugin(): string
    {
        $namespace = 'TierB11Fixture'.getmypid().'x'.(++self::$seq);
        $dir = $this->root.'/pkg'.self::$seq.'/src';
        mkdir($dir, 0777, true);
        $file = $dir.'/Plugin.php';
        file_put_contents($file, "<?php\nnamespace {$namespace};\nclass Plugin { public static \$type = 'plugin'; }\n");
        require $file;
        return $namespace.'\\Plugin';
    }

    /**
     * @return Finding[]
     */
    private function inspect(string $class): array
    {
        return $this->inspector->inspect(new PluginSubject($class));
    }

    /**
     * @param Finding[] $findings
     * @return Finding[]
     */
    private function failures(array $findings): array
    {
        return array_values(array_filter($findings, function (Finding $finding) {
            return $finding->isFailure();
        }));
    }

    /**
     * @param Finding[] $findings
     * @return Finding[]
     */
    private function notices(array $findings): array
    {
        return array_values(array_filter($findings, function (Finding $finding) {
            return $finding->severity() === Finding::NOTICE;
        }));
    }

    /**
     * @param Finding[] $findings
     */
    private function messages(array $findings): string
    {
        return implode(' | ', array_map(function (Finding $finding) {
            return $finding->describe();
        }, $findings));
    }

    /**
     * Loads the stand-in for psr/http-server-handler's interface (this package does not install
     * it). Once loaded it stays for the process; the tests of an environment without it run in
     * a separate process.
     */
    private static function requireHandlerInterface(): void
    {
        require_once dirname(__DIR__, 2).'/Support/request-handler-interface-stub.php';
    }

    /**
     * PHP declaring a native handler class: implements the PSR-15 interface, never run.
     *
     * @param string $name    the class's short name
     * @param string $members extra members (a constructor, say)
     * @param string $head    what precedes `class` (`abstract`, `final`)
     */
    private static function handlerClass(string $name = 'Handler', string $members = '', string $head = ''): string
    {
        self::requireHandlerInterface();
        return "{$head} class {$name} implements \\Psr\\Http\\Server\\RequestHandlerInterface\n{\n    {$members}\n"
            ."    public function handle(\\Psr\\Http\\Message\\ServerRequestInterface \$request): \\Psr\\Http\\Message\\ResponseInterface\n"
            ."    {\n        throw new \\LogicException('a native handler is never run by B-11');\n    }\n}\n";
    }

    public function testWellFormedRoutesProduceNoFindings(): void
    {
        $class = $this->makePlugin("        \$loader->add_page_requirement('abuse', '/src/abuse.php');");

        $findings = $this->inspect($class);

        $this->assertSame([], $findings, 'a plugin registering one ordinary page must pass cleanly');
    }

    public function testCatalogueIdentityIsStable(): void
    {
        $this->assertSame('B-11', $this->inspector->id());
        $this->assertSame('Route registrations are well-formed', $this->inspector->title());
    }

    public function testDuplicatePathWithinOnePluginIsAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_page_requirement('abuse', '/src/abuse.php');\n"
            ."        \$loader->add_page_requirement('abuse', '/src/other.php');"
        );

        $failures = $this->failures($this->inspect($class));

        // add_page_requirement registers both /abuse and /admin/abuse, so a repeated call
        // collides twice.
        $this->assertCount(2, $failures, $this->messages($failures));
        $this->assertStringContainsString('registered more than once', $failures[0]->message());
        $this->assertSame('B-11', $failures[0]->assertion());
        $paths = [$failures[0]->context()['path'], $failures[1]->context()['path']];
        sort($paths);
        $this->assertSame(['/abuse', '/admin/abuse'], $paths);
    }

    public function testPathNotStartingWithASlashIsAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', 'thing', '', 'thing', ['GET']);"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('does not start with "/"', $failures[0]->message());
    }

    public function testUnknownHttpVerbIsAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', 'thing', '', '/thing', ['GET', 'FETCH']);"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('"FETCH"', $failures[0]->message());
    }

    public function testLowercaseVerbIsAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', 'thing', '', '/thing', ['get']);"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('"get"', $failures[0]->message());
    }

    public function testEmptyMethodListIsAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', 'thing', '', '/thing', []);"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('empty method list', $failures[0]->message());
    }

    public function testBareStringMethodIsANoticeAndNeverAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client_api', 'thing', '', '/apiv2/thing', 'GET');"
        );

        $findings = $this->inspect($class);

        $this->assertSame([], $this->failures($findings), $this->messages($findings));
        $notices = $this->notices($findings);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('bare string "GET"', $notices[0]->message());
        $this->assertFalse($notices[0]->isFailure(), 'the bare-string form must never fail a build');
    }

    public function testUnknownRouteTypeIsAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('clietn', 'thing', '', '/thing', ['GET']);"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('permission buckets', $failures[0]->message());
    }

    public function testEmptyHandlerIsAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', '', '', '/thing', ['GET']);"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('empty string', $failures[0]->message());
    }

    /**
     * The documented multi-verb convention: an array handler whose method is the literal
     * 'METHOD', which route.php rewrites to the lowercased request verb. It must be accepted,
     * not mistaken for a malformed callable or for an eighth HTTP verb.
     */
    public function testMultiVerbMethodConventionIsAccepted(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('admin_api', ['\\\\MyAdmin\\\\Api\\\\Thing', 'METHOD'], "
            ."'', '/apiv2/admin/thing', ['GET', 'POST', 'DELETE']);"
        );

        $findings = $this->inspect($class);

        $this->assertSame([], $findings, $this->messages($findings));
    }

    public function testMalformedHandlerArrayIsAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', ['\\\\Only\\\\One'], '', '/thing', ['GET']);"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('[class, method] pair', $failures[0]->message());
    }

    /**
     * Neither a pass nor a skip (R-4). No handler means no route registration means nothing of
     * B-11's kind in this package, and the check established that rather than failing to.
     */
    public function testPluginWithNoRequirementsHandlerIsNotApplicableRatherThanPassedOrSkipped(): void
    {
        $findings = $this->inspect($this->makeHandlerlessPlugin());

        $this->assertCount(1, $findings);
        $this->assertTrue($findings[0]->isNotApplicable(), 'a plugin with no handler must not read as a pass');
        $this->assertFalse($findings[0]->isSkipped(), 'nor as a check that could not run');
        $this->assertStringContainsString('no function.requirements handler', $findings[0]->message());
    }

    /**
     * The handler ran, every `$loader->` call was watched, and none of them registered a
     * route. That is an observation, so the cell is `o` and not `-`.
     */
    public function testPluginThatRegistersOnlyRequirementsIsNotApplicableRatherThanPassedOrSkipped(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_requirement('class.Thing', '/src/Thing.php');"
        );

        $findings = $this->inspect($class);

        $this->assertCount(1, $findings);
        $this->assertTrue($findings[0]->isNotApplicable());
        $this->assertFalse($findings[0]->isSkipped());
        $this->assertSame('plugin registers no routes', $findings[0]->message());
    }

    public function testUnloadableClassIsSkipped(): void
    {
        $findings = $this->inspect('TierB11\\Definitely\\Missing');

        $this->assertCount(1, $findings);
        $this->assertTrue($findings[0]->isSkipped());
        $this->assertStringContainsString('does not load', $findings[0]->message());
    }

    public function testHandlerBoundUnderANonConventionalNameIsStillFollowed(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', 'thing', '', 'thing', ['GET']);",
            [
                'handlerName' => 'wireRoutes',
                'hooks' => "['function.requirements' => [__CLASS__, 'wireRoutes']]",
            ]
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, 'the handler named by getHooks() must be the one executed');
        $this->assertStringContainsString('does not start with "/"', $failures[0]->message());
    }

    /**
     * A handler that cannot be invoked — here because its parameter type cannot be satisfied,
     * exactly as `GenericEvent` cannot be in this package — must fall back to the source scan
     * rather than silently reporting nothing.
     */
    public function testUninvokableHandlerFallsBackToSourceScan(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_page_requirement('abuse', '/src/abuse.php');\n"
            ."        \$loader->add_page_requirement('abuse', '/src/other.php');",
            ['paramType' => '\\DateTimeImmutable ']
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(2, $failures, $this->messages($failures));
        $this->assertSame('source-scan', $failures[0]->context()['mode']);
        $this->assertArrayHasKey('line', $failures[0]->context(), 'source-scan findings carry a source line');
    }

    public function testExecutionModeIsUsedWhenTheHandlerCanBeInvoked(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', 'thing', '', 'thing', ['GET']);"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures);
        $this->assertSame('execute', $failures[0]->context()['mode']);
    }

    /**
     * The two modes are only interchangeable if they observe the same thing. Verified on the
     * fleet across 52 packages and 443 registrations; pinned here so a change to either path
     * cannot quietly diverge.
     */
    public function testBothModesObserveTheSameRegistrations(): void
    {
        $body = "        \$loader->add_page_requirement('one', '/src/one.php');\n"
            ."        \$loader->add_admin_page_requirement('two', '/src/two.php');\n"
            ."        \$loader->add_requirement('class.Three', '/src/Three.php');\n"
            ."        \$loader->add_route_requirement('client_api', 'four', '', '/apiv2/four', ['GET', 'POST']);";

        $executed = new TierB11RecordingLoader();
        $executable = $this->makePlugin($body);
        $executable::getRequirements(new \MyAdmin\Plugins\Testing\Contract\SubjectEvent($executed));

        $scanned = new TierB11RecordingLoader();
        $scannable = $this->makePlugin($body, ['paramType' => '\\DateTimeImmutable ']);
        $file = (new \ReflectionClass($scannable))->getFileName();
        foreach (TierB11RouteCallScanner::scanFile($file) as $call) {
            $this->assertTrue($call['resolved'], 'literal call sites must all resolve');
            call_user_func_array([$scanned, $call['helper']], $call['args']);
        }

        $strip = function (array $rows): array {
            return array_map(function (array $row): array {
                unset($row['line']);
                return $row;
            }, $rows);
        };
        $this->assertSame($strip($executed->registrations()), $strip($scanned->registrations()));
        $this->assertSame(
            ['/one', '/admin/one', '/admin/two', '/apiv2/four'],
            array_column($executed->registrations(), 'path'),
            'add_page_requirement registers twice, add_admin_page_requirement once, add_requirement never'
        );
    }

    /**
     * Stays a skip after R-4, and the contrast with the test below is the whole point of the
     * fourth state. Here the scan found a route registration and could not read it: a route
     * may well exist and this inspector cannot say, which is a coverage hole. There, the scan
     * read the source cleanly and there was no registration to find.
     */
    public function testNonLiteralArgumentsAreSkippedRatherThanPassedOrCalledInapplicable(): void
    {
        $class = $this->makePlugin(
            "        \$name = 'thing';\n"
            ."        \$loader->add_page_requirement(\$name, '/src/thing.php');",
            ['paramType' => '\\DateTimeImmutable ']
        );

        $findings = $this->inspect($class);

        $this->assertCount(1, $findings);
        $this->assertTrue($findings[0]->isSkipped(), 'an unevaluable registration must not read as a pass');
        $this->assertFalse(
            $findings[0]->isNotApplicable(),
            'a registration this inspector cannot read is a blind spot, not an absent feature'
        );
        $this->assertStringContainsString('non-literal arguments', $findings[0]->message());
    }

    /**
     * Source-scan mode is a first-class observation mode, not a degraded one (see the
     * inspector's class docblock), so a clean scan that finds no call sites has reached a
     * verdict: this plugin registers no routes.
     */
    public function testSourceScanThatFindsNoRouteCallsIsNotApplicableRatherThanSkipped(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_requirement('class.Thing', '/src/Thing.php');",
            ['paramType' => '\\DateTimeImmutable ']
        );

        $findings = $this->inspect($class);

        $this->assertCount(1, $findings, $this->messages($findings));
        $this->assertTrue($findings[0]->isNotApplicable());
        $this->assertFalse($findings[0]->isSkipped());
        $this->assertSame('plugin registers no routes', $findings[0]->message());
        $this->assertSame('source-scan', $findings[0]->context()['mode'], 'the fallback mode really was used');
    }

    public function testCommentedOutRegistrationsAreNotScanned(): void
    {
        $class = $this->makePlugin(
            "        //\$loader->add_route_requirement('client', 'thing', '', 'thing', ['GET']);\n"
            ."        \$loader->add_page_requirement('real', '/src/real.php');",
            ['paramType' => '\\DateTimeImmutable ']
        );

        $findings = $this->inspect($class);

        $this->assertSame([], $findings, 'a commented-out call is not a registration: '.$this->messages($findings));
    }

    /**
     * The other half of using a tokeniser: a comment *inside* a call must not hide it. If
     * comment tokens survived into the scan they would break argument evaluation, and the
     * registration would silently degrade from "checked" to "could not be evaluated".
     */
    public function testInlineCommentsInsideARegistrationDoNotHideIt(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', /* handler */ 'thing', '', 'thing', ['GET']);",
            ['paramType' => '\\DateTimeImmutable ']
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, 'an inline comment must not cost us the registration');
        $this->assertStringContainsString('does not start with "/"', $failures[0]->message());
    }

    /**
     * Nine repos initialise a static from a bare constant that does not exist outside a
     * MyAdmin request, and reading any one static evaluates them all — so getHooks() throws.
     * The inspector must recover to the conventional handler name, not rethrow.
     */
    public function testGetHooksThrowingIsSurvivedRatherThanRethrown(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', 'thing', '', 'thing', ['GET']);",
            [
                'extra' => 'public static $settings = [TIER_B11_UNDEFINED_CONSTANT];',
                'hooks' => "['function.requirements' => [__CLASS__, 'getRequirements'], "
                    ."'poison' => self::\$settings]",
            ]
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, 'a throwing getHooks() must not cost us the check');
        $this->assertStringContainsString('does not start with "/"', $failures[0]->message());
    }

    /**
     * When the handler itself throws, execution is impossible and the source scan must still
     * report the defect rather than the plugin reading as a pass.
     */
    public function testHandlerThatThrowsFallsBackToSourceScan(): void
    {
        $class = $this->makePlugin(
            "        \$boom = self::\$settings;\n"
            ."        \$loader->add_route_requirement('client', 'thing', '', 'thing', ['GET']);",
            ['extra' => 'public static $settings = [TIER_B11_UNDEFINED_CONSTANT];']
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures);
        $this->assertSame('source-scan', $failures[0]->context()['mode']);
    }

    // -----------------------------------------------------------------------
    // Buffer discipline (R-8)
    // -----------------------------------------------------------------------

    /**
     * Execute mode runs plugin code, so a `function.requirements` handler with a stray echo
     * used to print straight into the PHPUnit process. `beStrictAboutOutputDuringTests` +
     * `failOnRisky` then failed *this* test with `R  This test printed output: …`, naming
     * neither the plugin nor the handler — the report B-15 exists to replace.
     */
    public function testRequirementsHandlerOutputIsCapturedRatherThanEscaping(): void
    {
        $class = $this->makePlugin(
            "        echo 'b11 requirements leak';\n"
            ."        \$loader->add_page_requirement('abuse', '/src/abuse.php');"
        );

        $level = ob_get_level();
        ob_start();
        $findings = $this->inspect($class);
        $escaped = ob_get_clean();

        $this->assertSame('', $escaped, 'the inspector must swallow the handler output, not re-emit it');
        $this->assertSame($level, ob_get_level());
        $this->assertNotSame([], $findings);
    }

    /**
     * Captured is not the same as reported. B-15 executes `getSettings()` and `getMenu()` and
     * never this handler, so B-11 is the only inspector in the catalogue that will ever see
     * these bytes — dropping them would be the swallowed evidence the harness exists to catch.
     */
    public function testEchoingRequirementsHandlerIsReportedAsAFailure(): void
    {
        $class = $this->makePlugin(
            "        echo 'b11 requirements leak';\n"
            ."        \$loader->add_page_requirement('abuse', '/src/abuse.php');"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('b11 requirements leak', $failures[0]->message());
        $this->assertStringContainsString('add_output()', $failures[0]->message());
        $this->assertSame(21, $failures[0]->context()['bytes']);
        $this->assertSame('execute', $failures[0]->context()['mode']);
    }

    /**
     * "Registers no routes" is not-applicable, and it must not absorb the print: the two are
     * separate observations and both are true. The failure still decides the cell — the matrix
     * requires *every* finding to be not-applicable before it will call a cell vacuous — so a
     * package that prints from a route-less handler stays red rather than going quiet.
     */
    public function testOutputIsReportedEvenWhenTheHandlerRegistersNoRoutes(): void
    {
        $class = $this->makePlugin("        echo 'b11 silent but noisy';");

        $findings = $this->inspect($class);

        $this->assertCount(2, $findings, $this->messages($findings));
        $this->assertTrue($findings[0]->isFailure(), 'the printed bytes are a defect and must be reported');
        $this->assertStringContainsString('b11 silent but noisy', $findings[0]->message());
        $this->assertTrue($findings[1]->isNotApplicable(), 'and no route was observed, which is not a skip');
        $this->assertSame(
            FleetMatrix::FAIL,
            FleetMatrix::verdictFor(array_map(static function (Finding $finding) {
                return $finding->severity();
            }, $findings)),
            'the not-applicable finding must not dilute the failure'
        );
    }

    /**
     * A handler that prints and then throws really printed. Execution mode fails and the
     * route observation falls back to the source scan, but the bytes were written and must
     * survive that fallback rather than being dropped with the failed invocation.
     */
    public function testOutputThatPrecededAThrowSurvivesTheSourceScanFallback(): void
    {
        $class = $this->makePlugin(
            "        echo 'b11 printed then died';\n"
            ."        \$loader->add_route_requirement('client', 'thing', '', 'thing', ['GET']);\n"
            ."        throw new \\RuntimeException('b11 handler exploded');"
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(2, $failures, $this->messages($failures));
        $this->assertStringContainsString('b11 printed then died', $failures[0]->message());
        $this->assertSame('source-scan', $failures[1]->context()['mode'], 'the route came from the scan');
    }

    /**
     * `getHooks()` is buffered too — otherwise B-11 would be blamed for a print that belongs
     * to A-5 — but the bytes are dropped here, because A-5 makes the identical call under the
     * identical preconditions and reports them in its own column.
     */
    public function testGetHooksOutputIsSwallowedWithoutBeingReportedHere(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_page_requirement('abuse', '/src/abuse.php');",
            [
                'extra' => "public static function getHooks() { echo 'b11 hooks leak'; "
                    ."return ['function.requirements' => [__CLASS__, 'getRequirements']]; }",
            ]
        );

        $level = ob_get_level();
        ob_start();
        $findings = $this->inspect($class);
        $escaped = ob_get_clean();

        $this->assertSame('', $escaped, 'B-11 must not let A-5\'s defect escape into the test process');
        $this->assertSame($level, ob_get_level());
        $this->assertSame([], $findings, 'a getHooks() print is A-5\'s to report: '.$this->messages($findings));
    }

    /**
     * The rationale for TierB11RecordingLoader existing at all: get_routes() keys by path, so
     * a collision leaves no trace there. If this ever stops being true the recorder can be
     * deleted — and until then, duplicate detection cannot be built on get_routes().
     */
    public function testRecordingLoaderKeepsDuplicatesThatGetRoutesDiscards(): void
    {
        $loader = new TierB11RecordingLoader();
        $loader->add_route_requirement('client', 'first', '', '/same', ['GET']);
        $loader->add_route_requirement('admin', 'second', '', '/same', ['POST']);

        $this->assertCount(1, $loader->get_routes(), 'get_routes() cannot show a collision');
        $this->assertCount(2, $loader->registrations(), 'the recorder must keep both');
        $this->assertSame('first', $loader->registrations()[0]['function']);
        $this->assertSame('second', $loader->registrations()[1]['function']);
    }

    /**
     * The recorder must not model the Loader's defaulting rules, it must inherit them.
     */
    public function testRecordingLoaderInheritsProductionDefaults(): void
    {
        $loader = new TierB11RecordingLoader();
        $loader->add_page_requirement('thing', '/src/thing.php');

        $registrations = $loader->registrations();
        $this->assertCount(2, $registrations);
        $this->assertSame(['/thing', '/admin/thing'], array_column($registrations, 'path'));
        $this->assertSame(['GET', 'POST'], $registrations[0]['methods'], 'the $methods=false default');

        $reference = new Loader();
        $reference->add_page_requirement('thing', '/src/thing.php');
        $this->assertSame(
            array_keys($reference->get_routes()),
            array_column(array_reverse($registrations), 'path'),
            'recorded paths must match a plain Loader (get_routes sorts longest-first)'
        );
    }

    public function testScannerRecoversArityEvenWhenArgumentsAreNotLiterals(): void
    {
        $calls = TierB11RouteCallScanner::scanSource(
            "<?php\n\$loader->add_page_requirement(\$name, '/src/x.php', ['GET']);\n"
        );

        $this->assertCount(1, $calls);
        $this->assertSame('add_page_requirement', $calls[0]['helper']);
        $this->assertSame(3, $calls[0]['argCount']);
        $this->assertFalse($calls[0]['resolved']);
    }

    public function testScannerIgnoresNonLoaderMethodsAndPlainFunctions(): void
    {
        $calls = TierB11RouteCallScanner::scanSource(
            "<?php\nadd_page_requirement('x', '/y.php');\n\$other->add_thing('x', '/y.php');\n"
        );

        $this->assertSame([], $calls, 'only method calls named after a Loader route helper count');
    }

    public function testRouteHelperListIsDerivedFromTheLoaderAndExcludesAddRequirement(): void
    {
        $helpers = TierB11RouteCallScanner::routeHelpers();

        $this->assertArrayHasKey('add_page_requirement', $helpers);
        $this->assertArrayHasKey('add_route_requirement', $helpers);
        $this->assertArrayHasKey('add_admin_api_page_requirement', $helpers);
        $this->assertArrayNotHasKey('add_requirement', $helpers, 'add_requirement registers no route');
        $this->assertSame(2, $helpers['add_page_requirement']['required']);
        $this->assertSame(5, $helpers['add_route_requirement']['total']);
    }

    // -------------------------------------------------------------------
    // K8 (core plan_psr.md): native handler classes, route options, and
    // the Loader's refusal of surplus arguments
    // -------------------------------------------------------------------

    /**
     * K8.3a: a class-string handler with an empty source, registered by add_handler(), is a
     * valid route target.
     */
    public function testNativeHandlerRegisteredWithAddHandlerIsAValidRouteTarget(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_handler('client', '/k8a_page', Handler::class, ['GET'], ['middleware' => ['Acl' => 'x']]);\n"
            ."        \$loader->add_handler('admin_api', '/admin/apiv2/k8a', '\\\\'.Handler::class, ['GET', 'POST']);",
            ['after' => self::handlerClass()]
        );

        $findings = $this->inspect($class);

        $this->assertSame([], $findings, $this->messages($findings));
    }

    public function testNativeHandlerWithClassConstantAndImportsIsReadBySourceScan(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_handler('client', '/k8a_page', Handlers\\Page::class, ['GET'], ['middleware' => [Acl::class => 'x']]);\n"
            ."        \$loader->add_handler('client_api', '/apiv2/k8a', H::class, ['GET']);",
            [
                'paramType' => '\\DateTimeImmutable ',
                'uses' => 'use Some\\Where\\Acl; use Some\\Where\\Else\\Handler as H;',
                'after' => 'namespace Some\\Where\\Else; '.self::handlerClass(),
            ]
        );
        $namespace = substr($class, 0, -strlen('\\Plugin'));
        eval('namespace '.$namespace.'\\Handlers; '.self::handlerClass('Page'));

        $findings = $this->inspect($class);

        $this->assertSame([], $findings, 'every call site resolves and is valid: '.$this->messages($findings));
        $calls = TierB11RouteCallScanner::scanFile((new \ReflectionClass($class))->getFileName());
        $this->assertSame($namespace.'\\Handlers\\Page', $calls[0]['args'][2]);
        $this->assertSame(['middleware' => ['Some\\Where\\Acl' => 'x']], $calls[0]['args'][4]);
        $this->assertSame('Some\\Where\\Else\\Handler', $calls[1]['args'][2]);
    }

    public function testBothModesObserveTheSameNativeRegistrationsAndOptions(): void
    {
        $body = "        \$loader->add_handler('client', '/k8a_one', Handler::class, ['GET'], ['middleware' => ['A' => 'b']]);\n"
            ."        \$loader->add_handler('client_ajax', '/ajax/k8a_two', Handler::class, ['POST']);\n"
            ."        \$loader->add_handler('admin', '/admin/k8a_three', Handler::class, ['GET'], ['legacy' => 'old']);";

        $executed = new TierB11RecordingLoader();
        $executable = $this->makePlugin($body, ['after' => 'class Handler {}']);
        $executable::getRequirements(new \MyAdmin\Plugins\Testing\Contract\SubjectEvent($executed));

        $scanned = new TierB11RecordingLoader();
        $scannable = $this->makePlugin($body, ['paramType' => '\\DateTimeImmutable ', 'after' => 'class Handler {}']);
        foreach (TierB11RouteCallScanner::scanFile((new \ReflectionClass($scannable))->getFileName()) as $call) {
            $this->assertTrue($call['resolved']);
            call_user_func_array([$scanned, $call['helper']], $call['args']);
        }

        $strip = function (array $rows): array {
            return array_map(function (array $row): array {
                unset($row['line'], $row['function']);
                return $row;
            }, $rows);
        };
        $this->assertSame($strip($executed->registrations()), $strip($scanned->registrations()));
        $this->assertSame(
            [
                ['middleware' => ['A' => 'b'], 'legacy' => 'k8a_one'],
                ['middleware' => ['A' => 'b'], 'legacy' => 'k8a_one'],
                null,
                null,
                ['legacy' => 'old'],
            ],
            array_column($executed->registrations(), 'options')
        );
    }

    /**
     * Assertion 6: a backslash handler registered through add_route_requirement() (which, unlike
     * add_handler(), does not refuse it) that is not a namespaced class.
     */
    public function testNativeHandlerThatIsNotANamespacedClassIsAFailure(): void
    {
        $class = $this->makePlugin("        \$loader->add_route_requirement('client_api', '\\\\contact', '', '/apiv2/contact', ['GET']);");

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('contains a backslash, so MyAdmin\'s router treats it as a native', $failures[0]->message());
        $this->assertStringContainsString('not a namespaced class name', $failures[0]->message());
    }

    /**
     * `$` would let a class name end in a newline (it matches before a final "\n"); core's
     * resolver would then fail to build it, so B-11 anchors with `\z` and fails it.
     */
    public function testNativeHandlerWithATrailingNewlineIsAFailure(): void
    {
        $class = $this->makePlugin(
            '        $loader->add_route_requirement(\'client_api\', "Vendor\\\\Thing\\n", \'\', \'/apiv2/thing\', [\'GET\']);'
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString("route handler \"Vendor\\Thing\n\" contains a backslash", $failures[0]->message());
        $this->assertStringContainsString('not a namespaced class name', $failures[0]->message());
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function addHandlerClassesTheLoaderRefuses(): array
    {
        return [
            'a function name' => ["'foo'"],
            'a global name with a leading backslash' => ["'\\\\foo'"],
            'an un-namespaced class' => ["'Foo'"],
            'a method reference' => ["'A\\\\B::m'"],
            'a trailing backslash' => ["'A\\\\'"],
        ];
    }

    /**
     * add_handler() refuses a class that is not namespaced, so the call is a failure at its
     * line (assertion 7), in either mode, rather than a route B-11 never sees.
     *
     * @dataProvider addHandlerClassesTheLoaderRefuses
     */
    public function testAddHandlerWithAClassThatIsNotNamespacedIsAFailure(string $literal): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_handler('client', '/foo', {$literal}, ['GET'], ['middleware' => ['A' => 'b']]);"
        );

        $findings = $this->inspect($class);

        $this->assertCount(1, $findings, $this->messages($findings));
        $this->assertTrue($findings[0]->isFailure());
        $this->assertStringContainsString('add_handler() throws InvalidArgumentException', $findings[0]->message());
        $this->assertStringContainsString('is not a namespaced class name', $findings[0]->message());
        $this->assertArrayHasKey('line', $findings[0]->context());
    }

    public function testNativeHandlerOnAPublicTypeNeedsThePublicOption(): void
    {
        $refused = $this->makePlugin(
            "        \$loader->add_handler('public', '/k8a_pub', Handler::class, ['GET']);",
            ['after' => self::handlerClass()]
        );
        $failures = $this->failures($this->inspect($refused));
        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('"public" may not have a native handler unless', $failures[0]->message());

        $allowed = $this->makePlugin(
            "        \$loader->add_handler('public', '/k8a_pub', Handler::class, ['GET'], ['public' => true]);",
            ['after' => self::handlerClass()]
        );
        $this->assertSame([], $this->inspect($allowed));
    }

    /**
     * Core's allowsType() reads the option with `=== true`, so a truthy non-boolean is refused.
     */
    public function testNativeHandlerOnAPublicTypeNeedsThePublicOptionToBeExactlyTrue(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_handler('public', '/k8a_pub', Handler::class, ['GET'], ['public' => 1]);\n"
            ."        \$loader->add_handler('public_file', '/k8a_file', Handler::class, ['GET'], ['public' => 'yes']);",
            ['after' => self::handlerClass()]
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(2, $failures, $this->messages($failures));
        $this->assertStringContainsString('"public" may not have a native handler unless', $failures[0]->message());
        $this->assertStringContainsString('"public_file" may not have a native handler unless', $failures[1]->message());
    }

    public function testNativeHandlerOnATypeThatNeverHasOneIsAFailure(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_handler('admin_ajax', '/admin/ajax/k8a', Handler::class, ['GET'], ['public' => true]);",
            ['after' => self::handlerClass()]
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('"admin_ajax" may not have a native handler;', $failures[0]->message());
    }

    public function testNativeHandlerMissingFromANamespaceAnAutoloaderClaimsIsAFailure(): void
    {
        $dir = $this->root.'/claimed';
        mkdir($dir);
        file_put_contents($dir.'/Present.php', "<?php\nnamespace K8aClaimed".getmypid().";\n".self::handlerClass('Present'));
        $prefix = 'K8aClaimed'.getmypid().'\\';
        $composer = new \Composer\Autoload\ClassLoader();
        $composer->addPsr4($prefix, $dir);
        $composer->register(true);
        try {
            $missing = $this->makePlugin("        \$loader->add_handler('client_api', '/apiv2/k8a', '{$prefix}Absent', ['GET']);");
            $failures = $this->failures($this->inspect($missing));
            $this->assertCount(1, $failures, $this->messages($failures));
            $this->assertStringContainsString('is not found', $failures[0]->message());

            $present = $this->makePlugin("        \$loader->add_handler('client_api', '/apiv2/k8a', '{$prefix}Present', ['GET']);");
            $this->assertSame([], $this->inspect($present), 'a handler class the autoloader finds');
            $this->assertTrue(class_exists($prefix.'Present', false), 'the class is located, then loaded to be checked');
        } finally {
            $composer->unregister();
        }
    }

    public function testNativeHandlerInANamespaceNoAutoloaderClaimsIsOnlyANotice(): void
    {
        $class = $this->makePlugin("        \$loader->add_handler('client_api', '/apiv2/k8a', 'NobodyClaims\\\\Handler', ['GET']);");

        $findings = $this->inspect($class);

        $this->assertSame([], $this->failures($findings), 'an environment gap is never a failure');
        $notices = $this->notices($findings);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('cannot be looked up here', $notices[0]->message());
    }

    public function testASurplusArgumentIsAFailureAtItsLineRatherThanNoRoutes(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', 'thing', '', '/thing', ['GET'], ['middleware' => ['A' => 'b']]);"
        );

        $findings = $this->inspect($class);

        $this->assertCount(1, $findings, $this->messages($findings));
        $this->assertTrue($findings[0]->isFailure());
        $this->assertStringContainsString('passes 6 arguments to add_route_requirement(), which takes at most 5', $findings[0]->message());
        $this->assertSame('source-scan', $findings[0]->context()['mode'], 'the handler threw, so the scan reported it');
        $this->assertArrayHasKey('line', $findings[0]->context());
    }

    public function testASurplusNonLiteralArgumentIsStillCaught(): void
    {
        $class = $this->makePlugin(
            "        \$options = ['middleware' => ['A' => 'b']];\n"
            ."        \$loader->add_admin_page_requirement('thing', '/src/thing.php', ['GET'], \$options);\n"
            ."        \$loader->add_page_requirement('fine', '/src/fine.php');",
            ['paramType' => '\\DateTimeImmutable ']
        );

        $failures = $this->failures($this->inspect($class));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('passes 4 arguments to add_admin_page_requirement()', $failures[0]->message());
    }

    /**
     * An unpacked argument may pass nothing, so only the other arguments count: three plus an
     * unpacked one may be a legal call; four plus one never is.
     */
    public function testAnUnpackedArgumentCountsAsNoneWhenJudgingArity(): void
    {
        $legal = $this->makePlugin(
            "        \$rest = [];\n"
            ."        \$loader->add_admin_page_requirement('thing', '/src/thing.php', ['GET'], ...\$rest);",
            ['paramType' => '\\DateTimeImmutable ']
        );
        $findings = $this->inspect($legal);
        $this->assertCount(1, $findings, $this->messages($findings));
        $this->assertTrue($findings[0]->isSkipped(), 'unreadable, not refused');

        $refused = $this->makePlugin(
            "        \$rest = [];\n"
            ."        \$loader->add_admin_page_requirement('thing', '/src/thing.php', ['GET'], 'x', ...\$rest);",
            ['paramType' => '\\DateTimeImmutable ']
        );
        $failures = $this->failures($this->inspect($refused));
        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('passes at least 4 arguments to add_admin_page_requirement()', $failures[0]->message());

        $calls = TierB11RouteCallScanner::scanSource("<?php\n\$loader->add_page_requirement('a', ...\$b, ...\$c);\n");
        $this->assertSame(3, $calls[0]['argCount']);
        $this->assertSame(2, $calls[0]['spread']);
    }

    public function testALiteralCallTheLoaderThrowsOnIsAFailureNotAnEscape(): void
    {
        $class = $this->makePlugin("        \$loader->add_handler('client_api', '/apiv2/k8a', 'Vendor\\\\X', 'GET');");

        $findings = $this->inspect($class);

        $this->assertCount(1, $findings, $this->messages($findings));
        $this->assertTrue($findings[0]->isFailure());
        $this->assertStringContainsString('add_handler() throws TypeError', $findings[0]->message());
    }

    public function testScannerResolvesClassConstantsAsPhpDoes(): void
    {
        $calls = TierB11RouteCallScanner::scanSource(<<<'PHP'
<?php
namespace App\Plug;
use Other\Lib;
use Other\Pkg\{Alpha, Beta as B};
use \Lead\Slash;
use function Other\fn_name;
use const Other\CONSTANT;
class Plugin {
    use SomeTrait;
    public static function getRequirements($event) {
        $loader = $event->getSubject();
        $f = function () use ($loader) {};
        $loader->add_handler('client_api', '/a', Lib::class, ['GET'], [
            'lib' => Lib\Deep::class, 'alpha' => Alpha::class, 'beta' => B::class, 'slash' => Slash::class,
            'fq' => \Fully\Qualified::class, 'rel' => namespace\Here::class, 'local' => Local::class,
            'case' => lib::class, 'trait' => SomeTrait::class, 'fn' => fn_name::class,
            'list' => [1 => 'one', 'two', 'k' => ['n' => 2]],
        ]);
        $loader->add_handler('client_api', '/b', self::class, ['GET']);
        $loader->add_handler('client_api', '/c', static::class, ['GET']);
    }
}
PHP
        );

        $this->assertCount(3, $calls);
        $this->assertTrue($calls[0]['resolved']);
        $this->assertSame('Other\\Lib', $calls[0]['args'][2]);
        $this->assertSame([
            'lib' => 'Other\\Lib\\Deep',
            'alpha' => 'Other\\Pkg\\Alpha',
            'beta' => 'Other\\Pkg\\Beta',
            'slash' => 'Lead\\Slash',
            'fq' => 'Fully\\Qualified',
            'rel' => 'App\\Plug\\Here',
            'local' => 'App\\Plug\\Local',
            'case' => 'Other\\Lib',
            'trait' => 'App\\Plug\\SomeTrait',
            'fn' => 'App\\Plug\\fn_name',
            'list' => [1 => 'one', 2 => 'two', 'k' => ['n' => 2]],
        ], $calls[0]['args'][4]);
        $this->assertFalse($calls[1]['resolved'], 'self::class depends on where it is evaluated');
        $this->assertFalse($calls[2]['resolved'], 'static::class depends on where it is evaluated');
    }

    public function testScannerResetsImportsPerBracedNamespace(): void
    {
        $calls = TierB11RouteCallScanner::scanSource(<<<'PHP'
<?php
namespace First {
    use Lib\Thing;
    $loader->add_handler('client_api', '/a', Thing::class, ['GET']);
}
namespace Second {
    $loader->add_handler('client_api', '/b', Thing::class, ['GET']);
}
namespace {
    $loader->add_handler('client_api', '/c', Thing::class, ['GET']);
}
PHP
        );

        $this->assertSame(['Lib\\Thing', 'Second\\Thing', 'Thing'], array_map(function (array $call) {
            return $call['args'][2];
        }, $calls));
    }

    /**
     * PHP 7.3+ accepts a trailing comma in a call; it is not one more argument.
     */
    public function testATrailingCommaIsNotAnExtraArgument(): void
    {
        $calls = TierB11RouteCallScanner::scanSource(
            "<?php\n\$loader->add_handler('client_api', '/a', 'A\\\\B', ['GET',], ['middleware' => ['X' => 'y',],],);\n"
            ."\$loader->add_page_requirement('abuse', '/src/abuse.php', ['GET'],);\n"
            ."\$loader->add_page_requirement('plain', '/src/plain.php');\n"
        );

        $this->assertSame(5, $calls[0]['argCount']);
        $this->assertTrue($calls[0]['resolved']);
        $this->assertSame(['client_api', '/a', 'A\\B', ['GET'], ['middleware' => ['X' => 'y']]], $calls[0]['args']);
        $this->assertSame(3, $calls[1]['argCount']);
        $this->assertTrue($calls[1]['resolved']);
        $this->assertSame(2, $calls[2]['argCount']);
        $this->assertSame([], TierB11RouteCallScanner::scanSource("<?php\n\$loader->add_page_requirement();\n")[0]['args']);
        $this->assertSame(0, TierB11RouteCallScanner::scanSource("<?php\n\$loader->add_page_requirement();\n")[0]['argCount']);
    }

    public function testATrailingCommaIsNoFailureAndItsRoutesAreRecorded(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_page_requirement('k8a_abuse', '/src/abuse.php', ['GET'],);\n"
            ."        \$loader->add_route_requirement('client', 'k8a_five', '', '/k8a_five', ['GET', 'POST'],);",
            ['paramType' => '\\DateTimeImmutable ']
        );

        $findings = $this->inspect($class);

        $this->assertSame([], $findings, 'routes recorded and valid, no surplus: '.$this->messages($findings));
        $calls = TierB11RouteCallScanner::scanFile((new \ReflectionClass($class))->getFileName());
        $this->assertSame([3, 5], array_column($calls, 'argCount'));
        $this->assertSame([true, true], array_column($calls, 'resolved'));
    }

    public function testScannerRejectsAKeyThatIsNotAnIntOrString(): void
    {
        $calls = TierB11RouteCallScanner::scanSource(
            "<?php\n\$loader->add_handler('client_api', '/a', 'A\\\\B', ['GET'], [['x'] => 'y']);\n"
        );

        $this->assertFalse($calls[0]['resolved']);
    }

    /**
     * PHP 7.4 (the package floor) lexes names as T_STRING / T_NS_SEPARATOR runs. CI runs 8.x,
     * so the 7.4 stream is built by hand.
     */
    public function testClassNameResolutionHandlesThePhp74TokenStream(): void
    {
        $t = function ($id, $text) {
            return [$id, $text, 1];
        };
        $ns = [T_NS_SEPARATOR, '\\', 1];
        $tokens = [
            $t(T_NAMESPACE, 'namespace'), $t(T_STRING, 'Ns'), $ns, $t(T_STRING, 'Sub'), ';',
            $t(T_USE, 'use'), $t(T_STRING, 'A'), $ns, $t(T_STRING, 'B'), $t(T_AS, 'as'), $t(T_STRING, 'C'), ';',
            $t(T_USE, 'use'), $t(T_STRING, 'G'), $ns, '{', $t(T_STRING, 'One'), ',', $t(T_STRING, 'Two'), '}', ';',
            $t(T_STRING, 'C'), $ns, $t(T_STRING, 'D'), $t(T_DOUBLE_COLON, '::'), $t(T_CLASS, 'class'), ',',
            $ns, $t(T_STRING, 'X'), $ns, $t(T_STRING, 'Y'), $t(T_DOUBLE_COLON, '::'), $t(T_CLASS, 'class'), ',',
            $t(T_NAMESPACE, 'namespace'), $ns, $t(T_STRING, 'Z'), $t(T_DOUBLE_COLON, '::'), $t(T_CLASS, 'class'), ',',
            $t(T_STRING, 'Two'), $t(T_DOUBLE_COLON, '::'), $t(T_CLASS, 'class'), ',',
            $t(T_STRING, 'Plain'), $t(T_DOUBLE_COLON, '::'), $t(T_CLASS, 'class'),
        ];
        $method = new \ReflectionMethod(TierB11RouteCallScanner::class, 'resolveClassNames');
        $method->setAccessible(true);

        $resolved = array_values(array_filter($method->invoke(null, $tokens), function ($token) {
            return is_array($token) && $token[0] === TierB11RouteCallScanner::CLASS_NAME_TOKEN;
        }));

        $this->assertSame(
            ['A\\B\\D', 'X\\Y', 'Ns\\Sub\\Z', 'G\\Two', 'Ns\\Sub\\Plain'],
            array_map(function (array $token) {
                return $token[3];
            }, $resolved)
        );
    }

    // -------------------------------------------------------------------
    // K8.3a (core plan_psr.md): a native handler class is checked, not
    // just located: loadable, a RequestHandlerInterface, buildable without
    // the container where core builds it without one; source and options
    // -------------------------------------------------------------------

    /**
     * Writes class files under a fresh namespace and registers a Composer autoloader that
     * claims it, so the inspector can locate and load them as it would a plugin's own classes.
     *
     * @param array<string,string> $files short class name => PHP after the namespace line
     * @return string the namespace prefix, with its trailing backslash
     */
    private function claimedClasses(array $files): string
    {
        $prefix = 'K8cClaimed'.getmypid().'x'.(++self::$seq).'\\';
        $dir = $this->root.'/claimed'.self::$seq;
        mkdir($dir, 0777, true);
        foreach ($files as $name => $php) {
            file_put_contents($dir.'/'.$name.'.php', "<?php\nnamespace ".rtrim($prefix, '\\').";\n".$php);
        }
        $loader = new \Composer\Autoload\ClassLoader();
        $loader->addPsr4($prefix, $dir);
        $loader->register(true);
        $this->classLoaders[] = $loader;
        return $prefix;
    }

    /**
     * @param string $type
     * @param string $class fully qualified, no leading backslash
     * @param string $options PHP for add_handler()'s fifth argument
     * @return Finding[]
     */
    private function inspectHandlerRoute(string $type, string $class, string $options = '[]'): array
    {
        $plugin = $this->makePlugin(
            "        \$loader->add_handler('{$type}', '/k8c_route', '".str_replace('\\', '\\\\', $class)."', ['GET'], {$options});"
        );
        $findings = $this->inspect($plugin);
        $route = [];
        $twin = [];
        foreach ($findings as $finding) {
            $path = $finding->context()['path'] ?? null;
            if ($path === '/admin/k8c_route') {
                $twin[] = $finding->describe();
                continue;
            }
            $route[] = $finding;
        }
        // client and client_ajax also register the /admin twin, which must be judged the same way
        $this->assertSame(
            in_array($type, ['client', 'client_ajax'], true)
                ? str_replace('/k8c_route', '/admin/k8c_route', array_map(function (Finding $f) {
                    return $f->describe();
                }, $route))
                : [],
            $twin,
            'the /admin twin'
        );
        return $route;
    }

    /**
     * The route form core's router.php uses for its pilots, add_route_requirement() with the class
     * and an empty source, is as valid as add_handler().
     */
    public function testANativeHandlerRegisteredThroughAddRouteRequirementWithAnEmptySourceIsValid(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('public_api', Handler::class, '', '/apiv2/k8c/ping', ['GET']);\n"
            ."        \$loader->add_route_requirement('client_api', '\\\\'.Handler::class, '', '/apiv2/k8c/{id}/thing', ['GET']);",
            ['after' => self::handlerClass()]
        );

        $this->assertSame([], $this->inspect($class), $this->messages($this->inspect($class)));
    }

    public function testAClassThatIsNotARequestHandlerIsAFailure(): void
    {
        $prefix = $this->claimedClasses(['Plain' => 'class Plain {}', 'Mixin' => 'trait Mixin {}']);

        foreach (['Plain', 'Mixin'] as $name) {
            $failures = $this->failures($this->inspectHandlerRoute('client_api', $prefix.$name));
            $this->assertCount(1, $failures, $this->messages($failures));
            $this->assertStringContainsString(
                '"'.$prefix.$name.'" does not implement Psr\\Http\\Server\\RequestHandlerInterface',
                $failures[0]->message()
            );
            $this->assertSame('/k8c_route', $failures[0]->context()['path'], 'the finding names the route');
        }
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function handlersMakeCannotBuildWithoutTheContainer(): array
    {
        return [
            'abstract' => ['', 'abstract', 'is not instantiable'],
            'private constructor' => ['private function __construct() {}', '', 'is not instantiable'],
            'untyped parameter' => ['public function __construct($x) {}', '', 'parameter $x is untyped and no default'],
            'builtin parameter' => ['public function __construct(int $x) {}', '', 'parameter $x has type int and no default'],
            'nullable builtin' => ['public function __construct(?string $x) {}', '', 'parameter $x has type ?string and no default'],
            'union parameter' => ['public function __construct(int|string $x) {}', '', 'parameter $x has type'],
            'database interface, even with a default' => [
                'public function __construct(?\\MyAdmin\\App\\Contracts\\DatabaseInterface $db = null) {}',
                '',
                'parameter $db asks for MyAdmin\\App\\Contracts\\DatabaseInterface',
            ],
            'after a class-typed one' => ['public function __construct(\\Psr\\Log\\LoggerInterface $a, $c) {}', '', 'parameter $c is untyped'],
            'a class type the container does not bind' => ['public function __construct(\\DateTimeInterface $clock) {}', '', 'parameter $clock has type DateTimeInterface and no default'],
        ];
    }

    /**
     * A public route's handler is built by core's resolver itself, never from the container, so
     * what the resolver cannot fill is a failure.
     *
     * @dataProvider handlersMakeCannotBuildWithoutTheContainer
     */
    public function testAPublicHandlerTheResolverCannotBuildIsAFailure(string $members, string $head, string $why): void
    {
        $prefix = $this->claimedClasses(['Handler' => self::handlerClass('Handler', $members, $head)]);

        foreach (['public_api' => '[]', 'public' => "['public' => true]", 'public_file' => "['public' => true]"] as $type => $options) {
            $findings = $this->inspectHandlerRoute($type, $prefix.'Handler', $options);
            $failures = $this->failures($findings);
            $this->assertCount(1, $failures, $type.': '.$this->messages($findings));
            $this->assertStringContainsString('cannot be built: ', $failures[0]->message());
            $this->assertStringContainsString($why, $failures[0]->message());
            $this->assertStringContainsString('never from the container', $failures[0]->message());
        }
    }

    /**
     * MyAdmin's container defines no plugin class (autowiring off, a closed ContainerFactory), so
     * any other route's handler is built the same way: what the resolver cannot fill is a failure.
     *
     * @dataProvider handlersMakeCannotBuildWithoutTheContainer
     */
    public function testANonPublicHandlerTheResolverCannotBuildIsAFailure(string $members, string $head, string $why): void
    {
        $prefix = $this->claimedClasses(['Handler' => self::handlerClass('Handler', $members, $head)]);

        foreach (['client', 'admin', 'client_api', 'admin_api', 'client_ajax'] as $type) {
            $findings = $this->inspectHandlerRoute($type, $prefix.'Handler');
            $failures = $this->failures($findings);
            $this->assertCount(1, $failures, $type.': '.$this->messages($findings));
            $this->assertSame([], $this->notices($findings), $type.': '.$this->messages($findings));
            $this->assertStringContainsString('cannot be built: ', $failures[0]->message());
            $this->assertStringContainsString($why, $failures[0]->message());
            $this->assertStringContainsString('defines no plugin class', $failures[0]->message());
        }
    }

    /**
     * K5.5 rule (c): a public route's handler may not ask for an identity or credential source,
     * by name or as a subtype, in any member of its type, default or not; other types may.
     */
    public function testAPublicHandlerAskingForAnIdentityOrCredentialSourceIsAFailure(): void
    {
        $prefix = $this->claimedClasses([
            'Session' => self::handlerClass('Session', 'public function __construct(\\MyAdmin\\App\\Contracts\\SessionInterface $s) {}'),
            'Defaulted' => self::handlerClass('Defaulted', 'public function __construct(?\\MyAdmin\\tf $tf = null) {}'),
            'Union' => self::handlerClass('Union', 'public function __construct(\\Psr\\Log\\LoggerInterface|\\MyAdmin\\Security\\SecretBox|null $x = null) {}'),
            'ContainerSubtype' => 'abstract class ContainerSubtype implements \\Psr\\Container\\ContainerInterface {}',
            'Container' => self::handlerClass('Container', 'public function __construct(?ContainerSubtype $c = null) {}'),
            // core compares the names case-insensitively (strcasecmp) before any is_a()
            'LowerSecret' => self::handlerClass('LowerSecret', 'public function __construct(?\\myadmin\\security\\secretbox $s = null) {}'),
        ]);
        foreach (['Session' => 'MyAdmin\\App\\Contracts\\SessionInterface', 'Defaulted' => 'MyAdmin\\tf', 'Union' => 'MyAdmin\\Security\\SecretBox', 'Container' => 'Psr\\Container\\ContainerInterface', 'LowerSecret' => 'MyAdmin\\Security\\SecretBox'] as $name => $source) {
            $failures = $this->failures($this->inspectHandlerRoute('public_api', $prefix.$name));
            $this->assertCount(1, $failures, $name.': '.$this->messages($failures));
            $this->assertStringContainsString('asks for '.$source.', an account identity, role or credential source', $failures[0]->message());
            $this->assertSame([], $this->inspectHandlerRoute('client_api', $prefix.$name), $name.' is allowed off the public types');
        }
    }

    /**
     * `HandlerResolver::argument()` refuses a subtype of DatabaseInterface too (is_a). The interface
     * (detain/myadmin-contracts) is not installed here, so it is declared in a process of its own.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testASubtypeOfTheDatabaseInterfaceIsRefusedLikeTheInterface(): void
    {
        eval('namespace MyAdmin\\App\\Contracts; interface DatabaseInterface {}');
        $prefix = $this->claimedClasses([
            'Db' => 'abstract class Db implements \\MyAdmin\\App\\Contracts\\DatabaseInterface {}',
            'Handler' => self::handlerClass('Handler', 'public function __construct(?Db $db = null) {}'),
        ]);
        foreach (['public_api', 'client_api'] as $type) {
            $failures = $this->failures($this->inspectHandlerRoute($type, $prefix.'Handler'));
            $this->assertCount(1, $failures, $type.': '.$this->messages($failures));
            $this->assertStringContainsString('parameter $db asks for MyAdmin\\App\\Contracts\\DatabaseInterface', $failures[0]->message());
        }
    }

    /**
     * Composer includes a class file with `include`: the /admin twin (and any second route) must
     * not autoload a file that did not declare the class again, which would be a re-declaration fatal.
     */
    public function testAFileThatDeclaresAnotherClassIsLoadedOnceForBothTwins(): void
    {
        $prefix = $this->claimedClasses(['Typo' => 'class NotTypo {}']);

        foreach (['client', 'client_api'] as $type) {
            $failures = $this->failures($this->inspectHandlerRoute($type, $prefix.'Typo'));
            $this->assertCount(1, $failures, $type.': '.$this->messages($failures));
            $this->assertStringContainsString('is not declared by the file', $failures[0]->message());
        }
    }

    /**
     * A parameter type is autoloaded once here too: its file, if it declares another class, is not
     * included again for the next identity source, the DatabaseInterface check or the /admin twin
     * (which would be a fatal in this process). Core autoloads it once per is_a() check, so a
     * public route (a check per identity and credential source) or two parameters of that type
     * include the file twice in one request: a fatal there, so a failure here. One check (one
     * parameter, off the public types) leaves the type undeclared, judged by name: a default fills
     * it. A file that declares nothing itself (another file's class it autoloads does not count)
     * can be included any number of times; one that declares a function cannot either.
     */
    public function testAParameterTypeWhoseFileDeclaresAnotherClassIsLoadedOnce(): void
    {
        $prefix = $this->claimedClasses([
            'Svc' => 'class NotSvc {}',
            'Other' => 'final class Other {}',
            'Blank' => '// declares nothing',
            'Pulls' => 'class_exists(Pulled::class);',
            'Pulled' => 'final class Pulled {}',
            'Helper' => 'function k8c_helper() {}',
            'Handler' => self::handlerClass('Handler', 'public function __construct(?Svc $svc = null) {}'),
            'Bare' => self::handlerClass('Bare', 'public function __construct(Svc $svc) {}'),
            'Twice' => self::handlerClass('Twice', 'public function __construct(?Svc $a = null, ?Svc $b = null) {}'),
            'Paired' => self::handlerClass('Paired', 'public function __construct(?Svc $a = null, ?Other $b = null) {}'),
            'InUnion' => self::handlerClass('InUnion', 'public function __construct(Svc|Other|null $u = null) {}'),
            'BlankTwice' => self::handlerClass('BlankTwice', 'public function __construct(?Blank $a = null, ?Blank $b = null) {}'),
            'PullsTwice' => self::handlerClass('PullsTwice', 'public function __construct(?Pulls $a = null, ?Pulls $b = null) {}'),
            'HelperTwice' => self::handlerClass('HelperTwice', 'public function __construct(?Helper $a = null, ?Helper $b = null) {}'),
        ]);
        $fatal = 'has type '.$prefix.'Svc, which the file a Composer autoloader here maps it to does not declare, though it declares something else';

        foreach (['public_api' => '[]', 'public' => "['public' => true]"] as $type => $options) {
            // InUnion: a union member gets only the identity checks (no DatabaseInterface check), one per source
            foreach (['Handler' => '$svc', 'Bare' => '$svc', 'Twice' => '$a', 'Paired' => '$a', 'InUnion' => '$u'] as $name => $parameter) {
                $failures = $this->failures($this->inspectHandlerRoute($type, $prefix.$name, $options));
                $this->assertCount(1, $failures, $name.' on '.$type.': '.$this->messages($failures));
                $this->assertStringContainsString('parameter '.$parameter.' '.$fatal, $failures[0]->message());
                $this->assertStringContainsString('a PHP fatal ("Cannot declare")', $failures[0]->message());
            }
            $this->assertSame([], $this->inspectHandlerRoute($type, $prefix.'BlankTwice', $options));
            $this->assertSame([], $this->inspectHandlerRoute($type, $prefix.'PullsTwice', $options));
        }
        foreach (['client', 'client_ajax', 'admin_api'] as $type) {
            foreach (['Handler', 'Paired', 'InUnion', 'BlankTwice', 'PullsTwice'] as $name) {
                $findings = $this->inspectHandlerRoute($type, $prefix.$name);
                $this->assertSame([], $findings, $name.' on '.$type.': '.$this->messages($findings));
            }
            $bare = $this->failures($this->inspectHandlerRoute($type, $prefix.'Bare'));
            $this->assertCount(1, $bare, $type.': '.$this->messages($bare));
            $this->assertStringContainsString('parameter $svc has type '.$prefix.'Svc and no default', $bare[0]->message());
            $twice = $this->failures($this->inspectHandlerRoute($type, $prefix.'Twice'));
            $this->assertCount(1, $twice, $type.': '.$this->messages($twice));
            $this->assertStringContainsString('parameter $b '.$fatal, $twice[0]->message());
            $helper = $this->failures($this->inspectHandlerRoute($type, $prefix.'HelperTwice'));
            $this->assertCount(1, $helper, $type.': '.$this->messages($helper));
            $this->assertStringContainsString('parameter $b has type '.$prefix.'Helper, which the file a Composer autoloader here maps it to does not declare', $helper[0]->message());
            $this->assertSame([], $this->inspectHandlerRoute($type, $prefix.'PullsTwice'));
        }
        $this->assertFalse(class_exists($prefix.'Svc', false));
    }

    /**
     * Core's is_a() check autoloads a parameter's type: a type whose file does not compile, or that
     * needs a parent missing from a namespace an autoloader here claims, throws out of make() on
     * every type, default or not. A parent this environment merely lacks is not judged: a notice
     * ({@see testAParameterTypeThatThrowsOrNeedsAnUnclaimedClassIsANotice()}).
     */
    public function testAParameterTypeThatCannotLoadIsAFailure(): void
    {
        $prefix = $this->claimedClasses([
            'Broken' => 'class Broken {',
            'NeedsAbsent' => 'class NeedsAbsent extends Absent {}',
            'NeedsCore' => 'class NeedsCore extends \\K8cNobodyClaims\\Base {}',
            'BrokenType' => self::handlerClass('BrokenType', 'public function __construct(?Broken $b = null) {}'),
            'AbsentType' => self::handlerClass('AbsentType', 'public function __construct(?NeedsAbsent $n = null) {}'),
            'CoreType' => self::handlerClass('CoreType', 'public function __construct(?NeedsCore $n = null) {}'),
        ]);

        foreach (['public_api' => '[]', 'client' => '[]', 'admin_api' => '[]'] as $type => $options) {
            $broken = $this->failures($this->inspectHandlerRoute($type, $prefix.'BrokenType', $options));
            $this->assertCount(1, $broken, $type.': '.$this->messages($broken));
            $this->assertStringContainsString('parameter $b has type '.$prefix.'Broken, whose file does not compile (ParseError: ', $broken[0]->message());
            $absent = $this->failures($this->inspectHandlerRoute($type, $prefix.'AbsentType', $options));
            $this->assertCount(1, $absent, $type.': '.$this->messages($absent));
            $this->assertStringContainsString('parameter $n has type '.$prefix.'NeedsAbsent, which cannot be loaded: it needs "'.$prefix.'Absent"', $absent[0]->message());
            $this->assertSame([], $this->failures($this->inspectHandlerRoute($type, $prefix.'CoreType', $options)));
        }
    }

    /**
     * What this environment cannot tell about a parameter type, as for the handler class itself:
     * a type whose file throws something else while loading, or that needs a class no autoloader
     * here claims, is judged by its name only, with one notice per parameter (core 500s where the
     * load throws, which may be this environment only). A failure elsewhere in the constructor
     * makes the notice moot, so it is not reported then.
     */
    public function testAParameterTypeThatThrowsOrNeedsAnUnclaimedClassIsANotice(): void
    {
        $prefix = $this->claimedClasses([
            'Boom' => "throw new \\RuntimeException('boom at load');\nclass Boom {}",
            'NeedsCore' => 'class NeedsCore extends \\K8cNobodyClaims\\Base {}',
            'Throws' => self::handlerClass('Throws', 'public function __construct(?Boom $b = null) {}'),
            'CoreType' => self::handlerClass('CoreType', 'public function __construct(?NeedsCore $n = null, ?NeedsCore $m = null) {}'),
            'ThrowsBare' => self::handlerClass('ThrowsBare', 'public function __construct(Boom $b) {}'),
            // a union member gets only the public identity checks (the DatabaseInterface check is for a
            // named type), so on a public route only that path can record the notice
            'UnionBoom' => self::handlerClass('UnionBoom', 'public function __construct(Boom|int $b = 0) {}'),
        ]);

        foreach (['public_api' => '[]', 'public' => "['public' => true]", 'client' => '[]', 'client_api' => '[]', 'admin_api' => '[]'] as $type => $options) {
            $throws = $this->inspectHandlerRoute($type, $prefix.'Throws', $options);
            $this->assertSame([], $this->failures($throws), $type.': '.$this->messages($throws));
            $this->assertCount(1, $throws, $type.': '.$this->messages($throws));
            $this->assertStringContainsString(
                'native handler class "'.$prefix.'Throws" is judged here without one of its parameter types: constructor parameter $b has type '
                    .$prefix.'Boom, whose file throws while loading here (RuntimeException: boom at load)',
                $throws[0]->message()
            );
            $core = $this->inspectHandlerRoute($type, $prefix.'CoreType', $options);
            $this->assertSame([], $this->failures($core), $type.': '.$this->messages($core));
            $this->assertCount(2, $core, $type.': one notice per parameter: '.$this->messages($core));
            $this->assertStringContainsString('constructor parameter $n has type '.$prefix.'NeedsCore, which cannot be loaded here: it needs "K8cNobodyClaims\\Base"', $core[0]->message());
            $this->assertStringContainsString('constructor parameter $m has type '.$prefix.'NeedsCore', $core[1]->message());
            $bare = $this->inspectHandlerRoute($type, $prefix.'ThrowsBare', $options);
            $this->assertCount(1, $bare, $type.': '.$this->messages($bare));
            $this->assertTrue($bare[0]->isFailure());
            $this->assertStringContainsString('parameter $b has type '.$prefix.'Boom and no default', $bare[0]->message());
            $union = $this->inspectHandlerRoute($type, $prefix.'UnionBoom', $options);
            if (in_array($type, ['public_api', 'public'], true)) {
                $this->assertSame([], $this->failures($union), $type.': '.$this->messages($union));
                $this->assertCount(1, $union, $type.': '.$this->messages($union));
                $this->assertStringContainsString('constructor parameter $b has type '.$prefix.'Boom, whose file throws while loading here', $union[0]->message());
            } else {
                // no check autoloads a union member off the public types (core builds it with its default)
                $this->assertSame([], $union, $type.': '.$this->messages($union));
            }
        }
    }

    /**
     * The plugin's own service class is not one MyAdmin's container binds (autowiring is off), so
     * without a default it is never filled; a binding PHP-DI keys by exact name is not found under
     * another case either.
     */
    public function testAClassTypeTheContainerDoesNotBindNeedsADefault(): void
    {
        $prefix = $this->claimedClasses([
            'Svc' => 'final class Svc {}',
            'Own' => self::handlerClass('Own', 'public function __construct(Svc $svc) {}'),
            'OwnDefaulted' => self::handlerClass('OwnDefaulted', 'public function __construct(?Svc $svc = null) {}'),
            'Lower' => self::handlerClass('Lower', 'public function __construct(\\psr\\log\\loggerinterface $log) {}'),
            'Exact' => self::handlerClass('Exact', 'public function __construct(\\Psr\\Log\\LoggerInterface $log) {}'),
        ]);

        foreach (['client', 'admin_api', 'public_api'] as $type) {
            $own = $this->failures($this->inspectHandlerRoute($type, $prefix.'Own'));
            $this->assertCount(1, $own, $type.': '.$this->messages($own));
            $this->assertStringContainsString('parameter $svc has type '.$prefix.'Svc and no default, and MyAdmin\'s container does not provide it', $own[0]->message());
            $lower = $this->failures($this->inspectHandlerRoute($type, $prefix.'Lower'));
            $this->assertCount(1, $lower, $type.': '.$this->messages($lower));
            $this->assertStringContainsString('parameter $log has type psr\\log\\loggerinterface and no default', $lower[0]->message());
            foreach (['OwnDefaulted', 'Exact'] as $name) {
                $findings = $this->inspectHandlerRoute($type, $prefix.$name);
                $this->assertSame([], $findings, $name.' on '.$type.': '.$this->messages($findings));
            }
        }
    }

    /**
     * PHP-DI binds Invoker\InvokerInterface to the container itself, and core judges a public
     * handler's resolved value as well as its declared type: refused on a public type, by its
     * exact name only (another case is not the container's id, so a default fills it).
     */
    public function testAPublicHandlerAskingForABindingWhoseValueIsTheContainerIsAFailure(): void
    {
        $prefix = $this->claimedClasses([
            'Invoker' => self::handlerClass('Invoker', 'public function __construct(?\\Invoker\\InvokerInterface $invoker = null) {}'),
            'LowerInvoker' => self::handlerClass('LowerInvoker', 'public function __construct(?\\invoker\\invokerinterface $invoker = null) {}'),
        ]);

        foreach (['public_api' => '[]', 'public_file' => "['public' => true]"] as $type => $options) {
            $failures = $this->failures($this->inspectHandlerRoute($type, $prefix.'Invoker', $options));
            $this->assertCount(1, $failures, $type.': '.$this->messages($failures));
            $this->assertStringContainsString('parameter $invoker asks for Invoker\\InvokerInterface, which MyAdmin\'s container answers with the container itself', $failures[0]->message());
            $this->assertSame([], $this->inspectHandlerRoute($type, $prefix.'LowerInvoker', $options));
        }
        $this->assertSame([], $this->inspectHandlerRoute('client_api', $prefix.'Invoker'));
    }

    /**
     * A parameter type that cannot load in a plugin's CI because it extends a core identity class
     * (here MyAdmin\Accounts, not installed) is a subtype of it all the same: refused on a public
     * type. Elsewhere it only needs its default, and since it cannot load here a notice says the
     * type was judged by its name only.
     */
    public function testAParameterTypeThatNeedsAMissingIdentitySourceIsTakenForItsSubtype(): void
    {
        $this->assertFalse(class_exists('MyAdmin\\Accounts'), 'this test needs MyAdmin\\Accounts absent');
        $prefix = $this->claimedClasses([
            'MyAccounts' => 'class MyAccounts extends \\MyAdmin\\Accounts {}',
            'Handler' => self::handlerClass('Handler', 'public function __construct(?MyAccounts $accounts = null) {}'),
        ]);

        $failures = $this->failures($this->inspectHandlerRoute('public_api', $prefix.'Handler'));
        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('parameter $accounts asks for MyAdmin\\Accounts, an account identity', $failures[0]->message());
        $findings = $this->inspectHandlerRoute('client_api', $prefix.'Handler');
        $this->assertSame([], $this->failures($findings), $this->messages($findings));
        $this->assertCount(1, $this->notices($findings), $this->messages($findings));
        $this->assertStringContainsString('it needs "MyAdmin\\Accounts", which this environment does not have', $findings[0]->message());
    }

    /**
     * An unknown route type is one failure (the type check's), never a second "may not have a
     * native handler" for the same type.
     */
    public function testAnUnknownRouteTypeOnANativeRouteIsReportedOnce(): void
    {
        $prefix = $this->claimedClasses(['Handler' => self::handlerClass()]);

        $failures = $this->failures($this->inspectHandlerRoute('bogus', $prefix.'Handler'));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('route type "bogus" is not one of the router\'s permission buckets', $failures[0]->message());
    }

    public function testAHandlerTheResolverCanBuildIsValidOnEveryType(): void
    {
        $prefix = $this->claimedClasses([
            'Plain' => self::handlerClass('Plain'),
            'Seamed' => self::handlerClass(
                'Seamed',
                'public function __construct(\\Psr\\Log\\LoggerInterface $log, \\Psr\\Http\\Message\\ResponseFactoryInterface $responses, ?\\Closure $seam = null, int $limit = 5, $raw = null, int|string $u = 1, ?\\DateTimeInterface $clock = null) {}'
            ),
            'Base' => self::handlerClass('Base'),
            'Child' => 'final class Child extends Base {}',
        ]);

        foreach (['Plain', 'Seamed', 'Child'] as $name) {
            foreach (['public_api' => '[]', 'public' => "['public' => true]", 'client' => '[]', 'admin_api' => '[]'] as $type => $options) {
                $findings = $this->inspectHandlerRoute($type, $prefix.$name, $options);
                $this->assertSame([], $findings, $name.' on '.$type.': '.$this->messages($findings));
            }
        }
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function refusedNativeTypes(): array
    {
        return ['admin_ajax' => ['admin_ajax'], 'public_ajax' => ['public_ajax']];
    }

    /**
     * @dataProvider refusedNativeTypes
     */
    public function testARefusedTypeIsAFailureEvenWithAGoodHandler(string $type): void
    {
        $prefix = $this->claimedClasses(['Handler' => self::handlerClass()]);

        $failures = $this->failures($this->inspectHandlerRoute($type, $prefix.'Handler', "['public' => true]"));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('route type "'.$type.'" may not have a native handler;', $failures[0]->message());
    }

    public function testAParentMissingFromAClaimedNamespaceIsAFailure(): void
    {
        $prefix = $this->claimedClasses(['Child' => 'class Child extends Absent {}']);

        $failures = $this->failures($this->inspectHandlerRoute('client_api', $prefix.'Child'));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('it needs "'.$prefix.'Absent", which is missing from a namespace', $failures[0]->message());
    }

    /**
     * A plugin handler extending a core base class (`MyAdmin\Http\Api\ApiController`) cannot be
     * loaded in the plugin's own CI: an environment gap, never a failure.
     */
    public function testAParentNothingHereClaimsIsOnlyANotice(): void
    {
        $prefix = $this->claimedClasses(['Child' => 'final class Child extends \\K8cNobodyClaims\\Http\\Api\\ApiController {}']);

        $findings = $this->inspectHandlerRoute('client_api', $prefix.'Child');

        $this->assertSame([], $this->failures($findings), $this->messages($findings));
        $notices = $this->notices($findings);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('it needs "K8cNobodyClaims\\Http\\Api\\ApiController", which this environment does not have', $notices[0]->message());
        $this->assertFalse(class_exists($prefix.'Child', false));
    }

    /**
     * PHP matches a declared class name in any case, Composer's file lookup does not. A handler
     * named in another case than its file declares is judged by the file lookup alone, so its
     * verdict does not depend on whether the right spelling was loaded first in this process: a
     * production request to that route alone finds no file and answers 500.
     */
    public function testAHandlerNamedInAnotherCaseIsAFailureWhateverLoadedFirst(): void
    {
        $prefix = $this->claimedClasses(['Report' => self::handlerClass('Report')]);
        $right = str_replace('\\', '\\\\', $prefix.'Report');
        $wrong = str_replace('\\', '\\\\', $prefix.'report');

        foreach (['right first' => [$right, $wrong], 'wrong first' => [$wrong, $right]] as $order => $classes) {
            $plugin = $this->makePlugin(
                "        \$loader->add_handler('client_api', '/k8c_".($order === 'right first' ? 'a' : 'b')."_one', '{$classes[0]}', ['GET']);\n"
                ."        \$loader->add_handler('client_api', '/k8c_".($order === 'right first' ? 'a' : 'b')."_two', '{$classes[1]}', ['GET']);"
            );
            $findings = $this->inspect($plugin);
            $failures = $this->failures($findings);
            $this->assertCount(1, $failures, $order.': '.$this->messages($findings));
            $this->assertCount(1, $findings, $order.': '.$this->messages($findings));
            $this->assertSame($prefix.'report', $failures[0]->context()['handler'], $order);
        }
        // declared by now: the wrong spelling is named as such
        $failures = $this->failures($this->inspectHandlerRoute('client', $prefix.'report'));
        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString(
            'native handler class "'.$prefix.'report" is declared here as "'.$prefix.'Report", in a different case',
            $failures[0]->message()
        );
        $this->assertSame([], $this->inspectHandlerRoute('client', $prefix.'Report'));
        // judged by the file lookup alone: a spelling whose namespace no autoloader here claims is the
        // usual "cannot be looked up here" notice, as if the class were not declared at all
        $unclaimed = $this->inspectHandlerRoute('client_api', strtolower($prefix).'Report');
        $this->assertSame([], $this->failures($unclaimed), $this->messages($unclaimed));
        $this->assertCount(1, $unclaimed, $this->messages($unclaimed));
        $this->assertStringContainsString('cannot be looked up here: no Composer autoloader in this environment claims its namespace', $unclaimed[0]->message());
    }

    /**
     * A class_alias() reflects as its target, so it is not a case difference. With a file of its own
     * the alias is found as any class is. Without one, a request has the alias only if something
     * declared it first: a Composer "files" autoload does on every request (core builds the route),
     * a class_alias() in the target's own file only once the target has loaded (a request to the
     * route alone answers 500). B-11 cannot tell the two apart, so an alias it finds declared is a
     * notice, never a silent pass, and its target is still checked; one not declared yet is not
     * found at all.
     */
    public function testAHandlerNamedByAClassAliasIsANoticeUnlessItHasAFile(): void
    {
        // eager, as a Composer "files" autoload declares it before any route is looked up
        $eager = $this->claimedClasses([
            'NewReport' => self::handlerClass('NewReport'),
            'NotAHandler' => 'final class NotAHandler {}',
        ]);
        class_alias($eager.'NewReport', $eager.'OldReport');
        class_alias($eager.'NotAHandler', $eager.'OldPlain');
        foreach (['client_api' => '[]', 'client' => '[]', 'public_api' => '[]'] as $type => $options) {
            $findings = $this->inspectHandlerRoute($type, $eager.'OldReport', $options);
            $this->assertSame([], $this->failures($findings), $type.': '.$this->messages($findings));
            $this->assertCount(1, $findings, $type.': '.$this->messages($findings));
            $this->assertStringContainsString(
                'native handler class "'.$eager.'OldReport" is declared here only as an alias of "'.$eager.'NewReport" (class_alias())',
                $findings[0]->message()
            );
            $this->assertStringNotContainsString('in a different case', $findings[0]->message());
            $plain = $this->inspectHandlerRoute($type, $eager.'OldPlain', $options);
            $this->assertCount(1, $this->notices($plain), $type.': '.$this->messages($plain));
            $this->assertCount(1, $this->failures($plain), $type.': the target is still checked: '.$this->messages($plain));
            $this->assertStringContainsString('does not implement Psr\\Http\\Server\\RequestHandlerInterface', $this->failures($plain)[0]->message());
        }

        // an alias in a namespace no autoloader claims is still named as an alias, not left unknown
        $unclaimed = 'K8cUnclaimedAlias'.getmypid().'x'.spl_object_id($this).'\\OldReport';
        class_alias($eager.'NewReport', $unclaimed);
        $findings = $this->inspectHandlerRoute('client_api', $unclaimed);
        $this->assertCount(1, $findings, $this->messages($findings));
        $this->assertFalse($findings[0]->isFailure());
        $this->assertStringContainsString('is declared here only as an alias of "'.$eager.'NewReport"', $findings[0]->message());

        // lazy, declared in the target's own file: before the target loads the alias is not there
        // (not found, a failure); once it is, the alias is a notice, never a silent pass
        foreach (['alias first', 'target first'] as $order) {
            $lazy = $this->claimedClasses([
                'NewThing' => self::handlerClass('NewThing')."class_alias(NewThing::class, __NAMESPACE__.'\\\\OldThing');\n",
            ]);
            $old = str_replace('\\', '\\\\', $lazy.'OldThing');
            $new = str_replace('\\', '\\\\', $lazy.'NewThing');
            $calls = $order === 'alias first' ? [$old, $new] : [$new, $old];
            $plugin = $this->makePlugin(
                "        \$loader->add_handler('client_api', '/k8c_lazy_one', '{$calls[0]}', ['GET']);\n"
                ."        \$loader->add_handler('client_api', '/k8c_lazy_two', '{$calls[1]}', ['GET']);"
            );
            $findings = $this->inspect($plugin);
            $this->assertCount(1, $findings, $order.': '.$this->messages($findings));
            $this->assertSame($lazy.'OldThing', $findings[0]->context()['handler'], $order);
            if ($order === 'alias first') {
                $this->assertTrue($findings[0]->isFailure(), $order);
                $this->assertStringContainsString('is not found: a Composer autoloader here claims its namespace', $findings[0]->message());
            } else {
                $this->assertFalse($findings[0]->isFailure(), $order);
                $this->assertStringContainsString('is declared here only as an alias of "'.$lazy.'NewThing"', $findings[0]->message());
            }
        }

        // an alias with a file of its own is found like any class, whatever loaded first
        $filed = $this->claimedClasses([
            'NewFiled' => self::handlerClass('NewFiled'),
            'OldFiled' => "class_alias(NewFiled::class, __NAMESPACE__.'\\\\OldFiled');",
        ]);
        $this->assertSame([], $this->inspectHandlerRoute('client_api', $filed.'OldFiled'));
        $this->assertTrue(class_exists($filed.'OldFiled', false));
        $this->assertSame([], $this->inspectHandlerRoute('public_api', $filed.'OldFiled'));
    }

    public function testAFileThatDoesNotDeclareTheClassIsAFailure(): void
    {
        $prefix = $this->claimedClasses(['Handler' => self::handlerClass('Other')]);

        $failures = $this->failures($this->inspectHandlerRoute('client_api', $prefix.'Handler'));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('is not declared by the file a Composer autoloader here maps it to', $failures[0]->message());
    }

    public function testAFileThatDoesNotCompileIsAFailure(): void
    {
        $prefix = $this->claimedClasses(['Handler' => 'class Handler {']);

        $failures = $this->failures($this->inspectHandlerRoute('client_api', $prefix.'Handler'));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('does not compile (ParseError: ', $failures[0]->message());
    }

    /**
     * Anything else the file throws while it loads (here at its top level) cannot be pinned on
     * the class from here: a notice, and what it printed is not B-11's to report.
     */
    public function testAFileThatThrowsWhileLoadingIsANotice(): void
    {
        $prefix = $this->claimedClasses(['Handler' => "echo 'loaded';\nthrow new \\RuntimeException('needs a core constant');\n"]);

        $findings = $this->inspectHandlerRoute('client_api', $prefix.'Handler');

        $this->assertSame([], $this->failures($findings), $this->messages($findings));
        $notices = $this->notices($findings);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('could not be loaded here (RuntimeException: needs a core constant)', $notices[0]->message());
    }

    /**
     * Without psr/http-server-handler (this package's own environment, and most plugins'), a
     * handler that implements the interface cannot be loaded: a notice. A class that does load
     * there cannot implement it: a failure. Run apart, because the other tests load a stand-in.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWithoutTheInterfaceInstalledAHandlerIsANoticeAndAPlainClassAFailure(): void
    {
        $this->assertFalse(interface_exists('Psr\\Http\\Server\\RequestHandlerInterface'), 'this process must not have it');
        $prefix = $this->claimedClasses([
            'Handler' => 'final class Handler implements \\Psr\\Http\\Server\\RequestHandlerInterface {}',
            'Plain' => 'final class Plain {}',
        ]);

        $handler = $this->inspectHandlerRoute('client_api', $prefix.'Handler');
        $this->assertSame([], $this->failures($handler), $this->messages($handler));
        $this->assertCount(1, $this->notices($handler));
        $this->assertStringContainsString(
            'needs Psr\\Http\\Server\\RequestHandlerInterface to load, and that interface is not installed here',
            $this->notices($handler)[0]->message()
        );

        $plain = $this->failures($this->inspectHandlerRoute('client_api', $prefix.'Plain'));
        $this->assertCount(1, $plain, $this->messages($plain));
        $this->assertStringContainsString('does not implement Psr\\Http\\Server\\RequestHandlerInterface', $plain[0]->message());
    }

    // --- source -------------------------------------------------------------

    /**
     * MyAdmin autoloads a native handler and never loads the source file, so the route is served
     * as if none were given: a notice telling the author the source is ignored, not a failure.
     * A null (or empty) source registers no requirement in the Loader (`$source != ''`), so it is
     * no source at all.
     */
    public function testANativeHandlerWithASourceFileIsANoticeInBothModes(): void
    {
        $body = "        \$loader->add_route_requirement('client_api', Handler::class, '/src/handler.php', '/apiv2/k8c', ['GET']);\n"
            ."        \$loader->add_route_requirement('client_api', Handler::class, null, '/apiv2/k8c/null', ['GET']);\n"
            ."        \$loader->add_route_requirement('client', 'legacy_page', '/src/legacy_page.php', '/legacy_page', ['GET']);";

        foreach (['execute' => [], 'source-scan' => ['paramType' => '\\DateTimeImmutable ']] as $mode => $options) {
            $class = $this->makePlugin($body, $options + ['after' => self::handlerClass()]);
            $findings = $this->inspect($class);
            $this->assertSame([], $this->failures($findings), $mode.': '.$this->messages($findings));
            $notices = $this->notices($findings);
            $this->assertCount(1, $notices, $mode.': '.$this->messages($findings));
            $this->assertStringContainsString('also gives the source file "/src/handler.php", which MyAdmin ignores', $notices[0]->message());
            $this->assertStringContainsString('The route is served without it; drop the source', $notices[0]->message());
            $this->assertSame('/apiv2/k8c', $notices[0]->context()['path']);
            $this->assertSame($mode, $notices[0]->context()['mode']);
        }
    }

    public function testTheRecordingLoaderKeepsEachRegistrationsSource(): void
    {
        $loader = new TierB11RecordingLoader();

        $loader->add_page_requirement('thing', '/src/thing.php');
        $loader->add_handler('client_api', '/apiv2/thing', 'Vendor\\Thing', ['GET'], ['middleware' => ['A' => 'b']]);
        $loader->add_route_requirement('client_api', 'Vendor\\Other', '/src/other.php', '/apiv2/other', ['GET']);
        $loader->add_route_requirement('client', ['Vendor\\Pair', 'METHOD'], 'x.php');

        $this->assertSame(
            ['/src/thing.php', '/src/thing.php', '', '/src/other.php', 'x.php'],
            array_column($loader->registrations(), 'source')
        );
        $this->assertSame(
            [null, null, ['middleware' => ['A' => 'b']], null, null],
            array_column($loader->registrations(), 'options'),
            'add_handler() is still recorded with the options it stored'
        );
        $this->assertSame(['thing' => '/src/thing.php', 'Vendor\\Other' => '/src/other.php'], $loader->get_requirements());
    }

    /**
     * Legacy routes keep every check they had: a source file (or none) is theirs to give.
     */
    public function testALegacyRouteWithASourceFileIsNotJudgedByTheNativeChecks(): void
    {
        $class = $this->makePlugin(
            "        \$loader->add_route_requirement('client', 'legacy_page', '/src/legacy_page.php', '/legacy_page', ['GET']);\n"
            ."        \$loader->add_route_requirement('client_api', ['Vendor\\\\Api', 'METHOD'], '', '/apiv2/legacy', ['GET', 'POST']);\n"
            ."        \$loader->add_route_requirement('client_ajax', 'legacy_ajax', '', '/ajax/legacy_ajax', ['POST']);"
        );

        $this->assertSame([], $this->inspect($class));
    }

    // --- options ------------------------------------------------------------

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function wellFormedOptions(): array
    {
        return [
            'none' => ['client_api', '[]'],
            'derived legacy' => ['client', '[]'],
            'legacy named' => ['admin', "['legacy' => 'old_page']"],
            'legacy null' => ['client', "['legacy' => null]"],
            'fallback function' => ['client_api', "['fallback' => 'old_api']"],
            'fallback pair' => ['admin_api', "['fallback' => ['\\\\MyAdmin\\\\Api\\\\Old', 'METHOD']]"],
            'fallback pair, no backslash' => ['client_api', "['fallback' => ['Vendor\\\\Old', 'get']]"],
            'fallback null' => ['client_api', "['fallback' => null]"],
            'middleware map' => ['client_ajax', "['middleware' => ['\\\\MyAdmin\\\\Http\\\\Middleware\\\\RequireAclMiddleware' => 'system_config']]"],
            'middleware short class' => ['admin', "['middleware' => ['RequireAcl' => 'x', 'B' => 3]]"],
            'middleware empty' => ['public_api', "['middleware' => []]"],
            'middleware null' => ['public_api', "['middleware' => null]"],
            'public true' => ['public', "['public' => true]"],
            'public false on a non-public type' => ['client_api', "['public' => false]"],
            'all four' => ['client', "['legacy' => 'p', 'fallback' => 'p', 'middleware' => ['A\\\\B' => 'acl'], 'public' => false]"],
        ];
    }

    /**
     * @dataProvider wellFormedOptions
     */
    public function testWellFormedOptionsAreAccepted(string $type, string $options): void
    {
        $prefix = $this->claimedClasses(['Handler' => self::handlerClass()]);

        $findings = $this->inspectHandlerRoute($type, $prefix.'Handler', $options);

        $this->assertSame([], $findings, $this->messages($findings));
    }

    /**
     * @return array<string,array{0:string,1:string,2:string}>
     */
    public static function malformedOptions(): array
    {
        return [
            'misspelt key' => ['client', "['middelware' => ['A' => 'b']]", 'route option "middelware" is not one MyAdmin reads'],
            'list instead of map' => ['client', "[['RequireAcl' => 'x']]", 'route option #0 is not one MyAdmin reads'],
            'legacy not a name' => ['admin', "['legacy' => 'old-page']", '"legacy" must name the page function'],
            'legacy not a string' => ['admin', "['legacy' => 5]", 'not integer 5'],
            'legacy empty' => ['client', "['legacy' => '']", '"legacy" must name the page function'],
            'legacy with a trailing newline' => ['admin', "['legacy' => \"old\\n\"]", '"legacy" must name the page function'],
            'fallback with a trailing newline' => ['client_api', "['fallback' => \"old\\n\"]", '"fallback" must be a legacy handler'],
            'fallback namespaced function' => ['client_api', "['fallback' => 'Vendor\\\\old_api']", '"fallback" must be a legacy handler'],
            'fallback Class::method' => ['client_api', "['fallback' => 'Old::get']", '"fallback" must be a legacy handler'],
            'fallback one element' => ['client_api', "['fallback' => ['Old']]", 'not an array'],
            'fallback three elements' => ['client_api', "['fallback' => ['Old', 'get', 'x']]", '"fallback" must be a legacy handler'],
            'fallback keyed pair' => ['client_api', "['fallback' => ['c' => 'Old', 'm' => 'get']]", '"fallback" must be a legacy handler'],
            'fallback false' => ['client_api', "['fallback' => false]", 'not false'],
            'fallback empty' => ['client_api', "['fallback' => '']", 'not ""'],
            'fallback pair, method not a name' => ['client_api', "['fallback' => ['\\\\A\\\\B', 'a-b']]", '"fallback" must be a legacy handler'],
            'fallback pair, empty method' => ['client_api', "['fallback' => ['A\\\\B', '']]", '"fallback" must be a legacy handler'],
            'middleware a string' => ['client', "['middleware' => 'RequireAcl']", 'but it is "RequireAcl"'],
            'middleware false' => ['client', "['middleware' => false]", 'but it is false'],
            'middleware a list' => ['client', "['middleware' => ['RequireAcl']]", 'but entry #0 names no class'],
            'middleware key not a class' => ['client', "['middleware' => ['require-acl' => 'x']]", 'but entry "require-acl" names no class'],
            'middleware argument not scalar' => ['admin_api', "['middleware' => ['RequireAcl' => ['x']]]", 'but the argument of RequireAcl is an array'],
            'middleware on public_api' => ['public_api', "['middleware' => ['RequireAcl' => 'x']]", 'route option "middleware" is not allowed on a "public_api" route: '],
            'middleware on public' => ['public', "['public' => true, 'middleware' => ['RequireAcl' => 'x']]", 'route option "middleware" is not allowed on a "public" route: '],
            'public a string on a non-public type' => ['client_api', "['public' => 'yes']", '"public" must be true or false, not "yes"'],
        ];
    }

    /**
     * Each malformed option is one failure naming the route; the route is otherwise valid.
     *
     * @dataProvider malformedOptions
     */
    public function testMalformedOptionsAreAFailure(string $type, string $options, string $expected): void
    {
        $prefix = $this->claimedClasses(['Handler' => self::handlerClass()]);

        $findings = $this->inspectHandlerRoute($type, $prefix.'Handler', $options);

        $this->assertCount(1, $findings, $this->messages($findings));
        $this->assertTrue($findings[0]->isFailure());
        $this->assertStringStartsWith('route option ', $findings[0]->message());
        $this->assertStringContainsString($expected, $findings[0]->message());
        $this->assertSame('/k8c_route', $findings[0]->context()['path']);
    }

    /**
     * On an opt-in public type a public option that is not exactly true is the route-type
     * failure already; it is not reported a second time as a malformed option.
     */
    public function testANonBooleanPublicOptionOnAPublicTypeIsReportedOnce(): void
    {
        $prefix = $this->claimedClasses(['Handler' => self::handlerClass()]);

        $failures = $this->failures($this->inspectHandlerRoute('public_file', $prefix.'Handler', "['public' => 'yes']"));

        $this->assertCount(1, $failures, $this->messages($failures));
        $this->assertStringContainsString('"public_file" may not have a native handler unless', $failures[0]->message());
    }

    public function testEveryMalformedOptionOfARouteIsReported(): void
    {
        $prefix = $this->claimedClasses(['Handler' => self::handlerClass()]);

        $failures = $this->failures($this->inspectHandlerRoute(
            'public_api',
            $prefix.'Handler',
            "['legacy' => 'a b', 'fallback' => 'A\\\\b', 'middleware' => 'x', 'extra' => 1, 'public' => 1]"
        ));

        $this->assertCount(6, $failures, $this->messages($failures));
    }

    // --- the mirrored core lists -------------------------------------------

    /**
     * The lists B-11 mirrors from MyAdmin core, pinned: a change here must be a deliberate
     * edit, made with the core change it follows (and released before a plugin relies on it).
     */
    public function testTheMirroredCoreListsArePinned(): void
    {
        $this->assertSame(['client', 'admin', 'client_api', 'admin_api', 'public_api', 'client_ajax'], TierB11RoutesWellFormed::NATIVE_TYPES);
        $this->assertSame(['public', 'public_file'], TierB11RoutesWellFormed::OPT_IN_PUBLIC_TYPES);
        $this->assertSame(['public', 'public_file', 'public_api'], TierB11RoutesWellFormed::PUBLIC_TYPES);
        $this->assertSame(['client_api', 'admin_api', 'client', 'admin', 'client_ajax'], TierB11RoutesWellFormed::ROUTE_OPTIONS_TYPES);
        $this->assertSame(['legacy', 'fallback', 'middleware', 'public'], TierB11RoutesWellFormed::ROUTE_OPTIONS);
        $this->assertSame('Psr\\Http\\Server\\RequestHandlerInterface', TierB11RoutesWellFormed::HANDLER_INTERFACE);
        $this->assertSame('MyAdmin\\App\\Contracts\\DatabaseInterface', TierB11RoutesWellFormed::DATABASE_INTERFACE);
        $this->assertCount(24, TierB11RoutesWellFormed::CONTAINER_IDS);
        $this->assertContains('Psr\\Log\\LoggerInterface', TierB11RoutesWellFormed::CONTAINER_IDS);
        $this->assertNotContains('DateTimeInterface', TierB11RoutesWellFormed::CONTAINER_IDS);
        $this->assertCount(12, TierB11RoutesWellFormed::PUBLIC_REFUSED_TYPES);
        $this->assertContains('MyAdmin\\Security\\SecretBox', TierB11RoutesWellFormed::PUBLIC_REFUSED_TYPES);
        $this->assertSame(['Invoker\\InvokerInterface'], TierB11RoutesWellFormed::PUBLIC_REFUSED_BOUND_IDS);
        $this->assertSame([], array_diff(TierB11RoutesWellFormed::PUBLIC_REFUSED_BOUND_IDS, TierB11RoutesWellFormed::CONTAINER_IDS));
        $this->assertSame([], array_intersect(TierB11RoutesWellFormed::PUBLIC_REFUSED_BOUND_IDS, TierB11RoutesWellFormed::PUBLIC_REFUSED_TYPES));
        $this->assertSame([], array_diff(TierB11RoutesWellFormed::NATIVE_TYPES, TierB11RoutesWellFormed::VALID_TYPES));
        $this->assertSame([], array_diff(TierB11RoutesWellFormed::ROUTE_OPTIONS_TYPES, TierB11RoutesWellFormed::NATIVE_TYPES));
    }

    /**
     * When a MyAdmin core checkout is at hand (this package installed in its vendor/, or named
     * by MYADMIN_CORE_DIR), the mirrored lists and patterns equal core's source text. Without
     * one only the pin above runs: no skip, since a standalone clone is the normal case.
     */
    public function testTheMirroredCoreListsMatchACoreCheckoutWhenOneIsAtHand(): void
    {
        $core = getenv('MYADMIN_CORE_DIR');
        if (!is_string($core) || $core === '') {
            $core = dirname(__DIR__, 6);
        }
        $file = function (string $relative) use ($core): ?string {
            $path = rtrim($core, '/').'/include/'.$relative;
            return is_file($path) ? (string)file_get_contents($path) : null;
        };
        $resolver = $file('Http/Kernel/HandlerResolver.php');
        if ($resolver === null) {
            $this->assertNull($resolver, 'no core checkout at hand; the pin above stands alone');
            return;
        }
        $list = function (?string $source, string $const): array {
            $this->assertNotNull($source);
            $this->assertSame(1, preg_match('/const\s+'.$const.'\s*=\s*\[([^\]]*)\]/', (string)$source, $m), $const);
            preg_match_all("/'([^']*)'/", $m[1], $items);
            return $items[1];
        };
        // the value of a single-quoted PHP string constant, read from source text
        $pattern = function (?string $source, string $const): string {
            $this->assertSame(1, preg_match("/const\\s+{$const}\\s*=\\s*'((?:[^'\\\\]|\\\\.)*)'/", (string)$source, $m), $const);
            return strtr($m[1], ['\\\\' => '\\', "\\'" => "'"]);
        };
        $this->assertSame($list($resolver, 'NATIVE_TYPES'), TierB11RoutesWellFormed::NATIVE_TYPES);
        $this->assertSame($list($resolver, 'OPT_IN_PUBLIC_TYPES'), TierB11RoutesWellFormed::OPT_IN_PUBLIC_TYPES);
        $this->assertStringContainsString('use '.TierB11RoutesWellFormed::DATABASE_INTERFACE.';', $resolver);
        $this->assertStringContainsString('use '.TierB11RoutesWellFormed::HANDLER_INTERFACE.';', $resolver);
        $this->assertSame($list($file('Http/Legacy/HandlerAttributes.php'), 'PUBLIC_TYPES'), TierB11RoutesWellFormed::PUBLIC_TYPES);
        // IDENTITY_SOURCES + CREDENTIAL_SOURCES, written as ::class (or a quoted name) in core
        $classList = function (string $source, string $const): array {
            $this->assertSame(1, preg_match('/const\\s+'.$const.'\\s*=\\s*\\[(.*?)\\];/s', $source, $m), $const);
            preg_match_all("/\\\\?([A-Za-z_\\\\]+)::class|'([^']+)'/", $m[1], $items, PREG_SET_ORDER);
            return array_map(function (array $i) {
                return isset($i[2]) && $i[2] !== '' ? str_replace('\\\\', '\\', $i[2]) : $i[1];
            }, $items);
        };
        $identity = array_map(function (string $name) {
            return $name === 'ContainerInterface' ? 'Psr\\Container\\ContainerInterface' : $name;
        }, array_merge($classList($resolver, 'IDENTITY_SOURCES'), $classList($resolver, 'CREDENTIAL_SOURCES')));
        $this->assertSame($identity, TierB11RoutesWellFormed::PUBLIC_REFUSED_TYPES);
        // every id ContainerFactory sets, its use imports resolved, plus PHP-DI's four
        $factory = (string)$file('App/ContainerFactory.php');
        preg_match_all('/^use\\s+([^;\\s]+)(?:\\s+as\\s+(\\w+))?;/m', $factory, $uses, PREG_SET_ORDER);
        $imports = [];
        foreach ($uses as $use) {
            $imports[isset($use[2]) ? $use[2] : substr((string)strrchr('\\'.$use[1], '\\'), 1)] = $use[1];
        }
        preg_match_all('/->set\\(\\s*\\\\?([A-Za-z_\\\\]+)::class/', $factory, $sets);
        $ids = array_map(function (string $name) use ($imports) {
            return strpos($name, '\\') !== false ? $name : ($imports[$name] ?? 'MyAdmin\\App\\'.$name);
        }, $sets[1]);
        // the list is closed only while autowiring is off and nothing else adds definitions
        $this->assertStringContainsString('->useAutowiring(false);', $factory);
        $this->assertStringNotContainsString('addDefinitions', $factory);
        // PHP-DI's own entries (core's vendor copy when there is one): every id, and which of them
        // hold the container itself, an identity source on a public route by value
        $phpDi = $this->phpDiSelfEntries(rtrim($core, '/').'/vendor/php-di/php-di/src/Container.php');
        if ($phpDi === null) {
            $phpDi = [
                'DI\\Container' => true,
                'Psr\\Container\\ContainerInterface' => true,
                'DI\\FactoryInterface' => true,
                'Invoker\\InvokerInterface' => true,
            ];
        }
        $ids = array_merge($ids, array_keys($phpDi));
        $byValue = array_values(array_diff(array_keys(array_filter($phpDi)), TierB11RoutesWellFormed::PUBLIC_REFUSED_TYPES));
        $this->assertSame($byValue, TierB11RoutesWellFormed::PUBLIC_REFUSED_BOUND_IDS);
        $expected = TierB11RoutesWellFormed::CONTAINER_IDS;
        sort($ids);
        sort($expected);
        $this->assertSame($expected, $ids);
        $this->assertSame($list($file('Http/Kernel/MiddlewareGroups.php'), 'ROUTE_OPTIONS_TYPES'), TierB11RoutesWellFormed::ROUTE_OPTIONS_TYPES);
        $table = $file('Http/Kernel/RouteTable.php');
        $this->assertSame($pattern($table, 'FUNCTION_NAME'), TierB11RoutesWellFormed::FUNCTION_NAME);
        $this->assertSame($pattern($table, 'METHOD_NAME'), TierB11RoutesWellFormed::FUNCTION_NAME);
        $this->assertSame($pattern($table, 'CLASS_NAME'), TierB11RoutesWellFormed::OPTION_CLASS_NAME);
    }

    /**
     * PHP-DI's self-registered entries, read from its Container constructor's `resolvedEntries`
     * literal: id => whether the value is the container (`$this` or its delegate), or null when
     * the file is not at hand.
     *
     * @return array<string,bool>|null
     */
    private function phpDiSelfEntries(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $source = (string)file_get_contents($path);
        $this->assertSame(1, preg_match('/\\$this->resolvedEntries\\s*=\\s*\\[(.*?)\\];/s', $source, $m), 'resolvedEntries');
        preg_match_all('/^use\\s+([^;\\s]+);/m', $source, $uses);
        $imports = [];
        foreach ($uses[1] as $use) {
            $imports[substr((string)strrchr('\\'.$use, '\\'), 1)] = $use;
        }
        preg_match_all('/([A-Za-z_\\\\]+)::class\\s*=>\\s*([^,\\]]+)/', $m[1], $entries, PREG_SET_ORDER);
        $this->assertNotSame([], $entries);
        $result = [];
        foreach ($entries as $entry) {
            $name = $entry[1] === 'self' ? 'DI\\Container' : ($imports[$entry[1]] ?? 'DI\\'.$entry[1]);
            $result[$name] = in_array(trim($entry[2]), ['$this', '$this->delegateContainer'], true);
        }
        return $result;
    }
}
