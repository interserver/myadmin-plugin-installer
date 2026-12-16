<?php
/**
 * @author Joe Huss <detain@interserver.net>
 * @copyright 2026
 * @package MyAdmin
 * @category Testing
 */

namespace MyAdmin\Plugins\Testing\Contract;

use ReflectionMethod;

/**
 * Tier-B-11 — every route a plugin registers is well-formed.
 *
 * ---------------------------------------------------------------------------------
 * HOW ROUTES ARE ACTUALLY REGISTERED (verified, not assumed)
 * ---------------------------------------------------------------------------------
 * There is no `getRoutes()` anywhere in the fleet — zero of 70 `src/Plugin.php` files
 * declare one. Routes appear only as a **side effect** of the `function.requirements` hook:
 *
 * ```php
 * public static function getHooks()      { return ['function.requirements' => [__CLASS__, 'getRequirements']]; }
 * public static function getRequirements(GenericEvent $event)
 * {
 *     $loader = $event->getSubject();                       // a MyAdmin\Plugins\Loader
 *     $loader->add_page_requirement('abuse', '/../vendor/detain/myadmin-abuse-plugin/src/abuse.php');
 * }
 * ```
 *
 * Fleet census of `vendor/detain/myadmin-*\/src/Plugin.php`: 52 packages declare
 * `getRequirements()`, but only **27** register a route — 221 `add_page_requirement()` calls
 * plus a single `add_admin_page_requirement()`. The other 168 `$loader->` calls are
 * `add_requirement()`, which loads a file for a function name and registers no route at all.
 * `add_route_requirement()` is never called directly by a plugin. The remaining 42 packages
 * register nothing and are reported **not applicable**, not passed.
 *
 * ---------------------------------------------------------------------------------
 * NOT-APPLICABLE, NOT SKIPPED (R-4)
 * ---------------------------------------------------------------------------------
 * Those 42 used to be {@see Finding::skipped()}, and that was the single largest source of
 * the confusion R-4 fixed: `backups-module` registers neither routes nor requirement paths,
 * and the identical fact made B-10 green and B-11 grey. A grey dash claims *the check could
 * not run*, and this check ran perfectly well — it drove the handler, watched every
 * `$loader->` call, and observed that none of them registered a route. Nothing is missing
 * from the fleet's coverage because of these cells, so they must not be counted as if
 * something were.
 *
 * The two empty outcomes are therefore split by *why* they are empty, and the split follows
 * the observation, not the message:
 *
 *  - **not applicable** — the observation succeeded and saw no route registrations: a handler
 *    that ran and registered none, a source scan that found no call sites, or no
 *    `function.requirements` handler to begin with.
 *  - **skip** — the observation itself did not complete: the class will not load, the handler
 *    could neither be executed nor read from disk, or the scan recovered call sites whose
 *    arguments are not literals and so could not be replayed. A route may well be registered
 *    there; this inspector cannot say.
 *
 * ---------------------------------------------------------------------------------
 * TWO OBSERVATION MODES, ONE OBSERVATION POINT
 * ---------------------------------------------------------------------------------
 * Routes are observed on a real {@see TierB11RecordingLoader}, so path composition, the
 * `['GET', 'POST']` default and the `'/'.$function` default are production behaviour rather
 * than a model of it. How the loader gets driven depends on what is installed:
 *
 *  - **`execute`** — the handler is invoked with a `GenericEvent` wrapping the recorder.
 *    Used whenever `Symfony\Component\EventDispatcher\GenericEvent` is loadable, which is the
 *    case in every plugin's own CI, since each plugin requires `symfony/event-dispatcher`.
 *  - **`source-scan`** — {@see TierB11RouteCallScanner} recovers the call sites from tokens
 *    and replays them onto the recorder. Used when the handler cannot be invoked.
 *
 * The fallback is load-bearing rather than defensive: `symfony/event-dispatcher` is **not**
 * a dependency of this installer package, so inside this repo `GenericEvent` does not exist
 * and every real plugin's type-hinted handler raises a `TypeError`. Execute-only would
 * therefore skip 27 of 27 route-registering packages here — the same vacuous green the
 * `getRoutes()` design produced, just spelled "skipped". Every {@see Finding} carries the
 * mode it was observed in, so a triage matrix never has to guess.
 *
 * ---------------------------------------------------------------------------------
 * WHAT IS ASSERTED, AND WHY EACH ONE IS A REAL BREAK
 * ---------------------------------------------------------------------------------
 * Consumption is `public_html/route.php`: `$r->addRoute($route[2], $path, $route)`, then
 * `$handlerPerm = $handler[0]; $handlerFunc = $handler[1];`.
 *
 *  1. **path starts with `/`** — FastRoute matches against `urldecode($urlPath)`, which
 *     always begins with `/`. A path that does not is unreachable. FAILURE.
 *  2. **handler is non-empty** — `$route[1]` reaches `call_user_func()` in route.php. An
 *     empty string or a malformed callable array is a fatal on dispatch. FAILURE.
 *     The `[SomeClass::class, 'METHOD']` form is the documented multi-verb convention —
 *     route.php:242 rewrites the literal `'METHOD'` to the lowercased request method — and is
 *     explicitly accepted, not flagged.
 *  3. **methods are known verbs** — route.php dispatches on `$_SERVER['REQUEST_METHOD']`,
 *     which is always uppercase, so a lowercase or invented verb can never match. An empty
 *     list registers a route reachable by nothing. FAILURE.
 *     A bare string (`'GET'` rather than `['GET']`) is a NOTICE, not a failure:
 *     `FastRoute\RouteCollector::addRoute()` does `foreach ((array) $httpMethod ...)`, and
 *     core's own `include/config/router.php` uses the bare form on ~40 lines. Flagging it
 *     would be inventing a rule the router does not have.
 *  4. **route type is in the router's permission vocabulary** — route.php:283 gates both the
 *     session check and the admin check on exact string membership. A typo'd type is not a
 *     cosmetic problem: it silently drops out of both gates, leaving the route unauthenticated.
 *     FAILURE.
 *  5. **no duplicate path within one plugin** — the loader stores `$this->routes[$path] = ...`,
 *     so a repeat registration discards the earlier one with no diagnostic. FAILURE.
 *
 *  6. **a native handler can be served** (core plan_psr.md K5.2, K8.3a) — a string handler
 *     containing a backslash is a native handler class to MyAdmin's router
 *     (`HandlerResolver::isNativeHandler()`), registered with `Loader::add_handler()` and an
 *     empty source: a valid route target, not a function name. The check is structural (see
 *     "WHAT THE NATIVE CHECK VERIFIES" below): it never builds or runs the handler. These FAIL,
 *     each a 500 on every request to the route (or a route that never answers as registered):
 *     the name is not a namespaced class name once its leading `\` are trimmed
 *     (`HandlerResolver::make()` refuses it before any lookup); the route type may not have a
 *     native handler ({@see NATIVE_TYPES}, plus `public`/`public_file` only with the
 *     `['public' => true]` option, `HandlerResolver::allowsType()`); the class is missing
 *     although a Composer autoloader in this environment claims its namespace (or the file
 *     that autoloader maps it to does not declare it, or does not compile, or the name is
 *     declared here only in another case, which Composer's file lookup does not find); the
 *     class does not implement `Psr\Http\Server\RequestHandlerInterface`; the class cannot be built by
 *     `HandlerResolver::make()` from what MyAdmin's container binds (on every route type); and
 *     the route options are malformed ({@see checkOptions()}). A registration that also gives a
 *     source file is a NOTICE: MyAdmin ignores the file (a native handler is autoloaded, never
 *     loaded as a requirement) and serves the route. What this environment cannot answer (no
 *     autoloader claims the namespace, the class needs a core class or the PSR interface to
 *     load, a parameter type throws while loading here or needs a class nothing here claims)
 *     is a NOTICE, never a failure.
 *  7. **no registration is refused or throws** (core plan_psr.md K8.2) — the Loader refuses a
 *     call with more arguments than the method declares (`ArgumentCountError`, so a route
 *     option is never dropped silently), and `add_handler()` is typed. A refused or throwing
 *     call fatals MyAdmin wherever `function.requirements` runs, which is every request. In
 *     `execute` mode such a handler throws and the inspector falls back to `source-scan`,
 *     which reports each such call site as a FAILURE.
 *
 * Deliberately **not** asserted: whether the handler file exists, and whether the source path
 * resolves. That is Tier-B-9/B-10's subject; B-11 observes the registered route, they observe
 * what it points at. Route options are judged for their shape only (the four keys
 * `add_handler()` documents, each in the shape MyAdmin reads): whether a `middleware` class has
 * a factory in MyAdmin's registry is MyAdmin's to say, and its route-table tests own it.
 *
 * ---------------------------------------------------------------------------------
 * WHAT THE NATIVE CHECK VERIFIES, AND WHY IT STOPS THERE (core plan_psr.md K8.3a)
 * ---------------------------------------------------------------------------------
 * The catalogue executes plugin code rather than reflecting over it, and B-11 executes the
 * requirements handler. It does not execute a native handler: that needs a PSR-7 request and
 * MyAdmin's kernel and container, which a plugin's environment does not have, and a handler
 * run outside them would prove nothing about the route. So the native check is structural,
 * and it stops exactly where `HandlerResolver::make()` would need the container:
 *
 *  - the class is located without loading (`ClassLoader::findFile()`), then **autoloaded**
 *    (only when located: never through Composer's include path). A name already declared here
 *    in another case (PHP's class table ignores case) is located by `findFile()` alone, as a
 *    production request that has not loaded it would be, so the verdict does not depend on
 *    what loaded first. A declared name that differs by more than case is a `class_alias()`:
 *    found when it has a file of its own, otherwise a NOTICE (where the alias is declared
 *    decides whether a request has it), and its target is checked either way. Loading runs no plugin
 *    method; it declares the class. A missing parent class or interface is a thrown `Error`
 *    on PHP 7.4+ (`zend_do_link_class()` fetches with `ZEND_FETCH_CLASS_EXCEPTION`), which is
 *    caught and judged: missing from a namespace an autoloader here claims is the plugin's
 *    defect, otherwise (a core base class, or the PSR interface itself not installed) it is
 *    a NOTICE. A declaration that does not fit the interface (an incompatible `handle()`, an
 *    abstract method left) is a PHP compile-time fatal that cannot be caught: it ends the test
 *    process, as it would end every request to the route in production;
 *  - `implementsInterface(RequestHandlerInterface)`, as `make()` does (HandlerResolver.php:124).
 *    A class that loads while that interface is not installed cannot implement it;
 *  - instantiable, and every constructor parameter one `make()` can fill: a class type the
 *    production container binds ({@see CONTAINER_IDS}: autowiring is off and no plugin can add
 *    a definition, so that list is closed), or a default. Anything else without a default, or a
 *    parameter typed `MyAdmin\App\Contracts\DatabaseInterface` or a subtype of it (refused even
 *    with a default), cannot be filled (HandlerResolver.php:251-280); on a public route
 *    ({@see PUBLIC_TYPES}) neither can any member of a type that is or extends an identity or
 *    credential source ({@see PUBLIC_REFUSED_TYPES}, K5.5 rule (c)), default or not, nor a
 *    binding whose value is one ({@see PUBLIC_REFUSED_BOUND_IDS}). Each is a FAILURE on every
 *    type: the container defines no plugin class, so `make()` builds every plugin handler
 *    itself (:109-136). Core's subtype checks autoload each parameter type (`is_a()`, :180,
 *    :260), once per check, so a type whose file does not compile, or that needs a parent
 *    missing from a claimed namespace, or whose file declares something else and would be
 *    included twice in one request, is a FAILURE too ({@see typeLoadBlocker()}). Here a
 *    parameter type is autoloaded once per process, as the handler is; one that needs a core
 *    class it extends is judged as a subtype of it; one whose file throws anything else while
 *    loading here, or that needs a class nothing here claims, is judged by name with a NOTICE
 *    ({@see typeLoadNotice()}), reported when nothing else blocks the build. Not
 *    mirrored, as it needs the handler's code run: an object default (`= new X()`, PHP 8.1)
 *    that is an identity source on a public route (:271-276).
 *
 * ---------------------------------------------------------------------------------
 * THE HANDLER RUNS UNDER A BUFFER, AND THIS INSPECTOR REPORTS WHAT IT PRINTS (R-8)
 * ---------------------------------------------------------------------------------
 * `execute` mode runs plugin code, and so does the `getHooks()` call in
 * {@see handlerMethod()}. Both now go through {@see TierB15NoOutput::capture()}. Unbuffered,
 * a `getRequirements()` carrying a stray `echo` escaped into the PHPUnit process, where
 * `beStrictAboutOutputDuringTests="true"` + `failOnRisky="true"` filed it as
 * `R  This test printed output: …` against **B-11** — the anonymous, mis-attributed report
 * {@see TierB15NoOutput} exists to replace.
 *
 * The `getRequirements()` bytes are **reported here**. B-15 executes `getSettings()` and
 * `getMenu()` and never touches this handler, so there is no owner to defer to and dropping
 * them would leave the defect reported nowhere. It is a real defect: `function.requirements`
 * fires from `tf::set_function_requirements()` during page setup, long before the theme has
 * emitted a byte, so anything printed there lands above `<!DOCTYPE html>`.
 *
 * The `getHooks()` bytes are **discarded**: that call only asks which handler to run, and
 * {@see TierA5HooksAreIdempotent} makes the identical call and reports what it prints.
 *
 * The finding is filed even when the handler registers no routes — the run is then reported
 * as not-applicable *and* a failure, which is honest on both counts: no routes were observed,
 * and bytes were. `Finding::notice()` is not used, because a notice never changes a cell's
 * colour, and printing above `<!DOCTYPE html>` is a defect that has to.
 *
 * `source-scan` mode executes nothing — it replays recovered call sites onto a recorder — so
 * it can print nothing and reports nothing.
 */
