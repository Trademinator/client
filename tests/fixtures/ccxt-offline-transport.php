<?php
declare(strict_types=1);

/** CCXT 4.5.98 calls do_fetch() inside its fiber. Keep both transport paths offline. */
trait CcxtOfflineTransport
{
    final protected function do_fetch($url, $method = 'GET', $headers = null, $body = null)
    {
        return \React\Async\await($this->fetch($url, $method, $headers, $body));
    }

    final public function set_request_browser($connector)
    {
        // Fail closed if CCXT ever bypasses both fixture methods.
        $this->browser = new class {
            public function request(...$args): never
            {
                throw new LogicException('Unexpected HTTP transport in offline CCXT test.');
            }
        };
    }
}
