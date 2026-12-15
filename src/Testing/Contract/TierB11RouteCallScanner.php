<?php
/**
 * @author Joe Huss <detain@interserver.net>
 * @copyright 2026
 * @package MyAdmin
 * @category Testing
 */

namespace MyAdmin\Plugins\Testing\Contract;

use MyAdmin\Plugins\Loader;
use ReflectionClass;
use ReflectionMethod;

/**
 * Token scan that recovers a plugin's route registrations from its source.
 *
 * ---------------------------------------------------------------------------------
 * WHY SOURCE SCANNING AND NOT EXECUTION
 * ---------------------------------------------------------------------------------
 * Route registration in this fleet happens inside a hook handler:
 *
 * ```php
 * public static function getRequirements(GenericEvent $event)
 * {
 *     $loader = $event->getSubject();
 *     $loader->add_page_requirement('abuse', '/../vendor/detain/myadmin-abuse-plugin/src/abuse.php');
 * }
 * ```
 *
 * The handler is **typed** on `Symfony\Component\EventDispatcher\GenericEvent`, and
 * `symfony/event-dispatcher` is not a dependency of this installer package — it is a
 * dependency of each *plugin*. Executing the handler from here would therefore require
 * either declaring a class in Symfony's namespace (a D2 violation: a test double shadowing
 * a real production class) or being silently unrunnable in this repo's own suite. Both were
 * rejected, so the call sites are recovered from tokens instead and then **replayed against
 * a real {@see Loader}** ({@see TierB11RecordingLoader}) so that path composition and
 * defaulting are the production ones rather than a model of them.
 *
 * `token_get_all()` rather than a regex, matching {@see \MyAdmin\Plugins\Testing\ConstantStub}:
 * commented-out call sites arrive as a single `T_COMMENT` and are skipped for free, and
 * argument boundaries are recovered by bracket depth rather than guessed.
 *
 * ## Known limits
 *
 * - Only the plugin class's own file is scanned. A plugin registering routes from a helper
 *   class is invisible here (false negative). No fleet plugin does this today.
 * - Arguments that are not literals — variables, constants, concatenations involving either,
 *   function calls — cannot be evaluated. Such a call is reported with `resolved => false`
 *   so the caller can count it rather than silently pass it.
 *
 * ## `Name::class` and keyed arrays (core plan_psr.md K8)
 *
 * A native handler is registered by class name, `$loader->add_handler('client', '/thing',
 * Thing::class, ['GET'], ['legacy' => 'thing'])`, so two more forms count as literals:
 *
 * - `Name::class` evaluates to the class name PHP compiles it to: a fully qualified name loses
 *   its leading `\`, `namespace\Name` takes the current namespace, a name whose first segment
 *   is a class import made by a `use` statement earlier in the file takes the import, and any
 *   other name is prefixed with the current namespace. `self::class`, `static::class`,
 *   `parent::class` and `$x::class` depend on where they are evaluated and stay non-literal.
 *   Both tokenizers are handled: PHP 8's `T_NAME_*` tokens and PHP 7.4's
 *   `T_STRING`/`T_NS_SEPARATOR` runs.
 * - an array literal may have `key => value` elements (int or string keys), which the route
 *   options array always has.
 *
 * Each call also reports `spread`: how many of its `argCount` arguments are unpacked with
 * `...`, each of which passes any number of arguments, none included.
 */
class TierB11RouteCallScanner
{
    /**
     * Public `add_*` methods of {@see Loader} that do **not** register a route.
     *
     * Everything else matching `add_*` funnels through `add_route_requirement()`, so the
     * helper list is derived from the class rather than hardcoded: a new helper added to
     * `Loader` is picked up without editing this file.
     *
     * @var array<int,string>
     */
    const NON_ROUTE_HELPERS = ['add_requirement'];

    /**
     * Token id of the synthetic token standing for a resolved `Name::class` expression:
     * `[CLASS_NAME_TOKEN, source text, line, class name]`. A string, so it can never equal a
     * real token id.
     *
     * @var string
     */
    const CLASS_NAME_TOKEN = 'B11_CLASS_NAME';

    /**
     * Per-file scan cache, keyed by "path@mtime".
     *
     * @var array<string,array<int,array<string,mixed>>>
     */
    private static $scanCache = [];

