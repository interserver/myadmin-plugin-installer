<?php
/**
 * A stand-in for psr/http-server-handler's interface, which this package does not install.
 *
 * Tier-B-11 checks that a native handler class implements
 * `Psr\Http\Server\RequestHandlerInterface`. The tests that need a class which does are the only
 * ones that load this file (`require_once`, never autoloaded, and not a `*Test.php` file, so
 * PHPUnit never loads it on its own); the tests of what B-11 does when the interface is absent
 * run in a separate process that never loads it. The signature is the real one (1.0 and later):
 * a class written against it fits the real interface too.
 */

namespace Psr\Http\Server;

if (!\interface_exists(RequestHandlerInterface::class, false)) {
    interface RequestHandlerInterface
    {
        public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface;
    }
}