class TierB11RoutesWellFormed implements PluginInspector
{
    /**
     * HTTP verbs the router can ever dispatch.
     *
     * @var array<int,string>
     */
    const VALID_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    /**
     * Route types the router recognises.
     *
     * Union of the types `Loader`'s own helpers emit (`client`, `admin`, `public`,
     * `public_file`, `client_ajax`, `admin_api`, `client_api`), the two more its
     * `add_route_requirement()` docblock documents (`public_ajax`, `admin_ajax`), and
     * `public_api`, which core's `include/config/router.php` uses and route.php:198/246
     * branches on.
     *
     * @var array<int,string>
     */
    const VALID_TYPES = [
        'client', 'admin', 'public', 'public_file',
        'client_ajax', 'public_ajax', 'admin_ajax',
        'client_api', 'admin_api', 'public_api',
    ];

    /*
     * The four lists below mirror MyAdmin core (this package must not load core's include/ at
     * run time). Each names the core line it copies, as of core 40d2f95506; the installer's
     * TierB11RoutesWellFormedTest pins the values, and compares them with core's source when
     * a core checkout is beside this package or named by MYADMIN_CORE_DIR. A change in core
     * needs an installer release first.
     */

    /**
     * Route types that may have a native handler: MyAdmin's
     * `MyAdmin\Http\Kernel\HandlerResolver::NATIVE_TYPES` (include/Http/Kernel/HandlerResolver.php:57,
     * core plan_psr.md K5.2).
     *
     * @var array<int,string>
     */
    const NATIVE_TYPES = ['client', 'admin', 'client_api', 'admin_api', 'public_api', 'client_ajax'];

    /**
     * Route types that may have a native handler only with the `['public' => true]` option:
     * `HandlerResolver::OPT_IN_PUBLIC_TYPES` (HandlerResolver.php:60, read by `allowsType()`, :83-89).
     *
     * @var array<int,string>
     */
    const OPT_IN_PUBLIC_TYPES = ['public', 'public_file'];

    /**
     * Route types whose native handler `HandlerResolver::make()` builds as a public one (never
     * from the container): `MyAdmin\Http\Legacy\HandlerAttributes::PUBLIC_TYPES`
     * (include/Http/Legacy/HandlerAttributes.php:68), which `DispatchHandler` passes as make()'s
     * `$public` (include/Http/Kernel/DispatchHandler.php:61).
     *
     * @var array<int,string>
     */
    const PUBLIC_TYPES = ['public', 'public_file', 'public_api'];

    /**
     * Route types whose middleware group runs a route's `middleware` option:
     * `MyAdmin\Http\Kernel\MiddlewareGroups::ROUTE_OPTIONS_TYPES`
     * (include/Http/Kernel/MiddlewareGroups.php:73). A tuple of any other type that carries one is
     * refused by `RouteTypeMiddleware` (include/Http/Middleware/RouteTypeMiddleware.php:38).
     *
     * @var array<int,string>
     */
    const ROUTE_OPTIONS_TYPES = ['client_api', 'admin_api', 'client', 'admin', 'client_ajax'];

    /**
     * The route option keys MyAdmin reads from a tuple's 4th element, the ones
     * `Loader::add_handler()` documents. Any other key is ignored by MyAdmin, so a misspelt
     * `middleware` would serve the route without its gate: B-11 fails it.
     *
     * @var array<int,string>
     */
    const ROUTE_OPTIONS = ['legacy', 'fallback', 'middleware', 'public'];

    /**
     * The interface a native handler implements (`HandlerResolver::make()`, :124).
     *
     * @var string
     */
    const HANDLER_INTERFACE = 'Psr\\Http\\Server\\RequestHandlerInterface';

    /**
     * The constructor parameter type `HandlerResolver::make()` always refuses, default or not
     * (HandlerResolver.php:260): production binds a database that does not implement it.
     *
     * @var string
     */
    const DATABASE_INTERFACE = 'MyAdmin\\App\\Contracts\\DatabaseInterface';

