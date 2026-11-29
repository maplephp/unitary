<?php

namespace MaplePHP\Unitary\Console\Middlewares;

use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** @api Default status handling for custom console middleware stacks. */
class CliInitMiddleware implements MiddlewareInterface
{
    /**
     * In CLI, the status code is used as the exit code rather than an HTTP status code.
     * By default, a successful execution should return 0 as the exit code.
     *
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     */
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        if ($this->isCli()) {
            // Blunder checks PHP's last diagnostic at shutdown. Once the command has
            // completed, a suppressed notice must not override its actual exit status.
            error_clear_last();
            if ($response->getStatusCode() === 0) {
                return $response->withStatus(200);
            }
        }
        return $response;
    }

    /**
     * Check if is inside a command line interface (CLI)
     *
     * @return bool
     */
    protected function isCli(): bool
    {
        return PHP_SAPI === 'cli';
    }
}
