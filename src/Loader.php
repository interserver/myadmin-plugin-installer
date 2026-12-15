<?php

namespace MyAdmin\Plugins;

/**
 * Class Loader
 *
 * Here are some of the regexes ive used to change code to using this class:
 *  ('[^']*') *=> *('[^']*'),
 *  $loader->add_requirement(\1, \2);
 *
 * @package MyAdmin
 */
class Loader
{
    protected $requirements;
    protected $routes;
    protected $admin_routes;
    protected $public_routes;

    /**
     * Loader constructor.
     */
    public function __construct()
    {
        $this->requirements = [];
        $this->routes = [];
        $this->admin_routes = [];
        $this->public_routes = [];
    }

    /**
     * gets the page routes
     *
     * @return array of routes
     */
    public function get_routes()
    {
        $routes = $this->routes;
        uksort($routes, function ($a, $b) {
            if (strlen($a) == strlen($b)) {
                if ($a == $b) {
                    return 0;
                }
                return ($a > $b) ? -1 : 1;
            } else {
                return (strlen($a) > strlen($b)) ? -1 : 1;
            }
        });
        //myadmin_log('route', 'debug', json_encode($routes), __LINE__, __FILE__);
        return $routes;
    }

    /**
     * returns the value of a setting
     *
     * @param string $setting
     * @return mixed the value of the setting
     */
    public function get_setting($setting)
    {
        return constant($setting);
    }

    /**
     * adds a requirement into the loader and registers it as a page with the router
     *
     * Stores the route as the three-element tuple `[$type, $function, $methods]` under `$path`.
     * This method keeps its five parameters on purpose: `Testing\Contract\TierB11RecordingLoader`
     * (and any other subclass) overrides it with exactly these five, so a sixth parameter here
     * would be a "Declaration ... must be compatible" fatal in every subclass. Route options
     * (the optional 4th tuple element) are added only through {@see add_handler()}. A sixth
     * argument is refused rather than dropped, see {@see refuseExtraArguments()}.
     *
     * @param string $type route type  client,admin,public,public_file,client_ajax,public_ajax,admin_ajax
     * @param string $function php function name or class.class_name
     * @param string $source php source file
     * @param string $base base path
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     * @throws \ArgumentCountError when called with more than five arguments
     */
    public function add_route_requirement($type, $function, $source = '', $path = false, $methods = false)
    {
        if (\func_num_args() > 5) {
            self::refuseExtraArguments(__FUNCTION__, 5, \func_num_args());
        }
        if ($path === false) {
            $path = '/'.$function;
        }
        if ($methods === false) {
            $methods = ['GET', 'POST'];
        }
        $this->routes[$path] = [$type, $function, $methods];
        if ($source != '') {
            $this->add_requirement($function, $source);
        }
    }