    /**
     * Every class id MyAdmin's production container answers `has()` for: the ones
     * `MyAdmin\App\ContainerFactory::build()` and `::registerHttp()` set (core
     * include/App/ContainerFactory.php:49-77, :90-127; `RequestContextInterface` at :77 is set
     * whenever `$tf` has a request context, which `tf`'s constructor always gives it), and the four
     * PHP-DI registers for itself (php-di/php-di src/Container.php:112-117). Autowiring is off
     * (ContainerFactory.php:45) and no plugin can add a definition, so a constructor parameter
     * whose class type is not one of these, and that has no default, is never filled
     * (`HandlerResolver::argument()`, HandlerResolver.php:258-279). Compared by exact name, as
     * PHP-DI's `has()` compares them (an array key).
     *
     * @var array<int,string>
     */
    const CONTAINER_IDS = [
        'MyAdmin\\tf',
        'MyAdmin\\App\\Output',
        'MyAdmin\\App\\Contracts\\DatabaseInterface',
        'MyAdmin\\App\\Contracts\\SessionInterface',
        'MyAdmin\\App\\Contracts\\AccountsInterface',
        'Symfony\\Component\\EventDispatcher\\EventDispatcherInterface',
        'MyAdmin\\Variables',
        'Detain\\RateLimit\\Adapter',
        'MyAdmin\\Security\\PasswordHasher',
        'MyAdmin\\Security\\SecretBox',
        'MyAdmin\\Security\\ServiceSecrets',
        'MyAdmin\\App\\Contracts\\RequestContextInterface',
        'Psr\\Http\\Message\\ResponseFactoryInterface',
        'Psr\\Http\\Message\\ServerRequestFactoryInterface',
        'Psr\\Http\\Message\\StreamFactoryInterface',
        'Psr\\Http\\Message\\UploadedFileFactoryInterface',
        'Psr\\Http\\Message\\UriFactoryInterface',
        'Psr\\Log\\LoggerInterface',
        'Psr\\EventDispatcher\\EventDispatcherInterface',
        'MyAdmin\\Http\\Kernel\\Kernel',
        'DI\\Container',
        'Psr\\Container\\ContainerInterface',
        'DI\\FactoryInterface',
        'Invoker\\InvokerInterface',
    ];

    /**
     * The types a public route's handler may not ask for, default or not:
     * `HandlerResolver::IDENTITY_SOURCES` and `::CREDENTIAL_SOURCES` (HandlerResolver.php:155-175,
     * K5.5 rule (c)), judged on every named member of the declared type, by name or as a subtype.
     *
     * @var array<int,string>
     */
    const PUBLIC_REFUSED_TYPES = [
        'MyAdmin\\tf',
        'MyAdmin\\Accounts',
        'MyAdmin\\App\\Contracts\\AccountsInterface',
        'MyAdmin\\App\\Contracts\\SessionInterface',
        'MyAdmin\\App\\Contracts\\RequestContextInterface',
        'MyAdmin\\Http\\Kernel\\Kernel',
        'Psr\\Container\\ContainerInterface',
        'DI\\Container',
        'DI\\FactoryInterface',
        'MyAdmin\\Security\\PasswordHasher',
        'MyAdmin\\Security\\SecretBox',
        'MyAdmin\\Security\\ServiceSecrets',
    ];

    /**
     * {@see CONTAINER_IDS} whose production value is an identity source although the id is not
     * one: PHP-DI binds `Invoker\InvokerInterface` to the container itself (php-di/php-di
     * src/Container.php:116). `HandlerResolver::argument()` judges a public handler's resolved
     * value too (HandlerResolver.php:263-267, :229-236), so a public route's handler asking for
     * one of these (by exact name, the container's lookup) is refused. Every other binding hands
     * out no identity or credential (core's ContainerFactory audit, HandlerResolver.php:150-153).
     *
     * @var array<int,string>
     */
    const PUBLIC_REFUSED_BOUND_IDS = ['Invoker\\InvokerInterface'];

    /**
     * A plain PHP function name: what the `legacy` option names, and the string shape of a
     * `fallback` (core `RouteTable::FUNCTION_NAME`, include/Http/Kernel/RouteTable.php:90; METHOD_NAME, :94, is the same pattern).
     *
     * @var string
     */
    const FUNCTION_NAME = '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\z/';

    /**
     * The class of a `[Class, method]` fallback and a `middleware` key: a class name, optionally
     * namespaced, with or without a leading backslash (core `RouteTable::CLASS_NAME`, :92).
     *
     * @var string
     */
    const OPTION_CLASS_NAME = '/^\\\\?[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*\z/';

    /**
     * A class name, optionally namespaced: MyAdmin's `RouteTable::CLASS_NAME` without the
     * optional leading backslash, which is trimmed first.
     *
     * @var string
     */
    const CLASS_NAME = '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*\z/';

    /**
     * Hook key the `Loader` is dispatched on.
     *
     * @var string
     */
    const REQUIREMENTS_HOOK = 'function.requirements';

    /**
     * Handler name used when `getHooks()` cannot be read.
     *
     * @var string
     */
    const DEFAULT_HANDLER = 'getRequirements';

    /**
     * The reason shared by every observation that completed and saw no routes.
     *
     * A constant rather than three string literals so that the three producers of it in
     * {@see observe()} and {@see scanSource()} cannot drift into three slightly different
     * sentences about the same fact — which, once the severity beside them differs, is how a
     * reader stops being able to tell the two empty outcomes apart.
     *
     * @var string
     */
    const NO_ROUTES = 'plugin registers no routes';

    /**
     * @return string
     */
    public function id()
    {
        return 'B-11';
    }

    /**
     * @return string
     */
    public function title()
    {
        return 'Route registrations are well-formed';
    }

    /**
     * @param PluginSubject $subject
     * @return array<int,Finding>
     */
    public function inspect(PluginSubject $subject)
    {
        if (!$subject->isLoadable()) {
            return [Finding::skipped($this->id(), 'plugin class does not load', [
                'class' => $subject->pluginClass(),
            ])];
        }
        $handler = $this->handlerMethod($subject);
        if ($handler === null) {
            // Not a skip: there is no handler, therefore no route registration, therefore
            // nothing of this assertion's kind in this package. The check reached a verdict.
            return [Finding::notApplicable(
                $this->id(),
                'plugin declares no function.requirements handler, so it registers no routes',
                ['class' => $subject->pluginClass()]
            )];
        }
        $observed = $this->observe($subject, $handler);
        $findings = array_merge(
            $this->outputFindings($subject, $handler, $observed['output']),
            $observed['findings']
        );
        if ($observed['registrations'] === [] && $observed['findings'] !== []) {
            // every route call site was refused or threw: the failures say so, and "registers
            // no routes" would be false
            return $findings;
        }
        if ($observed['registrations'] === []) {
            $context = [
                'class' => $subject->pluginClass(),
                'handler' => $handler,
                'mode' => $observed['mode'],
            ];
            $findings[] = $observed['observed']
                ? Finding::notApplicable($this->id(), $observed['emptyReason'], $context)
                : Finding::skipped($this->id(), $observed['emptyReason'], $context);
            return $findings;
        }
        return array_merge($findings, $this->validate($observed['registrations'], $observed['mode']));
    }

    /**
     * The failure for a requirements handler that printed, or nothing when it stayed silent.
     *
     * Separate from {@see validate()} because it is not a statement about a route: it is the
     * one thing this inspector observes that belongs to B-15's subject and has no B-15 owner.
     * See the class docblock.
     *
     * @param PluginSubject $subject
     * @param string        $handler
     * @param string        $output captured bytes, '' when the handler stayed silent
     * @return array<int,Finding>
     */
    private function outputFindings(PluginSubject $subject, $handler, $output)
    {
        if ($output === '') {
            return [];
        }
        return [Finding::failure(
            $this->id(),
            TierB15NoOutput::describeOutput($subject->pluginClass(), $handler.'()', $output)
                .' The "'.self::REQUIREMENTS_HOOK.'" hook fires during page setup, before the theme'
                .' has emitted anything, so this lands above <!DOCTYPE html> in a real request.'
                .' Reported here rather than under B-15 because B-15 executes the settings and menu'
                .' handlers, never this one, so nothing else in the catalogue would ever see these'
                .' bytes.',
            [
                'class' => $subject->pluginClass(),
                'handler' => $handler,
                'mode' => 'execute',
                'bytes' => strlen($output),
                'output' => TierB15NoOutput::excerpt($output),
            ]
        )];
    }