    /**
     * The `Loader` methods that register a route, with their arities.
     *
     * @return array<string,array<string,mixed>> keyed by lowercased method name
     */
    public static function routeHelpers()
    {
        $helpers = [];
        $reflection = new ReflectionClass(Loader::class);
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if (strpos($name, 'add_') !== 0) {
                continue;
            }
            if (in_array($name, self::NON_ROUTE_HELPERS, true)) {
                continue;
            }
            $helpers[strtolower($name)] = [
                'name' => $name,
                'required' => $method->getNumberOfRequiredParameters(),
                'total' => $method->getNumberOfParameters(),
            ];
        }
        return $helpers;
    }

    /**
     * @param string $file absolute path to a PHP file
     * @return array<int,array<string,mixed>>
     */
    public static function scanFile($file)
    {
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }
        $key = $file.'@'.(string)filemtime($file);
        if (isset(self::$scanCache[$key])) {
            return self::$scanCache[$key];
        }
        $calls = self::scanSource((string)file_get_contents($file));
        self::$scanCache[$key] = $calls;
        return $calls;
    }

    /**
     * Recovers every `$something->add_*_requirement(...)` call in a source string.
     *
     * Each entry is `helper` (the real method name), `line`, `argCount`, `resolved`
     * (whether every argument evaluated to a literal) and `args` (the evaluated values,
     * empty when `resolved` is false).
     *
     * @param string $source PHP source including the opening tag
     * @return array<int,array<string,mixed>>
     */
    public static function scanSource($source)
    {
        $helpers = self::routeHelpers();
        $tokens = self::resolveClassNames(self::significant(token_get_all($source)));
        $calls = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_STRING) {
                continue;
            }
            if (!isset($helpers[strtolower($token[1])])) {
                continue;
            }
            if (!self::precededByObjectOperator($tokens, $i)) {
                continue;
            }
            if (!isset($tokens[$i + 1]) || $tokens[$i + 1] !== '(') {
                continue;
            }
            $close = self::matchingBracket($tokens, $i + 1);
            if ($close === null) {
                continue;
            }
            $slices = self::splitArguments(array_slice($tokens, $i + 2, $close - $i - 2));
            $values = [];
            $resolved = true;
            foreach ($slices as $slice) {
                $evaluated = self::evaluate($slice);
                if ($evaluated === null) {
                    $resolved = false;
                    break;
                }
                $values[] = $evaluated['value'];
            }
            $spread = 0;
            foreach ($slices as $slice) {
                if (isset($slice[0]) && is_array($slice[0]) && $slice[0][0] === T_ELLIPSIS) {
                    $spread++;
                }
            }
            $calls[] = [
                'helper' => $helpers[strtolower($token[1])]['name'],
                'line' => $token[2],
                'argCount' => count($slices),
                'spread' => $spread,
                'resolved' => $resolved,
                'args' => $resolved ? $values : [],
            ];
            $i = $close;
        }
        return $calls;
    }

    /**
     * Drops whitespace and comments, keeping the `[id, text, line]` shape of the rest.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array<int,array{0:int,1:string,2:int}|string>
     */
    private static function significant(array $tokens)
    {
        $kept = [];
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $kept[] = $token;
        }
        return $kept;
    }

    /**
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @param int                                           $index
     * @return bool
     */
    private static function precededByObjectOperator(array $tokens, $index)
    {
        if ($index === 0) {
            return false;
        }
        $previous = $tokens[$index - 1];
        if (!is_array($previous)) {
            return false;
        }
        if ($previous[0] === T_OBJECT_OPERATOR) {
            return true;
        }
        // PHP 8.0's `?->`. Resolved at runtime because 7.4 has no such constant.
        return defined('T_NULLSAFE_OBJECT_OPERATOR') && $previous[0] === constant('T_NULLSAFE_OBJECT_OPERATOR');
    }

    /**
     * Index of the bracket closing the one at $open, or null when unbalanced.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @param int                                           $open
     * @return int|null
     */
    private static function matchingBracket(array $tokens, $open)
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $open; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '(' || $token === '[' || $token === '{') {
                $depth++;
            } elseif ($token === ')' || $token === ']' || $token === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            } elseif (is_array($token) && self::opensCurly($token)) {
                $depth++;
            }
        }
        return null;
    }

    /**
     * `${`, `{$` and `#[` all open a brace that must be counted.
     *
     * @param array{0:int,1:string,2:int} $token
     * @return bool
     */
    private static function opensCurly(array $token)
    {
        $openers = [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
        if (defined('T_ATTRIBUTE')) {
            $openers[] = constant('T_ATTRIBUTE');
        }
        return in_array($token[0], $openers, true);
    }

    /**
     * Splits an argument-list token slice on top-level commas; a trailing comma adds nothing.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $slice
     * @return array<int,array<int,array{0:int,1:string,2:int}|string>>
     */
    private static function splitArguments(array $slice)
    {
        if ($slice === []) {
            return [];
        }
        $arguments = [];
        $current = [];
        $depth = 0;
        foreach ($slice as $token) {
            if ($token === '(' || $token === '[' || $token === '{') {
                $depth++;
            } elseif ($token === ')' || $token === ']' || $token === '}') {
                $depth--;
            } elseif (is_array($token) && self::opensCurly($token)) {
                $depth++;
            }
            if ($token === ',' && $depth === 0) {
                $arguments[] = $current;
                $current = [];
                continue;
            }
            $current[] = $token;
        }
        // A trailing top-level comma (`f($a, $b,)`, legal since PHP 7.3, and in an array
        // literal) ends the list; it is not one more, empty, argument. ($slice is not empty
        // here, so a list without one always ends in a non-empty $current.)
        if ($current !== []) {
            $arguments[] = $current;
        }
        return $arguments;
    }

    /**
     * Evaluates a token slice to a PHP value, or null when it is not a literal.
     *
     * Handles: single- and double-quoted strings without interpolation, `.` concatenation
     * of those, list-style array literals of the same, integers, floats, and the bare words
     * `true`/`false`/`null`. Everything else — variables, constants, calls — is a miss.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $slice
     * @return array{value:mixed}|null
     */
    private static function evaluate(array $slice)
    {
        if ($slice === []) {
            return null;
        }
        // Array literal: `[ ... ]` or `array( ... )`.
        $first = $slice[0];
        if ($first === '[' || (is_array($first) && $first[0] === T_ARRAY)) {
            $open = $first === '[' ? 0 : 1;
            if (!isset($slice[$open]) || ($slice[$open] !== '[' && $slice[$open] !== '(')) {
                return null;
            }
            $close = self::matchingBracket($slice, $open);
            if ($close === null || $close !== count($slice) - 1) {
                return null;
            }
            $values = [];
            foreach (self::splitArguments(array_slice($slice, $open + 1, $close - $open - 1)) as $element) {
                if ($element === []) {
                    continue;
                }
                $arrow = self::topLevelDoubleArrow($element);
                if ($arrow !== null) {
                    $key = self::evaluate(array_slice($element, 0, $arrow));
                    $value = self::evaluate(array_slice($element, $arrow + 1));
                    if ($key === null || $value === null || !(is_int($key['value']) || is_string($key['value']))) {
                        return null;
                    }
                    $values[$key['value']] = $value['value'];
                    continue;
                }
                $evaluated = self::evaluate($element);
                if ($evaluated === null) {
                    return null;
                }
                $values[] = $evaluated['value'];
            }
            return ['value' => $values];
        }
        // Concatenation chain of scalars.
        $parts = [];
        $expectOperand = true;
        foreach ($slice as $token) {
            if ($expectOperand) {
                $scalar = self::scalar($token);
                if ($scalar === null) {
                    return null;
                }
                $parts[] = $scalar['value'];
                $expectOperand = false;
                continue;
            }
            if ($token !== '.') {
                return null;
            }
            $expectOperand = true;
        }
        if ($expectOperand) {
            return null;
        }
        if (count($parts) === 1) {
            return ['value' => $parts[0]];
        }
        $joined = '';
        foreach ($parts as $part) {
            if (!is_scalar($part)) {
                return null;
            }
            $joined .= (string)$part;
        }
        return ['value' => $joined];
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     * @return array{value:mixed}|null
     */
    private static function scalar($token)
    {
        if (!is_array($token)) {
            return null;
        }
        if ($token[0] === self::CLASS_NAME_TOKEN) {
            return ['value' => $token[3]];
        }
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            return ['value' => self::unquote($token[1])];
        }
        if ($token[0] === T_LNUMBER) {
            return ['value' => (int)$token[1]];
        }
        if ($token[0] === T_DNUMBER) {
            return ['value' => (float)$token[1]];
        }
        if ($token[0] === T_STRING) {
            $word = strtolower($token[1]);
            if ($word === 'true') {
                return ['value' => true];
            }
            if ($word === 'false') {
                return ['value' => false];
            }
            if ($word === 'null') {
                return ['value' => null];
            }
        }
        return null;
    }

    /**
     * Index of the `=>` separating an array element's key from its value, or null.
     *
     * @param array<int,array{0:int|string,1:string,2:int}|string> $element
     * @return int|null
     */
    private static function topLevelDoubleArrow(array $element)
    {
        $depth = 0;
        foreach ($element as $index => $token) {
            if ($token === '(' || $token === '[' || $token === '{') {
                $depth++;
            } elseif ($token === ')' || $token === ']' || $token === '}') {
                $depth--;
            } elseif (is_array($token) && self::opensCurly($token)) {
                $depth++;
            } elseif ($depth === 0 && is_array($token) && $token[0] === T_DOUBLE_ARROW) {
                return $index;
            }
        }
        return null;
    }

    /**
     * Replaces each resolvable `Name::class` with one {@see CLASS_NAME_TOKEN} token.
     *
     * Tracks the namespace and the class imports in force at each point, as PHP compiles them:
     * `namespace A\B;` and `namespace A\B { ... }` (each resets the imports), and `use`
     * statements at namespace level (`use A\B;`, `use A\B as C;`, `use A\B, C\D;`,
     * `use A\{B, C as D};`, a leading `\` allowed). `use function` / `use const`, a trait
     * `use` inside a class body and a closure's `use (...)` import no class name. Every other
     * token is passed through unchanged, so the call-site scan sees the same stream as before.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens significant tokens
     * @return array<int,array{0:int|string,1:string,2:int}|string>
     */
    private static function resolveClassNames(array $tokens)
    {
        $out = [];
        $namespace = '';
        $imports = [];
        $depth = 0;
        $namespaceDepth = 0;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '{' || (is_array($token) && self::opensCurly($token))) {
                $depth++;
                $out[] = $token;
                continue;
            }
            if ($token === '}') {
                // A braced namespace block's closing brace needs no reset of its own: PHP allows
                // nothing but another `namespace` declaration after it, and that resets.
                $depth--;
                $out[] = $token;
                continue;
            }
            if (is_array($token) && $token[0] === T_NAMESPACE && !self::isNsSeparator($tokens[$i + 1] ?? null)
                && !self::isRelativeName($tokens[$i + 1] ?? null)
            ) {
                $name = self::readName($tokens, $i + 1);
                $namespace = $name === null ? '' : ltrim($name['text'], '\\');
                $imports = [];
                $next = $name === null ? $i + 1 : $name['end'] + 1;
                $namespaceDepth = ($tokens[$next] ?? null) === '{' ? $depth + 1 : $depth;
                $out[] = $token;
                continue;
            }
            if (is_array($token) && $token[0] === T_USE && $depth === $namespaceDepth) {
                self::readUse($tokens, $i + 1, $imports);
                $out[] = $token;
                continue;
            }
            $name = self::readName($tokens, $i);
            if ($name !== null
                && is_array($tokens[$name['end'] + 1] ?? null) && $tokens[$name['end'] + 1][0] === T_DOUBLE_COLON
                && is_array($tokens[$name['end'] + 2] ?? null) && $tokens[$name['end'] + 2][0] === T_CLASS
                && !(is_array($tokens[$i - 1] ?? null) && in_array($tokens[$i - 1][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true))
            ) {
                $class = self::resolveName($name['text'], $namespace, $imports);
                if ($class !== null) {
                    $out[] = [self::CLASS_NAME_TOKEN, $name['text'].'::class', is_array($token) ? $token[2] : 0, $class];
                    $i = $name['end'] + 2;
                    continue;
                }
            }
            $out[] = $token;
        }
        return $out;
    }

    /**
     * Reads one `use` statement's class imports into $imports (lower-case alias => class).
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @param int                                           $i      the token after `use`
     * @param array<string,string>                          $imports
     * @return void
     */
    private static function readUse(array $tokens, $i, array &$imports)
    {
        $first = $tokens[$i] ?? null;
        if ($first === '(' || (is_array($first) && in_array($first[0], [T_FUNCTION, T_CONST], true))) {
            return;
        }
        $count = count($tokens);
        $prefix = '';
        while ($i < $count && $tokens[$i] !== ';') {
            $name = self::readName($tokens, $i);
            if ($name === null) {
                $i++;
                continue;
            }
            $full = ltrim($name['text'], '\\');
            $i = $name['end'] + 1;
            if (self::isNsSeparator($tokens[$i] ?? null) && ($tokens[$i + 1] ?? null) === '{') {
                $prefix = $full.'\\';
                $i += 2;
                continue;
            }
            $alias = null;
            if (is_array($tokens[$i] ?? null) && $tokens[$i][0] === T_AS && is_array($tokens[$i + 1] ?? null)) {
                $alias = $tokens[$i + 1][1];
                $i += 2;
            }
            $class = $prefix.$full;
            if ($alias === null) {
                $alias = substr((string)strrchr('\\'.$class, '\\'), 1);
            }
            $imports[strtolower($alias)] = $class;
            if (($tokens[$i] ?? null) === '}') {
                $prefix = '';
                $i++;
            }
        }
    }

    /**
     * Reads a (possibly qualified) name starting at $i, in either tokenizer's spelling.
     *
     * PHP 8 lexes `A\B`, `\A\B` and `namespace\A` as one `T_NAME_*` token; PHP 7.4 lexes
     * them as `T_STRING`/`T_NS_SEPARATOR` runs (with a leading `T_NAMESPACE` for the relative
     * form). A trailing separator that is not followed by a segment (`use A\{...}`) is not
     * part of the name.
     *
     * @param array<int,array{0:int|string,1:string,2:int}|string> $tokens
     * @param int                                                  $i
     * @return array{text:string,end:int}|null
     */
    private static function readName(array $tokens, $i)
    {
        $token = $tokens[$i] ?? null;
        if (!is_array($token)) {
            return null;
        }
        $nameTokens = [];
        foreach (['T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE'] as $constant) {
            if (defined($constant)) {
                $nameTokens[] = constant($constant);
            }
        }
        if (in_array($token[0], $nameTokens, true)) {
            return ['text' => $token[1], 'end' => $i];
        }
        if ($token[0] === T_STRING) {
            $text = $token[1];
            $j = $i + 1;
        } elseif ($token[0] === T_NS_SEPARATOR) {
            $text = '';
            $j = $i;
        } elseif ($token[0] === T_NAMESPACE && self::isNsSeparator($tokens[$i + 1] ?? null)) {
            $text = 'namespace';
            $j = $i + 1;
        } else {
            return null;
        }
        // consume `\ T_STRING` pairs; a separator with no segment after it is not ours
        while (self::isNsSeparator($tokens[$j] ?? null)
            && is_array($tokens[$j + 1] ?? null) && $tokens[$j + 1][0] === T_STRING
        ) {
            $text .= '\\'.$tokens[$j + 1][1];
            $j += 2;
        }
        if ($text === '' || $text === 'namespace') {
            return null;
        }
        return ['text' => $text, 'end' => $j - 1];
    }

    /**
     * The class name PHP compiles `$name::class` to, or null for `self`/`parent`/`static`.
     *
     * @param string               $name
     * @param string               $namespace
     * @param array<string,string> $imports
     * @return string|null
     */
    private static function resolveName($name, $namespace, array $imports)
    {
        if ($name[0] === '\\') {
            return ltrim($name, '\\');
        }
        if (stripos($name, 'namespace\\') === 0) {
            $rest = substr($name, strlen('namespace\\'));
            return $namespace === '' ? $rest : $namespace.'\\'.$rest;
        }
        if (strpos($name, '\\') === false && in_array(strtolower($name), ['self', 'parent', 'static'], true)) {
            return null;
        }
        $parts = explode('\\', $name, 2);
        $head = strtolower($parts[0]);
        if (isset($imports[$head])) {
            return $imports[$head].(isset($parts[1]) ? '\\'.$parts[1] : '');
        }
        return $namespace === '' ? $name : $namespace.'\\'.$name;
    }

    /**
     * @param mixed $token
     * @return bool
     */
    private static function isNsSeparator($token)
    {
        return is_array($token) && $token[0] === T_NS_SEPARATOR;
    }

    /**
     * PHP 8's `namespace\Name` token, which follows no `namespace` declaration keyword.
     *
     * @param mixed $token
     * @return bool
     */
    private static function isRelativeName($token)
    {
        return is_array($token) && defined('T_NAME_RELATIVE') && $token[0] === constant('T_NAME_RELATIVE');
    }

    /**
     * Unquotes a `T_CONSTANT_ENCAPSED_STRING`.
     *
     * Double-quoted forms are run through `stripcslashes()`; the token type guarantees there
     * is no interpolation, so the only difference from PHP's own unescaping is in exotic
     * octal/hex forms that do not appear in route literals.
     *
     * @param string $text
     * @return string
     */
    private static function unquote($text)
    {
        $body = substr($text, 1, -1);
        if ($body === false) {
            return '';
        }
        if ($text[0] === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $body);
        }
        return stripcslashes($body);
    }

    /**
     * Forgets the scan cache.
     *
     * @return void
     */
    public static function reset()
    {
        self::$scanCache = [];
    }
}