    /**
     * Registers a route served by a native handler class, with optional route options.
     *
     * A thin wrapper over {@see add_route_requirement()}: the route is stored with the class
     * name as its handler and no source file (`''`, so no requirement is registered; the class
     * is autoloaded). Like {@see add_page_requirement()} and {@see add_ajax_page_requirement()},
     * a `client` or `client_ajax` route is also registered at its `'/admin'.$path` twin, so the
     * same page, or a relative `ajax/x` call from an `/admin/...` page, resolves in the admin
     * panel too; both twins get the same options.
     *
     * `$options` is stored as the route tuple's 4th element, `[$type, $class, $methods, $options]`,
     * which `get_routes()` returns as is (consumers that read only `[0..2]` are unaffected).
     * MyAdmin's router reads it: `middleware` (per-route PSR-15 middleware, e.g.
     * `['middleware' => [RequireAcl::class => 'system_config']]`), `fallback` (a repointed
     * route's old legacy handler, used while native handlers are switched off), `legacy` (the
     * page function the route stands for) and `public`. The Loader stores them and does not
     * judge them; MyAdmin's route-table tests do.
     *
     * For the page types `client` and `admin`, when `$options` has no `legacy` key it is derived
     * from the path's last segment (page routes are single-segment: `/thing` and `/admin/thing`
     * both give `thing`), and only when that segment is a plain PHP identifier.
     *
     * `$class` must be a namespaced class name (a leading `\` is allowed), as MyAdmin's
     * `HandlerResolver::make()` requires: a function name or an un-namespaced class would be
     * stored as a legacy tuple, which MyAdmin serves on some paths without reading its options
     * (so a `middleware` gate would be skipped). A legacy function route goes through
     * {@see add_route_requirement()} and carries no options.
     *
     * The options are written after {@see add_route_requirement()} returns, and only onto the
     * tuple that call stored (one keyed by the path, holding this type and class). When the call
     * stored nothing there (a subclass whose override does not store), nothing is written, so no
     * malformed options-only entry is left and nothing is served from that path by this call.
     * When the path holds some other tuple instead (an override that stored something else, or
     * stored nothing over an earlier registration), the call throws rather than leave that tuple
     * served without the options. Nothing is written when `$options` is empty, so such a route
     * keeps the plain three-element tuple.
     *
     * @param string               $type    route type, as for add_route_requirement()
     * @param string               $path    route path, starting with "/"
     * @param string               $class   handler class name, e.g. `\MyAdmin\Api\Ping::class`
     * @param array<int,string>    $methods request methods, e.g. ['GET'] or ['GET', 'POST']
     * @param array<string,mixed>  $options route options, stored as the tuple's 4th element
     * @return void
     * @throws \ArgumentCountError when called with more than five arguments
     * @throws \InvalidArgumentException when $class is not a namespaced class name
     * @throws \LogicException when non-empty $options cannot be stored on the tuple this call registered
     */
    public function add_handler(string $type, string $path, string $class, array $methods, array $options = [])
    {
        if (\func_num_args() > 5) {
            self::refuseExtraArguments(__FUNCTION__, 5, \func_num_args());
        }
        // at least one namespace separator (the `+`), as HandlerResolver::make() requires after
        // trimming leading backslashes, and every segment an identifier, as B-11's CLASS_NAME
        if (preg_match(
            '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)+\z/',
            ltrim($class, '\\')
        ) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                '%s::add_handler(): "%s" is not a namespaced class name; add_handler() registers native handler classes only'
                    .' (a legacy function route goes through add_route_requirement() and carries no options)',
                static::class,
                $class
            ));
        }
        if (($type === 'client' || $type === 'admin') && !array_key_exists('legacy', $options)) {
            $segment = substr((string)strrchr($path, '/'), 1);
            if (preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $segment) === 1) {
                $options['legacy'] = $segment;
            }
        }
        $paths = [$path];
        if ($type === 'client' || $type === 'client_ajax') {
            $paths[] = '/admin'.$path;
        }
        foreach ($paths as $routePath) {
            $this->add_route_requirement($type, $class, '', $routePath, $methods);
            if ($options === [] || !isset($this->routes[$routePath])) {
                // nothing to store, or this call stored nothing here (so nothing is served from it)
                continue;
            }
            if (!is_array($this->routes[$routePath])
                || ($this->routes[$routePath][0] ?? null) !== $type
                || ($this->routes[$routePath][1] ?? null) !== $class
            ) {
                throw new \LogicException(sprintf(
                    '%s::add_handler(): %s does not hold the tuple this call registered, so its options would be dropped',
                    static::class,
                    $routePath
                ));
            }
            $this->routes[$routePath][3] = $options;
        }
    }

    /**
     * adds a requirement into the loader and registers it as a page with the router
     *
     * @param string $function php function name or class.class_name
     * @param string $source php source file
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_page_requirement($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        $this->add_route_requirement('client', $function, $source, '/'.$function, $methods);
        $this->add_route_requirement('client', $function, $source, '/admin/'.$function, $methods);
    }

    /**
     * adds a requirement into the loader and registers it as a page with the router
     *
     * @param string $function php function name or class.class_name
     * @param string $source php source file
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_root_page_requirement($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        $this->add_route_requirement('client', $function, $source, '/'.$function, $methods);
    }

    /**
     * adds a requirement into the loader and registers it as a page with the router
     *
     * @param string $function php function name or class.class_name
     * @param string $path source file path
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_public_requirement($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        $this->add_route_requirement('public', $function, $source, '/'.$function, $methods);
    }

    /**
     * adds a requirement into the loader and registers it as a public file with the router
     *
     * Registers at /<function> with route type public_file.
     *
     * FIXED: this used to pass SIX arguments to add_route_requirement(), which takes five.
     * The extra '' shifted everything along, so $path received '' and $methods received the
     * string '/'.$function. Every call therefore registered under the EMPTY-STRING route key
     * — colliding with each other — and put a string where the router expects an array of
     * HTTP methods. PHP does not error on surplus arguments to a userland function, so this
     * failed silently. No caller exists today, which is why it went unnoticed.
     *
     * @param string $function php function name or class.class_name
     * @param string $source source file path
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_public_file($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        $this->add_route_requirement('public_file', $function, $source, '/'.$function, $methods);
    }

    /**
     * adds a requirement into the loader and registers it as a page with the router
     *
     * @param string $function php function name or class.class_name
     * @param string $source php source file
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_ajax_page_requirement($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        $this->add_route_requirement('client_ajax', $function, $source, '/ajax/'.$function, $methods);
        $this->add_route_requirement('client_ajax', $function, $source, '/admin/ajax/'.$function, $methods);
    }

    /**
     * adds a requirement into the loader and registers it as a page with the router
     *
     * @param string $function php function name or class.class_name
     * @param string $source php source file
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_api_page_requirement($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        $this->add_route_requirement('client_api', $function, $source, '/apiv2/'.$function, $methods);
        $this->add_route_requirement('client_api', $function, $source, '/admin/apiv2/'.$function, $methods);
    }

    /**
     * adds a requirement into the loader and registers it as an admin API page
     *
     * Registers at /admin/apiv2/<function> with route type admin_api, mirroring
     * add_api_page_requirement()'s /apiv2/ convention.
     *
     * @param string $function php function name or class.class_name
     * @param string $source php source file
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_admin_api_page_requirement($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        $this->add_route_requirement('admin_api', $function, $source, '/admin/apiv2/'.$function, $methods);
    }

    /**
     * @deprecated Misspelled ("apmin"), and it registered under /admin/ajax/ rather than
     *             /admin/apiv2/ — which collided with add_ajax_page_requirement(), silently
     *             overwriting that route's client_ajax registration with an admin_api one.
     *             Use add_admin_api_page_requirement() instead.
     *
     * Retained as a forwarder so any out-of-tree caller keeps working; it now registers the
     * correct /admin/apiv2/ path. No caller exists in this repo or in vendor/detain/.
     *
     * @param string $function php function name or class.class_name
     * @param string $source php source file
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_apmin_api_page_requirement($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        $this->add_admin_api_page_requirement($function, $source, $methods);
    }

    /**
     * adds a requirement into the loader and registers it as a page with the router
     *
     * @param string $function php function name or class.class_name
     * @param string $source php source file
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_admin_page_requirement($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        $this->add_route_requirement('admin', $function, $source, '/admin/'.$function, $methods);
    }

    /**
     * adds a requirement into the loader
     *
     * @param string $function php function name or class.class_name
     * @param string $source php source file
     * @param mixed $methods request methods, string or array including get post put head patch etc..
     */
    public function add_requirement($function, $source, $methods = false)
    {
        if (\func_num_args() > 3) {
            self::refuseExtraArguments(__FUNCTION__, 3, \func_num_args());
        }
        if ($source != '') {
            $this->requirements[$function] = $source;
        }
    }

    /**
     * gets an array of requirements for loading
     *
     * @return array the array of requirements
     */
    public function get_requirements()
    {
        return $this->requirements;
    }

    /**
     * Refuses a call that passes more arguments than the method declares.
     *
     * PHP silently ignores surplus arguments to a userland function, so without this a route
     * option passed as an extra argument (say a sixth `['middleware' => ...]` to
     * add_route_requirement(), or a fourth to add_admin_page_requirement()) would be dropped
     * and the route served without it. Every `add_*` method calls this first, behind its own
     * `\func_num_args() > N` test so a well-formed call (every call on every request) pays no
     * method call (fully qualified, so it compiles to the single ZEND_FUNC_NUM_ARGS opcode rather
     * than a namespaced function lookup plus an internal call). It is a count check and not a
     * sixth parameter, so subclasses overriding add_route_requirement() with its five parameters
     * keep compiling; an override that wants the same guarantee calls this itself, behind the
     * same test (TierB11RecordingLoader does).
     *
     * `get_routes()`, `get_requirements()` and `get_setting()` do not use it: MyAdmin calls
     * `get_routes($adminRoutes)` with an argument the Loader ignores.
     *
     * @param string $method   the method name, for the message
     * @param int    $declared how many parameters the method declares
     * @param int    $given    func_num_args() of the call
     * @return void
     * @throws \ArgumentCountError when $given exceeds $declared
     */
    protected static function refuseExtraArguments($method, $declared, $given)
    {
        if ($given > $declared) {
            throw new \ArgumentCountError(sprintf(
                '%s::%s() takes at most %d arguments, %d given; the Loader refuses extra arguments rather than'
                    .' drop them (route options go through add_handler()\'s $options)',
                static::class,
                $method,
                $declared,
                $given
            ));
        }
    }
}