    /**
     * Name of the method bound to `function.requirements`.
     *
     * Read from `getHooks()` where possible so a plugin binding a differently named handler
     * is still followed. `getHooks()` is allowed to throw — nine repos initialise statics
     * from constants such as `PRORATE_BILLING` that do not exist outside a MyAdmin request —
     * so failure falls back to the fleet-wide conventional name.
     *
     * @param PluginSubject $subject
     * @return string|null
     */
    private function handlerMethod(PluginSubject $subject)
    {
        $reflection = $subject->reflection();
        $name = null;
        if ($reflection->hasMethod('getHooks')) {
            // Buffered and dropped: this call is only asking which handler to run, and A-5
            // makes the identical call and reports anything it prints. See the class docblock.
            $method = $reflection->getMethod('getHooks');
            $hooks = null;
            $run = TierB15NoOutput::capture(function () use ($method, &$hooks) {
                $hooks = $method->invoke(null);
            });
            if ($run['error'] === null && is_array($hooks)) {
                $name = $this->handlerFromHooks($hooks);
            }
        }
        if ($name === null) {
            $name = self::DEFAULT_HANDLER;
        }
        if (!$reflection->hasMethod($name)) {
            return null;
        }
        $method = $reflection->getMethod($name);
        return $method->isStatic() && $method->isPublic() ? $method->getName() : null;
    }

    /**
     * @param array<mixed,mixed> $hooks
     * @return string|null
     */
    private function handlerFromHooks(array $hooks)
    {
        foreach ($hooks as $key => $target) {
            if ($key !== self::REQUIREMENTS_HOOK) {
                continue;
            }
            if (is_array($target) && isset($target[1]) && is_string($target[1])) {
                return $target[1];
            }
        }
        return null;
    }

    /**
     * Drives a recording loader, by execution where possible and by source scan otherwise.
     *
     * `observed` is the R-4 severity switch for an empty result, and it is set by whichever
     * branch produced the emptiness rather than derived from `emptyReason` afterwards. True
     * means "the observation completed and there was nothing to see" — a not-applicable cell;
     * false means "the observation did not complete" — a skip. Deriving it from the message
     * would make a reworded sentence silently change a verdict.
     *
     * @param PluginSubject $subject
     * @param string        $handler
     * @return array{registrations:array<int,array<string,mixed>>,mode:string,emptyReason:string,observed:bool,output:string,findings:array<int,Finding>}
     */
    private function observe(PluginSubject $subject, $handler)
    {
        $executed = $this->executeHandler($subject, $handler);
        if ($executed['loader'] !== null) {
            return [
                'registrations' => $executed['loader']->registrations(),
                'mode' => 'execute',
                'emptyReason' => self::NO_ROUTES,
                'observed' => true,
                'output' => $executed['output'],
                'findings' => [],
            ];
        }
        // A handler that printed and *then* threw still printed. The mode falls back to
        // source-scan for the route observation, but the bytes were really written and are
        // carried out rather than dropped with the failed execution.
        return $this->scanSource($subject, $handler) + ['output' => $executed['output']];
    }

    /**
     * Invokes the handler against a recording loader, under an output buffer.
     *
     * Returns the loader *and* whatever escaped, because the two answer different questions
     * and a handler can produce both — or produce bytes and then throw, in which case the
     * loader is null and the bytes are still real.
     *
     * @param PluginSubject $subject
     * @param string        $handler
     * @return array{loader:TierB11RecordingLoader|null,output:string} loader null when the handler could not be invoked
     */
    private function executeHandler(PluginSubject $subject, $handler)
    {
        $eventClass = 'Symfony\\Component\\EventDispatcher\\GenericEvent';
        $loader = new TierB11RecordingLoader();
        $event = class_exists($eventClass) ? new $eventClass($loader) : new SubjectEvent($loader);
        $class = $subject->pluginClass();
        $run = TierB15NoOutput::capture(function () use ($class, $handler, $event) {
            $method = new ReflectionMethod($class, $handler);
            $method->invoke(null, $event);
        });
        return [
            'loader' => $run['error'] === null ? $loader : null,
            'output' => $run['output'],
        ];
    }

    /**
     * Recovers the call sites from tokens and replays them onto a recording loader.
     *
     * @param PluginSubject $subject
     * @param string        $handler
     * @return array{registrations:array<int,array<string,mixed>>,mode:string,emptyReason:string,observed:bool,findings:array<int,Finding>}
     */
    private function scanSource(PluginSubject $subject, $handler)
    {
        $file = $subject->reflection()->getFileName();
        if ($file === false || !is_file($file)) {
            // Neither observation mode was available. This is the real "could not run".
            return [
                'registrations' => [],
                'mode' => 'source-scan',
                'emptyReason' => 'handler could not be executed and the plugin has no readable source file',
                'observed' => false,
                'findings' => [],
            ];
        }
        $calls = TierB11RouteCallScanner::scanFile($file);
        if ($calls === []) {
            // The scan is an observation mode in its own right, not a degraded one — see the
            // class docblock — so a clean scan that found no call sites is a verdict: this
            // plugin registers no routes.
            return [
                'registrations' => [],
                'mode' => 'source-scan',
                'emptyReason' => self::NO_ROUTES,
                'observed' => true,
                'findings' => [],
            ];
        }
        $loader = new TierB11RecordingLoader();
        $unresolved = 0;
        $findings = [];
        foreach ($calls as $call) {
            $refused = $this->refusedArity($loader, $call);
            if ($refused !== null) {
                $findings[] = $refused;
                continue;
            }
            if (!$call['resolved'] || !$this->callable($loader, $call)) {
                $unresolved++;
                continue;
            }
            $loader->setCurrentLine($call['line']);
            try {
                call_user_func_array([$loader, $call['helper']], $call['args']);
            } catch (\Throwable $e) {
                // A literal call the real Loader throws on is the plugin's defect, and an
                // inspector must never throw: report it at its line.
                $findings[] = Finding::failure(
                    $this->id(),
                    'route registration '.$call['helper'].'() throws '.get_class($e).': '.$e->getMessage()
                        .'; MyAdmin runs this call wherever "'.self::REQUIREMENTS_HOOK.'" fires, which is every'
                        .' request',
                    ['mode' => 'source-scan', 'line' => $call['line'], 'helper' => $call['helper']]
                );
            }
        }
        $loader->setCurrentLine(null);
        $registrations = $loader->registrations();
        return [
            'registrations' => $registrations,
            'findings' => $findings,
            'mode' => 'source-scan',
            // Unresolved call sites are routes this inspector knows exist and cannot read.
            // That is a coverage hole, so it stays a skip even though the scan itself
            // completed; "nothing of this kind here" would be a false statement about a
            // package that demonstrably registers something.
            'emptyReason' => $unresolved > 0
                ? $unresolved.' route registration(s) use non-literal arguments and could not be evaluated statically'
                : self::NO_ROUTES,
            'observed' => $unresolved === 0,
        ];
    }

    /**
     * The failure for a call site passing more arguments than the method declares, or null.
     *
     * Judged from the argument count alone, so a call whose arguments are not literals is
     * still caught. An unpacked argument (`...$args`) may pass none, so only the arguments
     * that are not unpacked are counted: a call is refused when those alone are too many.
     *
     * @param TierB11RecordingLoader $loader
     * @param array<string,mixed>    $call
     * @return Finding|null
     */
    private function refusedArity(TierB11RecordingLoader $loader, array $call)
    {
        $unpacked = isset($call['spread']) ? (int)$call['spread'] : 0;
        $passed = $call['argCount'] - $unpacked;
        $method = new ReflectionMethod($loader, $call['helper']);
        if ($method->isVariadic() || $passed <= $method->getNumberOfParameters()) {
            return null;
        }
        return Finding::failure(
            $this->id(),
            'route registration passes '.($unpacked > 0 ? 'at least ' : '').$passed.' arguments to '.$call['helper'].'(), which takes at most '
                .$method->getNumberOfParameters().'; the Loader refuses the call with an ArgumentCountError rather'
                .' than drop the extra argument (a route option would otherwise vanish silently), and MyAdmin runs'
                .' this call wherever "'.self::REQUIREMENTS_HOOK.'" fires, which is every request. Route options'
                .' go in add_handler()\'s fifth argument',
            [
                'mode' => 'source-scan',
                'line' => $call['line'],
                'helper' => $call['helper'],
                'argCount' => $call['argCount'],
                'maxArgs' => $method->getNumberOfParameters(),
            ]
        );
    }

    /**
     * Whether a scanned call can be replayed without an ArgumentCountError.
     *
     * A call with too few arguments is a genuine defect, but it is one the plugin's own
     * suite raises the moment the handler runs; replaying it here would throw out of the
     * inspector, which is exactly what an inspector must never do.
     *
     * @param TierB11RecordingLoader $loader
     * @param array<string,mixed>    $call
     * @return bool
     */
    private function callable(TierB11RecordingLoader $loader, array $call)
    {
        $method = new ReflectionMethod($loader, $call['helper']);
        return $call['argCount'] >= $method->getNumberOfRequiredParameters();
    }

