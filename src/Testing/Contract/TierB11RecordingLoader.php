<?php
/**
 * @author Joe Huss <detain@interserver.net>
 * @copyright 2026
 * @package MyAdmin
 * @category Testing
 */

namespace MyAdmin\Plugins\Testing\Contract;

use MyAdmin\Plugins\Loader;

/**
 * A real {@see Loader} that also keeps every route registration in call order.
 *
 * ---------------------------------------------------------------------------------
 * WHY THIS EXISTS RATHER THAN READING `get_routes()`
 * ---------------------------------------------------------------------------------
 * `Loader::add_route_requirement()` stores routes as `$this->routes[$path] = ...`. A second
 * registration of the same path therefore **silently overwrites the first** — no warning, no
 * error, and nothing left in `get_routes()` to show it ever happened. That is not
 * hypothetical: `Loader::add_apmin_api_page_requirement()`'s own docblock records exactly
 * this bug, where an admin_api registration quietly replaced a client_ajax one.
 *
 * Reading `get_routes()` after the fact can therefore never detect a duplicate path, which
 * is one of the three things Tier-B-11 exists to detect. This subclass records each call as
 * it happens, so collisions survive in the log.
 *
 * ---------------------------------------------------------------------------------
 * WHY A PROBE LOADER RATHER THAN REIMPLEMENTING THE PATH RULES
 * ---------------------------------------------------------------------------------
 * `add_route_requirement()` applies two defaults of its own: `$path === false` becomes
 * `'/'.$function`, and `$methods === false` becomes `['GET', 'POST']`. Copying those two
 * lines into the override would be a model of the Loader that could drift from it silently.
 * Instead each call is replayed onto a *throwaway* `Loader`, whose `get_routes()` then holds
 * exactly one entry: the production-normalised path, type, handler and methods. The
 * normalisation is therefore always the real one.
 *
 * ---------------------------------------------------------------------------------
 * ROUTE OPTIONS AND THE FIVE-PARAMETER OVERRIDE (core plan_psr.md K8)
 * ---------------------------------------------------------------------------------
 * The override below keeps `add_route_requirement()`'s five parameters: a sixth would be a
 * "Declaration ... must be compatible" fatal the moment the parent gained or lost one. A
 * surplus argument is refused here exactly as the parent refuses it
 * ({@see Loader::refuseExtraArguments()}): PHP would otherwise drop it at this override
 * before the parent's own check could see it.
 *
 * Route options (the tuple's 4th element) are written by {@see Loader::add_handler()} after
 * `add_route_requirement()` returns, so the registrations it records do not carry them yet.
 * {@see add_handler()} therefore lets the parent do all the work and then copies each stored
 * tuple's 4th element onto the registrations that call produced: the options recorded are the
 * ones the real Loader stored, never a model of them. Every registration has an `options` key,
 * null when the stored tuple has no 4th element.
 *
 * Every registration also keeps the `source` argument it was made with (`''` from
 * `add_handler()`), so B-11 can tell a native handler registered with a source file, which the
 * Loader turns into a requirement named after the class, from one registered without.
 */
class TierB11RecordingLoader extends Loader
{
    /**
     * Every registration in call order, including ones a later call overwrote.
     *
     * @var array<int,array<string,mixed>>
     */
    private $registrations = [];

    /**
     * Label attached to registrations made by the next call — the source line in
     * source-scan mode, null when the plugin's handler was executed directly.
     *
     * @var int|null
     */
    private $currentLine = null;

    /**
     * Records, then delegates.
     *
     * @param string       $type
     * @param string|array $function
     * @param string       $source
     * @param string|false $path
     * @param mixed        $methods
     * @return void
     */
    public function add_route_requirement($type, $function, $source = '', $path = false, $methods = false)
    {
        if (\func_num_args() > 5) {
            self::refuseExtraArguments(__FUNCTION__, 5, \func_num_args());
        }
        // `$path === false` makes the parent build `'/'.$function`. When `$function` is a
        // `[class, 'METHOD']` array that is an array-to-string conversion, which under
        // `failOnWarning` would turn a *detected* defect into a suite error. Record the
        // malformed registration and do not let the parent evaluate it.
        if ($path === false && !is_string($function)) {
            $this->registrations[] = [
                'path' => null,
                'type' => $type,
                'function' => $function,
                'methods' => $methods,
                'options' => null,
                'source' => $source,
                'line' => $this->currentLine,
            ];
            return;
        }
        $probe = new Loader();
        $probe->add_route_requirement($type, $function, $source, $path, $methods);
        foreach ($probe->get_routes() as $probePath => $route) {
            $this->registrations[] = [
                'path' => $probePath,
                'type' => $route[0],
                'function' => $route[1],
                'methods' => $route[2],
                'options' => null,
                'source' => $source,
                'line' => $this->currentLine,
            ];
        }
        parent::add_route_requirement($type, $function, $source, $path, $methods);
    }

    /**
     * Delegates to the real {@see Loader::add_handler()}, then records the options it stored.
     *
     * @param string              $type
     * @param string              $path
     * @param string              $class
     * @param array<int,string>   $methods
     * @param array<string,mixed> $options
     * @return void
     */
    public function add_handler(string $type, string $path, string $class, array $methods, array $options = [])
    {
        if (\func_num_args() > 5) {
            self::refuseExtraArguments(__FUNCTION__, 5, \func_num_args());
        }
        $first = count($this->registrations);
        parent::add_handler($type, $path, $class, $methods, $options);
        for ($i = $first, $count = count($this->registrations); $i < $count; $i++) {
            $stored = is_string($this->registrations[$i]['path']) && isset($this->routes[$this->registrations[$i]['path']])
                ? $this->routes[$this->registrations[$i]['path']]
                : null;
            $this->registrations[$i]['options'] = is_array($stored) && array_key_exists(3, $stored) ? $stored[3] : null;
        }
    }

    /**
     * Labels every registration made while running $callback with a source line.
     *
     * @param int|null $line
     * @return void
     */
    public function setCurrentLine($line)
    {
        $this->currentLine = $line === null ? null : (int)$line;
    }

    /**
     * Every route registration observed, in call order.
     *
     * @return array<int,array<string,mixed>>
     */
    public function registrations()
    {
        return $this->registrations;
    }
}
