<?php

namespace Tests\MyAdmin\Plugins;

use MyAdmin\Plugins\Loader;
use MyAdmin\Plugins\Testing\Contract\TierB11RecordingLoader;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Loader::add_handler() and the Loader's refusal of surplus arguments (core plan_psr.md K8.1, K8.2).
 *
 * add_handler() registers a native handler class with optional route options, which MyAdmin's
 * router reads as the route tuple's 4th element. The guarantees pinned here:
 *
 *  - the options reach get_routes() as element [3], on the plain Loader and through
 *    TierB11RecordingLoader (the one subclass that overrides add_route_requirement());
 *  - `client` and `client_ajax` routes get their '/admin' twin, with the same options;
 *  - page types derive the `legacy` option from the path when the caller does not pass it;
 *  - every add_* method refuses more arguments than it declares, so a route option can never
 *    be dropped silently, while add_route_requirement() keeps its five parameters;
 *  - an override that does not store the tuple is never left with a malformed [3]-only entry.
 *
 * @covers \MyAdmin\Plugins\Loader
 * @covers \MyAdmin\Plugins\Testing\Contract\TierB11RecordingLoader
 */
class LoaderAddHandlerTest extends TestCase
{
    public function testOptionsAreStoredAsTheFourthTupleElementAndReachGetRoutes(): void
    {
        $loader = new Loader();
        $options = ['middleware' => ['RequireAcl' => 'system_config'], 'fallback' => ['\\MyAdmin\\Api\\Ping', 'METHOD']];

        $loader->add_handler('admin_api', '/admin/apiv2/ping', '\\MyAdmin\\Api\\PingHandler', ['GET'], $options);

        $this->assertSame(
            ['/admin/apiv2/ping' => ['admin_api', '\\MyAdmin\\Api\\PingHandler', ['GET'], $options]],
            $loader->get_routes()
        );
    }

    public function testNoOptionsKeepsTheThreeElementTupleAndRegistersNoRequirement(): void
    {
        $loader = new Loader();

        $loader->add_handler('client_api', '/apiv2/thing', 'Vendor\\Thing', ['GET', 'POST']);

        $this->assertSame(['/apiv2/thing' => ['client_api', 'Vendor\\Thing', ['GET', 'POST']]], $loader->get_routes());
        $this->assertSame([], $loader->get_requirements(), 'a native handler is autoloaded, never a requirement');
    }

    public function testOldConsumersReadingOnlyTheFirstThreeElementsSeeTheSameTuple(): void
    {
        $loader = new Loader();
        $loader->add_handler('admin_api', '/admin/apiv2/x', 'Vendor\\X', ['GET'], ['middleware' => ['A' => 'b']]);

        $route = $loader->get_routes()['/admin/apiv2/x'];
        $this->assertSame(['admin_api', 'Vendor\\X', ['GET']], array_slice($route, 0, 3));
    }

    public function testClientRouteGetsItsAdminTwinWithTheSameOptions(): void
    {
        $loader = new Loader();
        $options = ['middleware' => ['RequireAcl' => 'view_customer'], 'legacy' => 'thing'];

        $loader->add_handler('client', '/thing', 'Vendor\\Thing', ['GET'], $options);

        $routes = $loader->get_routes();
        $this->assertSame(['/admin/thing', '/thing'], array_keys($routes));
        $this->assertSame(['client', 'Vendor\\Thing', ['GET'], $options], $routes['/thing']);
        $this->assertSame(['client', 'Vendor\\Thing', ['GET'], $options], $routes['/admin/thing']);
    }

    public function testClientAjaxRouteGetsItsAdminTwinWithTheSameOptions(): void
    {
        $loader = new Loader();
        $options = ['middleware' => ['RequireAcl' => 'x']];

        $loader->add_handler('client_ajax', '/ajax/thing', 'Vendor\\AjaxThing', ['POST'], $options);

        $routes = $loader->get_routes();
        $this->assertSame(['/admin/ajax/thing', '/ajax/thing'], array_keys($routes));
        $this->assertSame(['client_ajax', 'Vendor\\AjaxThing', ['POST'], $options], $routes['/ajax/thing']);
        $this->assertSame(['client_ajax', 'Vendor\\AjaxThing', ['POST'], $options], $routes['/admin/ajax/thing']);
        $this->assertArrayNotHasKey('legacy', $routes['/ajax/thing'][3], 'client_ajax is not a page type');
    }