    /**
     * @param array<int,array<string,mixed>> $registrations
     * @param string                         $mode
     * @return array<int,Finding>
     */
    private function validate(array $registrations, $mode)
    {
        $findings = [];
        $seen = [];
        foreach ($registrations as $registration) {
            $context = ['mode' => $mode, 'path' => $registration['path']];
            if ($registration['line'] !== null) {
                $context['line'] = $registration['line'];
            }
            $findings = array_merge(
                $findings,
                $this->checkPath($registration, $context),
                $this->checkHandler($registration, $context),
                $this->checkMethods($registration, $context),
                $this->checkType($registration, $context),
                $this->checkNativeHandler($registration, $context)
            );
            if (!is_string($registration['path'])) {
                continue;
            }
            // array_key_exists, not isset: in execute mode there is no source line, so the
            // stored value is null and isset() would report every duplicate as unseen.
            if (array_key_exists($registration['path'], $seen)) {
                $findings[] = Finding::failure(
                    $this->id(),
                    'route path "'.$registration['path'].'" is registered more than once; the loader keys routes by '
                        .'path, so the earlier registration is silently discarded',
                    $context + ['firstLine' => $seen[$registration['path']]]
                );
                continue;
            }
            $seen[$registration['path']] = $registration['line'];
        }
        return $findings;
    }

    /**
     * @param array<string,mixed> $registration
     * @param array<string,mixed> $context
     * @return array<int,Finding>
     */
    private function checkPath(array $registration, array $context)
    {
        $path = $registration['path'];
        if (!is_string($path) || $path === '') {
            return [Finding::failure(
                $this->id(),
                'route path is not a non-empty string',
                $context + ['pathType' => gettype($path)]
            )];
        }
        if (strpos($path, '/') !== 0) {
            return [Finding::failure(
                $this->id(),
                'route path "'.$path.'" does not start with "/" and can never match a request URI',
                $context
            )];
        }
        return [];
    }

    /**
     * @param array<string,mixed> $registration
     * @param array<string,mixed> $context
     * @return array<int,Finding>
     */
    private function checkHandler(array $registration, array $context)
    {
        $function = $registration['function'];
        if (is_string($function)) {
            return $function === ''
                ? [Finding::failure($this->id(), 'route handler is an empty string', $context)]
                : [];
        }
        if (is_array($function)) {
            // `[SomeClass::class, 'METHOD']` is the documented multi-verb form; route.php
            // rewrites 'METHOD' to the lowercased request method before dispatching.
            $valid = count($function) === 2
                && isset($function[0], $function[1])
                && is_string($function[0]) && $function[0] !== ''
                && is_string($function[1]) && $function[1] !== '';
            return $valid ? [] : [Finding::failure(
                $this->id(),
                'route handler array is not a [class, method] pair',
                $context
            )];
        }
        return [Finding::failure(
            $this->id(),
            'route handler is neither a function name nor a [class, method] pair',
            $context + ['handlerType' => gettype($function)]
        )];
    }

    /**
     * @param array<string,mixed> $registration
     * @param array<string,mixed> $context
     * @return array<int,Finding>
     */
    private function checkMethods(array $registration, array $context)
    {
        $methods = $registration['methods'];
        if (is_string($methods)) {
            if (!in_array($methods, self::VALID_METHODS, true)) {
                return [Finding::failure(
                    $this->id(),
                    'route method "'.$methods.'" is not an HTTP verb the router can dispatch',
                    $context
                )];
            }
            return [Finding::notice(
                $this->id(),
                'route methods given as the bare string "'.$methods.'" rather than an array; FastRoute casts it, '
                    .'so this works, but the array form is the catalogue convention',
                $context
            )];
        }
        if (!is_array($methods)) {
            return [Finding::failure(
                $this->id(),
                'route methods is neither an array nor a string',
                $context + ['methodsType' => gettype($methods)]
            )];
        }
        if ($methods === []) {
            return [Finding::failure(
                $this->id(),
                'route registers an empty method list and is reachable by no request',
                $context
            )];
        }
        $invalid = [];
        foreach ($methods as $method) {
            if (!is_string($method) || !in_array($method, self::VALID_METHODS, true)) {
                $invalid[] = is_string($method) ? $method : gettype($method);
            }
        }
        if ($invalid !== []) {
            return [Finding::failure(
                $this->id(),
                'route methods contain '.implode(', ', array_map(function ($value) {
                    return '"'.$value.'"';
                }, $invalid)).', which the router can never dispatch',
                $context
            )];
        }
        return [];
    }

    /**
     * @param array<string,mixed> $registration
     * @param array<string,mixed> $context
     * @return array<int,Finding>
     */
    private function checkType(array $registration, array $context)
    {
        $type = $registration['type'];
        if (is_string($type) && in_array($type, self::VALID_TYPES, true)) {
            return [];
        }
        return [Finding::failure(
            $this->id(),
            'route type '.(is_string($type) ? '"'.$type.'"' : gettype($type)).' is not one of the router\'s '
                .'permission buckets, so the route drops out of the session and admin gates',
            $context
        )];
    }

    /**
     * Assertion 6: a native handler (a string handler with a backslash) can be served.
     *
     * @param array<string,mixed> $registration
     * @param array<string,mixed> $context
     * @return array<int,Finding>
     */
    private function checkNativeHandler(array $registration, array $context)
    {
        $handler = $registration['function'];
        if (!is_string($handler) || strpos($handler, '\\') === false) {
            return [];
        }
        $context += ['handler' => $handler];
        $class = ltrim($handler, '\\');
        if (strpos($class, '\\') === false || preg_match(self::CLASS_NAME, $class) !== 1) {
            return [Finding::failure(
                $this->id(),
                'route handler "'.$handler.'" contains a backslash, so MyAdmin\'s router treats it as a native'
                    .' handler class, but it is not a namespaced class name; the router refuses to build it'
                    .' (HandlerResolver::make()) and the route answers 500',
                $context
            )];
        }
        $findings = [];
        $type = $registration['type'];
        $options = isset($registration['options']) && is_array($registration['options']) ? $registration['options'] : [];
        $allowed = is_string($type) && (in_array($type, self::NATIVE_TYPES, true)
            || (in_array($type, self::OPT_IN_PUBLIC_TYPES, true) && ($options['public'] ?? false) === true));
        if (!$allowed && is_string($type) && in_array($type, self::VALID_TYPES, true)) {
            $findings[] = Finding::failure(
                $this->id(),
                'route type "'.$type.'" may not have a native handler'
                    .(in_array($type, self::OPT_IN_PUBLIC_TYPES, true)
                        ? ' unless the route carries the [\'public\' => true] option (add_handler()\'s fifth argument)'
                        : '')
                    .'; MyAdmin\'s router refuses the tuple (HandlerResolver::allowsType()) and the route answers 500',
                $context
            );
        }
        $findings = array_merge(
            $findings,
            $this->checkNativeSource($registration, $context),
            $this->checkOptions($registration, $context)
        );
        $located = self::locateClass($class);
        if ($located === 'missing') {
            $findings[] = Finding::failure(
                $this->id(),
                'native handler class "'.$class.'" is not found: a Composer autoloader here claims its namespace'
                    .' and has no file for it, so the router cannot build it and the route answers 500',
                $context
            );
        } elseif ($located === 'miscased') {
            $findings[] = Finding::failure(
                $this->id(),
                'native handler class "'.$class.'" is declared here as "'.(new \ReflectionClass($class))->getName()
                    .'", in a different case: PHP matches declared class names in any case, but Composer\'s file'
                    .' lookup is case-sensitive and has no file for this spelling, so a request that has not'
                    .' already loaded the class cannot build it and the route answers 500',
                $context
            );
        } elseif ($located === 'unknown') {
            $findings[] = Finding::notice(
                $this->id(),
                'native handler class "'.$class.'" cannot be looked up here: no Composer autoloader in this'
                    .' environment claims its namespace, so whether it exists is left to an environment that has it',
                $context
            );
        } else {
            if ($located === 'aliased') {
                $findings[] = Finding::notice(
                    $this->id(),
                    'native handler class "'.$class.'" is declared here only as an alias of "'
                        .(new \ReflectionClass($class))->getName().'" (class_alias()), and no Composer autoloader has a'
                        .' file for that name: a request has the alias only if something declares it before the router'
                        .' looks the class up (a Composer "files" autoload does, on every request; a class_alias() in'
                        .' the target\'s own file does only once the target has loaded, so a request to this route alone'
                        .' answers 500). Give the alias a file of its own, or register the route under the target\'s name.'
                        .' The target is checked below',
                    $context
                );
            }
            $findings = array_merge($findings, $this->checkHandlerClass($class, $type, $context));
        }
        return $findings;
    }

    /**
     * A native handler is autoloaded: a registration that also gives a source file (only
     * `add_route_requirement()` can) registers that file as a function requirement keyed by
     * the class name, which nothing calls, so MyAdmin never loads the file. The route is served
     * as if no source were given, so this is a NOTICE: the source is ignored, not broken.
     *
     * The Loader's own test (`$source != ''`, `Loader::add_route_requirement()`) decides
     * whether a requirement is registered, so the same test decides here.
     *
     * @param array<string,mixed> $registration
     * @param array<string,mixed> $context
     * @return array<int,Finding>
     */
    private function checkNativeSource(array $registration, array $context)
    {
        if (!array_key_exists('source', $registration) || !($registration['source'] != '')) {
            return [];
        }
        $source = $registration['source'];
        return [Finding::notice(
            $this->id(),
            'native handler route also gives the source file '
                .(is_string($source) ? '"'.$source.'"' : gettype($source))
                .', which MyAdmin ignores: it autoloads a native handler class and never loads that file (the'
                .' Loader only registers it as a function requirement named after the class, which nothing'
                .' calls). The route is served without it; drop the source (register the route with'
                .' add_handler(), or add_route_requirement() with an empty source), and declare the class where'
                .' its Composer autoloader finds it',
            $context
        )];
    }

    /**
     * The route options (the tuple's 4th element) are in the shapes MyAdmin reads.
     *
     * Only `add_handler()` stores options, so only a native route has any. Each rule is one
     * MyAdmin applies, and each malformed value is one MyAdmin would silently treat as absent
     * or refuse at run time:
     *
     *  - a key outside {@see ROUTE_OPTIONS} is ignored (a misspelt `middleware` drops the gate);
     *  - `legacy` (null allowed: no derived name) names the page function, a plain PHP function
     *    name, as `PageDispatchGuard` and `LegacyPageShim` compare it;
     *  - `fallback` (null allowed: none) is a plain function name or a `[Class, method]` list,
     *    `RouteTable::hasFallback()` (core include/Http/Kernel/RouteTable.php:109-117); anything
     *    else counts as no fallback, so the rollback (`HTTP_KERNEL_NATIVE` off) 404s the route;
     *  - `middleware` (null or `[]`: none) is a `[MiddlewareClass => scalar argument]` map, as
     *    `MiddlewareGroups::routeMiddleware()` requires before it builds anything (core
     *    include/Http/Kernel/MiddlewareGroups.php:387-420), and only on a type whose group runs
     *    it ({@see ROUTE_OPTIONS_TYPES}); whether the class has a factory is core's to judge;
     *  - `public` (null allowed) is a bool: `allowsType()` reads only exactly `true`. On an
     *    opt-in public type a non-true value is already the route-type failure, so it is not
     *    reported twice.
     *
     * @param array<string,mixed> $registration
     * @param array<string,mixed> $context
     * @return array<int,Finding>
     */
    private function checkOptions(array $registration, array $context)
    {
        $options = isset($registration['options']) ? $registration['options'] : null;
        if (!is_array($options)) {
            return [];
        }
        $type = $registration['type'];
        $problems = [];
        foreach (array_keys($options) as $key) {
            if (!in_array($key, self::ROUTE_OPTIONS, true)) {
                $problems[] = (is_string($key) ? '"'.$key.'"' : '#'.$key).' is not one MyAdmin reads ('
                    .implode(', ', self::ROUTE_OPTIONS).'), so it is ignored: a misspelt "middleware" would serve'
                    .' the route without its gate';
            }
        }
        $legacy = isset($options['legacy']) ? $options['legacy'] : null;
        if ($legacy !== null && (!is_string($legacy) || preg_match(self::FUNCTION_NAME, $legacy) !== 1)) {
            $problems[] = '"legacy" must name the page function the route stands for (a plain PHP function name),'
                .' not '.self::describeValue($legacy).'; PageDispatchGuard and the ?choice= shim compare it with a'
                .' function name, so this one names none';
        }
        if (isset($options['fallback']) && !self::isFallback($options['fallback'])) {
            $problems[] = '"fallback" must be a legacy handler, a plain function name or a [Class, method] pair, not '
                .self::describeValue($options['fallback']).'; MyAdmin counts anything else as no fallback, so with'
                .' HTTP_KERNEL_NATIVE off the route answers 404 instead of its old handler';
        }
        $middleware = isset($options['middleware']) ? $options['middleware'] : null;
        if ($middleware !== null && $middleware !== []) {
            $malformed = self::middlewareProblem($middleware);
            if ($malformed !== null) {
                $problems[] = '"middleware" must be a [MiddlewareClass => argument] map with a scalar argument, but '
                    .$malformed.'; MyAdmin refuses the route (MiddlewareGroups::routeMiddleware()) and it answers 500';
            }
            if (is_string($type) && !in_array($type, self::ROUTE_OPTIONS_TYPES, true)) {
                $problems[] = '"middleware" is not allowed on a "'.$type.'" route: its middleware group does not run'
                    .' the list, so MyAdmin refuses the route (RouteTypeMiddleware) and it answers 500 (allowed on '
                    .implode(', ', self::ROUTE_OPTIONS_TYPES).')';
            }
        }
        $public = isset($options['public']) ? $options['public'] : null;
        if ($public !== null && !is_bool($public) && !in_array($type, self::OPT_IN_PUBLIC_TYPES, true)) {
            $problems[] = '"public" must be true or false, not '.self::describeValue($public)
                .'; MyAdmin reads only exactly true';
        }
        $findings = [];
        foreach ($problems as $problem) {
            $findings[] = Finding::failure($this->id(), 'route option '.$problem, $context);
        }
        return $findings;
    }

    /**
     * `RouteTable::hasFallback()`'s two shapes (core include/Http/Kernel/RouteTable.php:109-117).
     *
     * @param mixed $fallback
     * @return bool
     */
    private static function isFallback($fallback)
    {
        if (is_string($fallback)) {
            return preg_match(self::FUNCTION_NAME, $fallback) === 1;
        }
        return is_array($fallback) && array_keys($fallback) === [0, 1]
            && is_string($fallback[0]) && preg_match(self::OPTION_CLASS_NAME, $fallback[0]) === 1
            && is_string($fallback[1]) && preg_match(self::FUNCTION_NAME, $fallback[1]) === 1;
    }

    /**
     * What makes a non-empty `middleware` value unbuildable, or null when its shape is right.
     *
     * @param mixed $middleware neither null nor []
     * @return string|null
     */
    private static function middlewareProblem($middleware)
    {
        if (!is_array($middleware)) {
            return 'it is '.self::describeValue($middleware);
        }
        foreach ($middleware as $class => $argument) {
            if (!is_string($class) || preg_match(self::OPTION_CLASS_NAME, $class) !== 1) {
                return 'entry '.(is_string($class) ? '"'.$class.'"' : '#'.$class).' names no class';
            }
            if (!is_scalar($argument)) {
                return 'the argument of '.$class.' is '.self::describeValue($argument);
            }
        }
        return null;
    }

    /**
     * @param mixed $value
     * @return string
     */
    private static function describeValue($value)
    {
        if (is_string($value)) {
            return '"'.$value.'"';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return gettype($value).' '.$value;
        }
        return is_array($value) ? 'an array' : gettype($value);
    }

    /**
     * The located class is loadable, a request handler, and buildable without MyAdmin's
     * container where `HandlerResolver::make()` would build it without one. See the class
     * docblock ("WHAT THE NATIVE CHECK VERIFIES") for what is checked and why it stops there.
     *
     * @param string              $class without a leading backslash
     * @param mixed               $type  the route type
     * @param array<string,mixed> $context
     * @return array<int,Finding>
     */
    private function checkHandlerClass($class, $type, array $context)
    {
        $loaded = self::loadClass($class);
        if ($loaded['state'] === 'undeclared') {
            return [Finding::failure(
                $this->id(),
                'native handler class "'.$class.'" is not declared by the file a Composer autoloader here maps it to,'
                    .' so the router cannot find it and the route answers 500',
                $context
            )];
        }
        if ($loaded['state'] === 'broken') {
            return [Finding::failure(
                $this->id(),
                'native handler class "'.$class.'" does not compile ('.$loaded['detail'].'), so every request to the'
                    .' route fails',
                $context
            )];
        }
        if ($loaded['state'] === 'needs') {
            $needed = $loaded['detail'];
            if (strcasecmp($needed, self::HANDLER_INTERFACE) === 0) {
                return [Finding::notice(
                    $this->id(),
                    'native handler class "'.$class.'" needs '.self::HANDLER_INTERFACE.' to load, and that interface'
                        .' is not installed here (psr/http-server-handler), so the class and its constructor are not checked',
                    $context
                )];
            }
            if (self::locateClass($needed) === 'missing') {
                return [Finding::failure(
                    $this->id(),
                    'native handler class "'.$class.'" cannot be loaded: it needs "'.$needed.'", which is missing from a'
                        .' namespace a Composer autoloader here claims, so the route answers 500',
                    $context
                )];
            }
            return [Finding::notice(
                $this->id(),
                'native handler class "'.$class.'" cannot be loaded here: it needs "'.$needed.'", which this'
                    .' environment does not have (a MyAdmin core class seen from a plugin\'s own CI, say), so whether'
                    .' it is a request handler is left to an environment that has it',
                $context
            )];
        }
        if ($loaded['state'] === 'error') {
            return [Finding::notice(
                $this->id(),
                'native handler class "'.$class.'" could not be loaded here ('.$loaded['detail'].'), so whether it is'
                    .' a request handler is left to an environment where it loads',
                $context
            )];
        }
        $reflection = new \ReflectionClass($class);
        // autoloaded when installed; a class that loaded without it cannot implement it
        if (!interface_exists(self::HANDLER_INTERFACE) || !$reflection->implementsInterface(self::HANDLER_INTERFACE)) {
            return [Finding::failure(
                $this->id(),
                'native handler class "'.$class.'" does not implement '.self::HANDLER_INTERFACE.', so the router'
                    .' refuses to use it (HandlerResolver::make()) and the route answers 500',
                $context
            )];
        }
        $public = is_string($type) && in_array($type, self::PUBLIC_TYPES, true);
        $notices = [];
        $blocker = self::constructionBlocker($reflection, $public, $notices);
        if ($blocker === null) {
            $findings = [];
            foreach ($notices as $notice) {
                $findings[] = Finding::notice(
                    $this->id(),
                    'native handler class "'.$class.'" is judged here without one of its parameter types: '.$notice,
                    $context
                );
            }
            return $findings;
        }
        return [Finding::failure(
            $this->id(),
            'native handler class "'.$class.'" cannot be built: '.$blocker.'; '
                .($public
                    ? 'the router builds a "'.$type.'" route\'s handler itself, never from the container'
                    : 'MyAdmin\'s container defines no plugin class (autowiring is off), so the router builds it itself')
                .' (HandlerResolver::make()), and the route answers 500',
            $context
        )];
    }