    public function testTwinsMatchTheLegacyHelpersPaths(): void
    {
        $legacy = new Loader();
        $legacy->add_page_requirement('thing', '/src/thing.php');
        $legacy->add_ajax_page_requirement('thing', '/src/thing.php');

        $native = new Loader();
        $native->add_handler('client', '/thing', 'Vendor\\Thing', ['GET', 'POST']);
        $native->add_handler('client_ajax', '/ajax/thing', 'Vendor\\Thing', ['GET', 'POST']);

        $this->assertSame(array_keys($legacy->get_routes()), array_keys($native->get_routes()));
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function untwinnedTypes(): array
    {
        return [
            'admin' => ['admin', '/admin/thing'],
            'client_api' => ['client_api', '/apiv2/thing'],
            'admin_api' => ['admin_api', '/admin/apiv2/thing'],
            'public_api' => ['public_api', '/apiv2/public/thing'],
            'public' => ['public', '/thing'],
        ];
    }

    /**
     * @dataProvider untwinnedTypes
     */
    public function testOtherTypesRegisterOnlyTheirOwnPath(string $type, string $path): void
    {
        $loader = new Loader();

        $loader->add_handler($type, $path, 'Vendor\\Thing', ['GET']);

        $this->assertSame([$path], array_keys($loader->get_routes()));
    }

    public function testClientPageDerivesLegacyFromThePathBasename(): void
    {
        $loader = new Loader();

        $loader->add_handler('client', '/view_thing', 'Vendor\\ViewThing', ['GET']);

        $routes = $loader->get_routes();
        $this->assertSame(['legacy' => 'view_thing'], $routes['/view_thing'][3]);
        $this->assertSame(['legacy' => 'view_thing'], $routes['/admin/view_thing'][3], 'the twin carries it too');
    }

    public function testAdminPageDerivesLegacyFromThePathBasename(): void
    {
        $loader = new Loader();

        $loader->add_handler('admin', '/admin/system_thing', 'Vendor\\SystemThing', ['GET'], ['middleware' => ['A' => 'b']]);

        $this->assertSame(
            ['middleware' => ['A' => 'b'], 'legacy' => 'system_thing'],
            $loader->get_routes()['/admin/system_thing'][3]
        );
    }

    public function testAnExplicitLegacyOptionWins(): void
    {
        $loader = new Loader();

        $loader->add_handler('admin', '/admin/new_name', 'Vendor\\Thing', ['GET'], ['legacy' => 'old_name']);

        $this->assertSame(['legacy' => 'old_name'], $loader->get_routes()['/admin/new_name'][3]);
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function nonPageTypes(): array
    {
        return [
            'client_ajax' => ['client_ajax', '/ajax/thing'],
            'client_api' => ['client_api', '/apiv2/thing'],
            'admin_api' => ['admin_api', '/admin/apiv2/thing'],
            'public' => ['public', '/thing'],
        ];
    }

    /**
     * @dataProvider nonPageTypes
     */
    public function testNonPageTypesDeriveNoLegacy(string $type, string $path): void
    {
        $loader = new Loader();

        $loader->add_handler($type, $path, 'Vendor\\Thing', ['GET']);

        $this->assertCount(3, $loader->get_routes()[$path], 'no options, so no 4th element');
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function segmentsThatAreNotFunctionNames(): array
    {
        return [
            'a placeholder' => ['/thing/{id}'],
            'a leading digit' => ['/9x'],
            'a dash' => ['/x-y'],
            'a trailing slash' => ['/thing/'],
            'a trailing newline' => ["/thing\n"],
        ];
    }

    /**
     * @dataProvider segmentsThatAreNotFunctionNames
     */
    public function testNoLegacyIsDerivedFromASegmentThatIsNotAFunctionName(string $path): void
    {
        $loader = new Loader();

        $loader->add_handler('client', $path, 'Vendor\\Thing', ['GET']);

        $this->assertCount(3, $loader->get_routes()[$path]);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function classNamesThatAreNotNamespaced(): array
    {
        return [
            'a function name' => ['foo'],
            'a global name with a leading backslash' => ['\\foo'],
            'an un-namespaced class' => ['Foo'],
            'a method reference' => ['A\\B::m'],
            'a trailing backslash' => ['A\\'],
            'an empty segment' => ['A\\\\B'],
            'a leading digit in a segment' => ['A\\9B'],
            'an empty name' => [''],
            'a trailing newline' => ["Vendor\\Thing\n"],
        ];
    }

    /**
     * add_handler() registers native handler classes only: anything else would be stored as a
     * legacy tuple, which core serves on some paths without reading its options.
     *
     * @dataProvider classNamesThatAreNotNamespaced
     */
    public function testAClassNameThatIsNotNamespacedIsRefusedAndRegistersNothing(string $class): void
    {
        $loader = new Loader();

        try {
            $loader->add_handler('client', '/foo', $class, ['GET'], ['middleware' => ['A' => 'b']]);
            $this->fail('add_handler() accepted "'.$class.'"');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('"'.$class.'" is not a namespaced class name', $e->getMessage());
            $this->assertStringContainsString(Loader::class.'::add_handler()', $e->getMessage());
        }
        $this->assertSame([], $loader->get_routes());
        $this->assertSame([], $loader->get_requirements());
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function namespacedClassNames(): array
    {
        return [
            'two segments' => ['Vendor\\Thing'],
            'a leading backslash' => ['\\Vendor\\Thing'],
            'deep, with digits and underscores' => ['My_Vendor\\Pkg2\\_Thing9'],
            'a non-ascii byte' => ["Vendor\\Th\xc3\xa9me"],
        ];
    }

    /**
     * @dataProvider namespacedClassNames
     */
    public function testANamespacedClassNameIsAcceptedAsGiven(string $class): void
    {
        $loader = new Loader();

        $loader->add_handler('admin_api', '/admin/apiv2/x', $class, ['GET']);

        $this->assertSame(['/admin/apiv2/x' => ['admin_api', $class, ['GET']]], $loader->get_routes());
    }

    /**
     * The full argument list for every public add_* method, each exactly as long as the
     * method's declared parameter list (pinned by the next test).
     *
     * @return array<string,array{0:string,1:array<int,mixed>}>
     */
    public static function addMethods(): array
    {
        return [
            'add_route_requirement' => ['add_route_requirement', ['client', 'fn', '', '/fn', ['GET']]],
            'add_handler' => ['add_handler', ['client_api', '/apiv2/fn', 'Vendor\\Fn', ['GET'], ['middleware' => []]]],
            'add_page_requirement' => ['add_page_requirement', ['fn', '/src/fn.php', ['GET']]],
            'add_root_page_requirement' => ['add_root_page_requirement', ['fn', '/src/fn.php', ['GET']]],
            'add_public_requirement' => ['add_public_requirement', ['fn', '/src/fn.php', ['GET']]],
            'add_public_file' => ['add_public_file', ['fn', '/src/fn.php', ['GET']]],
            'add_ajax_page_requirement' => ['add_ajax_page_requirement', ['fn', '/src/fn.php', ['GET']]],
            'add_api_page_requirement' => ['add_api_page_requirement', ['fn', '/src/fn.php', ['GET']]],
            'add_admin_api_page_requirement' => ['add_admin_api_page_requirement', ['fn', '/src/fn.php', ['GET']]],
            'add_apmin_api_page_requirement' => ['add_apmin_api_page_requirement', ['fn', '/src/fn.php', ['GET']]],
            'add_admin_page_requirement' => ['add_admin_page_requirement', ['fn', '/src/fn.php', ['GET']]],
            'add_requirement' => ['add_requirement', ['fn', '/src/fn.php', ['GET']]],
        ];
    }

    public function testEveryPublicAddMethodIsCoveredAndItsArgumentListIsFull(): void
    {
        $declared = [];
        foreach ((new ReflectionClass(Loader::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (strpos($method->getName(), 'add_') === 0) {
                $declared[$method->getName()] = $method->getNumberOfParameters();
            }
        }
        $provided = [];
        foreach (self::addMethods() as $row) {
            $provided[$row[0]] = count($row[1]);
        }
        ksort($declared);
        ksort($provided);
        $this->assertSame(
            $declared,
            $provided,
            'a new add_* method needs a row here, and so its own refuseExtraArguments() call'
        );
    }

    /**
     * @dataProvider addMethods
     * @param array<int,mixed> $args
     */
    public function testEveryAddMethodAcceptsItsDeclaredArguments(string $method, array $args): void
    {
        foreach ([new Loader(), new TierB11RecordingLoader()] as $loader) {
            $loader->{$method}(...$args);
        }
        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider addMethods
     * @param array<int,mixed> $args
     */
    public function testEveryAddMethodRefusesAnExtraArgument(string $method, array $args): void
    {
        foreach ([new Loader(), new TierB11RecordingLoader()] as $loader) {
            $args[] = ['middleware' => ['RequireAcl' => 'system_config']];
            try {
                $loader->{$method}(...$args);
                $this->fail(get_class($loader).'::'.$method.'() dropped a surplus argument silently');
            } catch (\ArgumentCountError $e) {
                $this->assertStringContainsString($method.'() takes at most '.(count($args) - 1).' arguments', $e->getMessage());
                $this->assertStringContainsString(get_class($loader), $e->getMessage(), 'the message names the class called');
            }
            array_pop($args);
            $this->assertSame([], $loader->get_routes(), 'a refused call registers nothing');
            $this->assertSame([], $loader->get_requirements(), 'a refused call registers nothing');
        }
    }

    public function testAddRouteRequirementKeepsItsFiveParameterSignature(): void
    {
        $method = new ReflectionMethod(Loader::class, 'add_route_requirement');
        $this->assertSame(5, $method->getNumberOfParameters());
        $this->assertSame(
            ['type', 'function', 'source', 'path', 'methods'],
            array_map(function (\ReflectionParameter $p) {
                return $p->getName();
            }, $method->getParameters())
        );
        $override = new ReflectionMethod(TierB11RecordingLoader::class, 'add_route_requirement');
        $this->assertSame(TierB11RecordingLoader::class, $override->getDeclaringClass()->getName());
        $this->assertSame(5, $override->getNumberOfParameters());
    }

    /**
     * MyAdmin calls get_routes($adminRoutes) (core include/Http/Kernel/RouteTable.php), an
     * argument the Loader ignores; refusing it would fatal every request.
     */
    public function testGetRoutesStillAcceptsTheArgumentCorePasses(): void
    {
        $loader = new Loader();
        $loader->add_handler('client_api', '/apiv2/x', 'Vendor\\X', ['GET']);

        $this->assertSame($loader->get_routes(), $loader->get_routes(true));
    }

    public function testOptionsReachGetRoutesThroughTheRecordingLoader(): void
    {
        $loader = new TierB11RecordingLoader();
        $options = ['middleware' => ['RequireAcl' => 'system_config']];

        $loader->add_handler('client', '/thing', 'Vendor\\Thing', ['GET'], $options);

        $expected = $options + ['legacy' => 'thing'];
        $routes = $loader->get_routes();
        $this->assertSame(['client', 'Vendor\\Thing', ['GET'], $expected], $routes['/thing']);
        $this->assertSame(['client', 'Vendor\\Thing', ['GET'], $expected], $routes['/admin/thing']);

        $registrations = $loader->registrations();
        $this->assertSame(['/thing', '/admin/thing'], array_column($registrations, 'path'));
        $this->assertSame([$expected, $expected], array_column($registrations, 'options'));
    }

    /**
     * @return array<string,array{0:class-string<Loader>}>
     */
    public static function storingLoaders(): array
    {
        return [
            'the base Loader' => [Loader::class],
            'the recording loader' => [TierB11RecordingLoader::class],
        ];
    }

    /**
     * Registering the same handler twice (a router file included twice, or a plugin listener
     * repeating core's call) is a legitimate re-registration: the path holds this call's tuple,
     * already carrying the same options, and the second call must not throw.
     *
     * @dataProvider storingLoaders
     * @param class-string<Loader> $loaderClass
     */
    public function testTheSameAddHandlerCalledTwiceIsNoError(string $loaderClass): void
    {
        $loader = new $loaderClass();
        $options = ['middleware' => ['RequireAcl' => 'system_config']];

        $loader->add_handler('client', '/thing', '\\Vendor\\Thing', ['GET'], $options);
        $loader->add_handler('client', '/thing', '\\Vendor\\Thing', ['GET'], $options);

        $expected = ['client', '\\Vendor\\Thing', ['GET'], $options + ['legacy' => 'thing']];
        $this->assertSame(['/admin/thing' => $expected, '/thing' => $expected], $loader->get_routes());
    }

    /**
     * A native handler repointing a legacy page (K8: `add_page_requirement('thing')` and later
     * `add_handler('client', '/thing', ...)`) overwrites both twins with its own tuple and
     * options, every time it runs.
     *
     * @dataProvider storingLoaders
     * @param class-string<Loader> $loaderClass
     */
    public function testAddHandlerAfterALegacyPageAtThePathTakesItOverWithoutError(string $loaderClass): void
    {
        $loader = new $loaderClass();
        $options = ['middleware' => ['RequireAcl' => 'system_config']];

        $loader->add_page_requirement('thing', 'x.php');
        $loader->add_handler('client', '/thing', '\\Vendor\\Thing', ['GET'], $options);
        $loader->add_handler('client', '/thing', '\\Vendor\\Thing', ['GET'], $options);

        $expected = ['client', '\\Vendor\\Thing', ['GET'], $options + ['legacy' => 'thing']];
        $this->assertSame(['/admin/thing' => $expected, '/thing' => $expected], $loader->get_routes());
        $this->assertSame(['thing' => 'x.php'], $loader->get_requirements(), 'the legacy page\'s requirement stays');
    }

    /**
     * The recorder labels only the registrations of the add_handler() call itself: the legacy
     * page registered earlier at the same paths keeps `options` null, although the tuple now
     * stored there carries options.
     */
    public function testRecordingLoaderLabelsOnlyTheAddHandlerCallsOwnRegistrations(): void
    {
        $loader = new TierB11RecordingLoader();
        $options = ['middleware' => ['RequireAcl' => 'system_config']];

        $loader->add_page_requirement('thing', 'x.php');
        $loader->add_handler('client', '/thing', 'Vendor\\Thing', ['GET'], $options);

        $registrations = $loader->registrations();
        $this->assertSame(['/thing', '/admin/thing', '/thing', '/admin/thing'], array_column($registrations, 'path'));
        $this->assertSame(['thing', 'thing', 'Vendor\\Thing', 'Vendor\\Thing'], array_column($registrations, 'function'));
        $expected = $options + ['legacy' => 'thing'];
        $this->assertSame([null, null, $expected, $expected], array_column($registrations, 'options'));
    }

    public function testRecordingLoaderRecordsNullOptionsForAPlainTuple(): void
    {
        $loader = new TierB11RecordingLoader();

        $loader->add_page_requirement('thing', '/src/thing.php');
        $loader->add_handler('client_api', '/apiv2/thing', 'Vendor\\Thing', ['GET']);

        $this->assertSame([null, null, null], array_column($loader->registrations(), 'options'));
    }

    public function testAnOverrideThatDoesNotStoreTheTupleLeavesNoMalformedEntry(): void
    {
        $loader = new LoaderAddHandlerTestNonStoringLoader();

        $loader->add_handler('client', '/thing', 'Vendor\\Thing', ['GET'], ['middleware' => ['A' => 'b']]);
        $loader->add_handler('admin_api', '/admin/apiv2/x', 'Vendor\\X', ['GET'], ['middleware' => ['A' => 'b']]);

        $this->assertSame([], $loader->get_routes(), 'no [3 => $options] entry without its tuple');
        $this->assertSame(3, $loader->calls, 'the override was still called, twin included');
    }

    /**
     * An override that stored nothing over an earlier registration leaves that tuple served at
     * the path. It never inherits the options, and the call throws rather than drop them.
     */
    public function testAnEarlierRouteAtThePathNeverInheritsTheOptionsAndTheCallThrows(): void
    {
        $loader = new LoaderAddHandlerTestNonStoringLoader();
        $loader->seed('/thing', ['client', 'thing', ['GET', 'POST']]);

        try {
            $loader->add_handler('client', '/thing', 'Vendor\\Thing', ['GET'], ['middleware' => ['A' => 'b']]);
            $this->fail('the options were dropped silently');
        } catch (\LogicException $e) {
            $this->assertStringContainsString(
                '::add_handler(): /thing does not hold the tuple this call registered, so its options would be dropped',
                $e->getMessage()
            );
        }

        $this->assertSame(['/thing' => ['client', 'thing', ['GET', 'POST']]], $loader->get_routes());
    }

    /**
     * The type half of the identity check: same class, another type at the path.
     */
    public function testAnEarlierTupleWithTheSameClassButAnotherTypeIsNotThisCallsTuple(): void
    {
        $loader = new LoaderAddHandlerTestNonStoringLoader();
        $loader->seed('/admin/apiv2/thing', ['client_api', 'Vendor\\Thing', ['GET']]);

        try {
            $loader->add_handler('admin_api', '/admin/apiv2/thing', 'Vendor\\Thing', ['GET'], ['middleware' => ['A' => 'b']]);
            $this->fail('the options were dropped silently');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('/admin/apiv2/thing does not hold the tuple', $e->getMessage());
        }

        $this->assertSame(['/admin/apiv2/thing' => ['client_api', 'Vendor\\Thing', ['GET']]], $loader->get_routes());
    }

    /**
     * The class half: same type, another handler at the path.
     */
    public function testAnEarlierTupleWithTheSameTypeButAnotherClassIsNotThisCallsTuple(): void
    {
        $loader = new LoaderAddHandlerTestNonStoringLoader();
        $loader->seed('/admin/apiv2/thing', ['admin_api', 'Vendor\\Other', ['GET']]);

        $this->expectException(\LogicException::class);

        $loader->add_handler('admin_api', '/admin/apiv2/thing', 'Vendor\\Thing', ['GET'], ['middleware' => ['A' => 'b']]);
    }

    /**
     * A path whose entry is not even a tuple is not this call's either.
     */
    public function testAMalformedEntryAtThePathIsNotThisCallsTuple(): void
    {
        $loader = new LoaderAddHandlerTestNonStoringLoader();
        $loader->seed('/admin/apiv2/thing', 'not a tuple');

        $this->expectException(\LogicException::class);

        $loader->add_handler('admin_api', '/admin/apiv2/thing', 'Vendor\\Thing', ['GET'], ['middleware' => ['A' => 'b']]);
    }

    /**
     * An ArrayAccess object that reads like this call's tuple is still not a tuple core can
     * route, so the options are not written onto it.
     */
    public function testAnArrayAccessEntryThatReadsLikeTheTupleIsNotThisCallsTuple(): void
    {
        $loader = new LoaderAddHandlerTestNonStoringLoader();
        $entry = new \ArrayObject(['admin_api', 'Vendor\\Thing', ['GET']]);
        $loader->seed('/admin/apiv2/thing', $entry);

        try {
            $loader->add_handler('admin_api', '/admin/apiv2/thing', 'Vendor\\Thing', ['GET'], ['middleware' => ['A' => 'b']]);
            $this->fail('options written onto an entry that is not an array');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('/admin/apiv2/thing does not hold the tuple', $e->getMessage());
        }

        $this->assertFalse(isset($entry[3]));
    }

    /**
     * Without options there is nothing to drop, so an earlier tuple is left alone silently.
     */
    public function testWithoutOptionsAnEarlierTupleAtThePathIsLeftAlone(): void
    {
        $loader = new LoaderAddHandlerTestNonStoringLoader();
        $loader->seed('/admin/apiv2/thing', ['client_api', 'Vendor\\Thing', ['GET']]);

        $loader->add_handler('admin_api', '/admin/apiv2/thing', 'Vendor\\Thing', ['GET']);

        $this->assertSame(['/admin/apiv2/thing' => ['client_api', 'Vendor\\Thing', ['GET']]], $loader->get_routes());
    }
}

/**
 * A subclass whose add_route_requirement() override (five parameters, like
 * TierB11RecordingLoader's) records nothing.
 */
class LoaderAddHandlerTestNonStoringLoader extends Loader
{
    /** @var int */
    public $calls = 0;

    public function add_route_requirement($type, $function, $source = '', $path = false, $methods = false)
    {
        $this->calls++;
    }

    /**
     * @param mixed $tuple
     */
    public function seed(string $path, $tuple): void
    {
        $this->routes[$path] = $tuple;
    }
}