    /**
     * Declares a located class (autoloading it, under a buffer) and reports how that went.
     *
     * `loaded` (a class, interface or trait of that name now exists), `undeclared` (the autoload
     * ran clean and declared nothing of that name; `redeclares` is true when the file it included
     * declared some other class, interface, trait or function, so including it again is a fatal),
     * `broken` (a `ParseError`), `needs` (a parent, interface or trait is not found; `detail` is its
     * name) or `error` (anything else thrown; `detail` names it). Bytes the file prints are
     * discarded: B-11 reports only what the requirements handler prints.
     *
     * @param string $class without a leading backslash
     * @return array{state:string,detail:string,redeclares:bool}
     */
    private static function loadClass($class)
    {
        // Composer includes a class file with `include`, so a second autoload of a file that did not
        // declare the class (the /admin twin, or a second route) would re-declare whatever it did
        // declare: an uncatchable fatal. Each class is loaded once per process.
        static $results = [];
        $key = strtolower($class);
        if (!isset($results[$key])) {
            $results[$key] = self::loadClassOnce($class);
        }
        return $results[$key];
    }

    /**
     * @param string $class without a leading backslash
     * @return array{state:string,detail:string,redeclares:bool}
     */
    private static function loadClassOnce($class)
    {
        $declared = function () use ($class) {
            return class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false);
        };
        if ($declared()) {
            return ['state' => 'loaded', 'detail' => '', 'redeclares' => false];
        }
        $before = self::declaredNames();
        $run = TierB15NoOutput::capture(function () use ($class) {
            class_exists($class);
        });
        $error = $run['error'];
        if ($error === null) {
            return $declared()
                ? ['state' => 'loaded', 'detail' => '', 'redeclares' => false]
                : ['state' => 'undeclared', 'detail' => '', 'redeclares' => self::declaredFrom(self::classFile($class), $before)];
        }
        if ($error instanceof \ParseError) {
            return ['state' => 'broken', 'detail' => 'ParseError: '.$error->getMessage(), 'redeclares' => false];
        }
        // PHP 8 quotes the name with "", PHP 7.4 with ''
        if ($error instanceof \Error
            && preg_match('/^(?:Class|Interface|Trait|Enum) (["\'])\\\\?([^"\']+)\1 not found$/', $error->getMessage(), $m) === 1
        ) {
            return ['state' => 'needs', 'detail' => $m[2], 'redeclares' => false];
        }
        return ['state' => 'error', 'detail' => get_class($error).': '.$error->getMessage(), 'redeclares' => false];
    }

    /**
     * Every declared class, interface and trait, and every user function, by kind.
     *
     * @return array<string,array<int,string>>
     */
    private static function declaredNames()
    {
        $functions = get_defined_functions();
        return [
            'class' => array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()),
            'function' => isset($functions['user']) ? $functions['user'] : [],
        ];
    }

    /**
     * Whether $file declared a class, interface, trait or function since $before was taken.
     *
     * @param string|false                     $file
     * @param array<string,array<int,string>>  $before
     * @return bool
     */
    private static function declaredFrom($file, array $before)
    {
        if (!is_string($file) || ($file = realpath($file)) === false) {
            return false;
        }
        $after = self::declaredNames();
        foreach (array_diff($after['class'], $before['class']) as $name) {
            if (realpath((string)(new \ReflectionClass($name))->getFileName()) === $file) {
                return true;
            }
        }
        foreach (array_diff($after['function'], $before['function']) as $name) {
            if (realpath((string)(new \ReflectionFunction($name))->getFileName()) === $file) {
                return true;
            }
        }
        return false;
    }

    /**
     * The file a registered Composer `ClassLoader` maps a class to, or false.
     *
     * @param string $class
     * @return string|false
     */
    private static function classFile($class)
    {
        foreach (spl_autoload_functions() ?: [] as $autoloader) {
            if (is_array($autoloader) && isset($autoloader[0]) && $autoloader[0] instanceof \Composer\Autoload\ClassLoader) {
                $file = $autoloader[0]->findFile($class);
                if ($file !== false) {
                    return $file;
                }
            }
        }
        return false;
    }

    /**
     * Why `HandlerResolver::make()` cannot build the class, or null.
     *
     * Mirrors make()'s rules (core include/Http/Kernel/HandlerResolver.php:127-136) and
     * argument()'s, in its order (:251-280): on a public type, a declared type with a member that
     * is or extends an identity or credential source is refused, default or not (:255-257); a
     * `DatabaseInterface` type or subtype is refused, default or not (:258-262); a class type the
     * container binds is filled from it (:263-269; on a public type the value is judged too,
     * {@see PUBLIC_REFUSED_BOUND_IDS}); anything else needs a default (:271-279). The container
     * defines no plugin class, so make() never takes the handler itself from it (:109-119).
     *
     * Each of those subtype checks is an `is_a($type, $target, true)` in core, which autoloads the
     * type (:180, :260): what that autoload does in production is a blocker too
     * ({@see typeLoadBlocker()}). `$autoloads` counts them per type, as one request would.
     * What this environment cannot tell about a type (its file throws while loading here, or it
     * needs a class nothing here claims) goes into $notices, one per parameter and type; they
     * matter only when nothing blocks the build, so the caller reports them only then.
     *
     * @param \ReflectionClass     $reflection
     * @param bool                 $public  the route type is one of {@see PUBLIC_TYPES}
     * @param array<string,string> $notices filled with what could not be judged here
     * @return string|null
     */
    private static function constructionBlocker(\ReflectionClass $reflection, $public, array &$notices = [])
    {
        if (!$reflection->isInstantiable()) {
            return 'it is not instantiable (abstract, an interface or trait, or a non-public constructor)';
        }
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return null;
        }
        $autoloads = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            $name = '$'.$parameter->getName();
            if ($public) {
                foreach (self::namedTypes($type) as $named) {
                    if ($named->isBuiltin()) {
                        continue;
                    }
                    $refused = self::isA($named->getName(), self::PUBLIC_REFUSED_TYPES, $autoloads, $blocker, $notice);
                    if ($blocker !== null) {
                        return 'constructor parameter '.$name.' '.$blocker;
                    }
                    if ($notice !== null) {
                        $notices[$name.'|'.strtolower(ltrim($named->getName(), '\\'))] = 'constructor parameter '.$name.' '.$notice;
                    }
                    if ($refused !== null) {
                        return 'constructor parameter '.$name.' asks for '.$refused.', an account identity, role or'
                            .' credential source, which a public route\'s handler may not have (K5.5 rule (c))';
                    }
                }
            }
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $refused = self::isA($type->getName(), [self::DATABASE_INTERFACE], $autoloads, $blocker, $notice);
                if ($blocker !== null) {
                    return 'constructor parameter '.$name.' '.$blocker;
                }
                if ($notice !== null) {
                    $notices[$name.'|'.strtolower(ltrim($type->getName(), '\\'))] = 'constructor parameter '.$name.' '.$notice;
                }
                if ($refused !== null) {
                    return 'constructor parameter '.$name.' asks for '.self::DATABASE_INTERFACE.', which the router'
                        .' always refuses (production does not provide it; use get_module_db() or App::db() with'
                        .' NativeDb inside handle())';
                }
                if (in_array($type->getName(), self::CONTAINER_IDS, true)) {
                    if ($public && in_array($type->getName(), self::PUBLIC_REFUSED_BOUND_IDS, true)) {
                        return 'constructor parameter '.$name.' asks for '.$type->getName().', which MyAdmin\'s container'
                            .' answers with the container itself, an account identity source a public route\'s handler'
                            .' may not have (K5.5 rule (c))';
                    }
                    continue;
                }
            }
            if ($parameter->isDefaultValueAvailable()) {
                continue;
            }
            return 'constructor parameter '.$name.' '.($type === null ? 'is untyped' : 'has type '.self::typeName($type))
                .' and no default, and MyAdmin\'s container does not provide it';
        }
        return null;
    }

    /**
     * Every named member of a declared type (union, intersection and DNF members included), as
     * `HandlerResolver::namedTypes()` walks it.
     *
     * @param \ReflectionType|null $type
     * @return array<int,\ReflectionNamedType>
     */
    private static function namedTypes($type)
    {
        if ($type instanceof \ReflectionNamedType) {
            return [$type];
        }
        $named = [];
        if ($type !== null && method_exists($type, 'getTypes')) {
            foreach ($type->getTypes() as $member) {
                $named = array_merge($named, self::namedTypes($member));
            }
        }
        return $named;
    }

    /**
     * The first of $targets that $name is (case-insensitively) or extends/implements, or null,
     * as core's `is_a($name, $target, true)` answers it.
     *
     * The type is autoloaded once per process ({@see loadClass()}), never by `is_a()` itself: a
     * file that declares another class would be included again for the next target, a fatal
     * here. What core's own autoloads of it would do is {@see typeLoadBlocker()}'s to say: when
     * it returns a reason, $blocker is set and null is returned. A type that cannot load here
     * because it extends or implements one of $targets that this environment lacks (a core
     * class, from a plugin's own CI) is taken for a subtype of it. One that cannot load for any
     * other reason this environment cannot judge (its file throws here, or it needs a class no
     * autoloader here claims) is judged by its name only, and $notice says so
     * ({@see typeLoadNotice()}).
     *
     * @param string             $name
     * @param array<int,string>  $targets
     * @param array<string,int>  $autoloads core's autoloads of each type so far in this make()
     * @param string|null        $blocker   set to why make() cannot get past this check, or null
     * @param string|null        $notice    set to what this environment cannot tell, or null
     * @return string|null
     */
    private static function isA($name, array $targets, array &$autoloads, &$blocker, &$notice = null)
    {
        $blocker = null;
        $notice = null;
        $name = ltrim($name, '\\');
        foreach ($targets as $target) {
            if (strcasecmp($name, $target) === 0) {
                return $target;
            }
        }
        $loaded = self::loadClass($name);
        foreach ($targets as $target) {
            if ($loaded['state'] === 'needs' && strcasecmp($loaded['detail'], $target) === 0) {
                return $target;
            }
        }
        $blocker = self::typeLoadBlocker($name, $loaded, count($targets), $autoloads);
        if ($blocker !== null) {
            return null;
        }
        $notice = self::typeLoadNotice($name, $loaded);
        foreach ($targets as $target) {
            // $name is declared now, so is_a() autoloads nothing ($target is never autoloaded)
            if ($loaded['state'] === 'loaded' && is_a($name, $target, true)) {
                return $target;
            }
        }
        return null;
    }

    /**
     * Why core's `is_a($type, $target, true)` checks, $checks of them more for this type in one
     * `make()`, would end the request rather than answer, or null.
     *
     * Each check autoloads the type while it is not declared, by Composer's `include`:
     *  - a file that does not compile throws its `ParseError` out of make() (a 500);
     *  - a parent, interface or trait missing from a namespace an autoloader here claims throws
     *    its `Error` the same way (one this environment merely lacks is not judged);
     *  - a file that does not declare the type but declares something else is included again by
     *    the second check, a "Cannot declare" fatal: on a public type every class-typed parameter
     *    is checked against each identity and credential source, so one is enough; elsewhere it
     *    takes two parameters of that type.
     *
     * @param string                                         $name
     * @param array{state:string,detail:string,redeclares:bool} $loaded
     * @param int                                            $checks
     * @param array<string,int>                              $autoloads
     * @return string|null
     */
    private static function typeLoadBlocker($name, array $loaded, $checks, array &$autoloads)
    {
        $why = ', which the router autoloads to check it (is_a(), HandlerResolver.php:180, :260)';
        if ($loaded['state'] === 'broken') {
            return 'has type '.$name.', whose file does not compile ('.$loaded['detail'].')'.$why;
        }
        if ($loaded['state'] === 'needs' && self::locateClass($loaded['detail']) === 'missing') {
            return 'has type '.$name.', which cannot be loaded: it needs "'.$loaded['detail'].'", which is missing'
                .' from a namespace a Composer autoloader here claims'.$why;
        }
        if ($loaded['state'] === 'undeclared' && $loaded['redeclares']) {
            $key = strtolower($name);
            $autoloads[$key] = (isset($autoloads[$key]) ? $autoloads[$key] : 0) + $checks;
            if ($autoloads[$key] >= 2) {
                return 'has type '.$name.', which the file a Composer autoloader here maps it to does not declare,'
                    .' though it declares something else; the router autoloads the type once per check (is_a(),'
                    .' HandlerResolver.php:180, :260), so it includes that file a second time, a PHP fatal'
                    .' ("Cannot declare")';
            }
        }
        return null;
    }

    /**
     * What this environment cannot tell about a parameter type that does not load here, or null.
     *
     * Core autoloads the type for its checks (`is_a()`, HandlerResolver.php:180, :260), so what
     * the load throws there ends the request with a 500. Here it may be the environment, as for
     * the handler class itself ({@see checkHandlerClass()}): a file that throws anything but a
     * `ParseError` or a class-not-found while loading, or a parent, interface or trait that no
     * autoloader here claims (a MyAdmin core class seen from a plugin's own CI). A NOTICE, and the
     * type is judged by its name only. A missing class a claimed namespace has no file for is
     * {@see typeLoadBlocker()}'s, a failure.
     *
     * @param string                                            $name
     * @param array{state:string,detail:string,redeclares:bool} $loaded
     * @return string|null
     */
    private static function typeLoadNotice($name, array $loaded)
    {
        $why = '; the router autoloads the type to check it (is_a(), HandlerResolver.php:180, :260), so it is'
            .' judged here by its name only';
        if ($loaded['state'] === 'error') {
            return 'has type '.$name.', whose file throws while loading here ('.$loaded['detail'].'), which would'
                .' end a request with a 500 wherever it throws'.$why;
        }
        if ($loaded['state'] === 'needs') {
            return 'has type '.$name.', which cannot be loaded here: it needs "'.$loaded['detail'].'", which this'
                .' environment does not have (a MyAdmin core class seen from a plugin\'s own CI, say)'.$why
                .', and whether it loads is left to an environment that has it';
        }
        return null;
    }

    /**
     * A type's name as PHP writes it (`ReflectionType::__toString()` is not on every 7.x).
     *
     * @param \ReflectionType $type
     * @return string
     */
    private static function typeName(\ReflectionType $type)
    {
        if ($type instanceof \ReflectionNamedType) {
            return ($type->allowsNull() && $type->getName() !== 'mixed' && $type->getName() !== 'null' ? '?' : '').$type->getName();
        }
        return (string)$type;
    }

    /**
     * Where a class is, without loading it: `found`, `missing` or `unknown`.
     *
     * `found` when it is already declared under exactly this spelling, or a registered Composer
     * `ClassLoader` has a file for it; `missing` when one of them claims its namespace (a PSR-4
     * or PSR-0 prefix, never a fallback directory) and still has no file; `miscased` the same,
     * for a name declared here in another case (PHP matches declared names case-insensitively,
     * so only an earlier load in this process makes it resolve; a production request that has
     * not loaded it finds no file); `aliased` for a name declared here only as a `class_alias()`
     * of another class, with no file of its own (whether a production request has the alias
     * depends on where it is declared: a Composer "files" autoload declares it on every request,
     * the target's own file only once the target has loaded); `unknown` otherwise. A declared name in another case is
     * judged by the file lookup alone, so the verdict does not depend on what loaded first.
     *
     * @param string $class without a leading backslash
     * @return string
     */
    private static function locateClass($class)
    {
        $miscased = false;
        $alias = false;
        if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
            // declared names match case-insensitively, Composer's file lookup does not: a request that
            // has not declared the class already finds it only under the spelling its file has
            $declared = (new \ReflectionClass($class))->getName();
            if ($declared === $class) {
                return 'found';
            }
            // the same name in another case, or a class_alias() (which reflects as its target)
            if (strcasecmp($declared, $class) === 0) {
                $miscased = true;
            } else {
                $alias = true;
            }
        }
        $claimed = false;
        foreach (spl_autoload_functions() ?: [] as $autoloader) {
            if (!is_array($autoloader) || !isset($autoloader[0]) || !$autoloader[0] instanceof \Composer\Autoload\ClassLoader) {
                continue;
            }
            $composer = $autoloader[0];
            if ($composer->findFile($class) !== false) {
                return 'found';
            }
            foreach (array_merge(array_keys($composer->getPrefixesPsr4()), array_keys($composer->getPrefixes())) as $prefix) {
                if ($prefix !== '' && strpos($class, (string)$prefix) === 0) {
                    $claimed = true;
                }
            }
        }
        if ($alias) {
            return 'aliased';
        }
        if (!$claimed) {
            return 'unknown';
        }
        return $miscased ? 'miscased' : 'missing';
    }
}
