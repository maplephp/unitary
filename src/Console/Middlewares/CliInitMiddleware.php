<?php

namespace MaplePHP\Unitary\Console\Middlewares;

use MaplePHP\Blunder\Run;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** @api Default status handling for custom console middleware stacks. */
class CliInitMiddleware implements MiddlewareInterface
{
    /**
     * Normalize a successful CLI command response for the console kernel.
     *
     * @param ServerRequestInterface $request Console request to pass through the middleware stack.
     * @param RequestHandlerInterface $handler Next handler, which supplies the command response.
     * @return ResponseInterface Command response with CLI status 0 translated to 200 for the kernel.
     * @throws \Throwable If the next handler cannot complete the command.
     */
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        if ($this->isCli()) {
            // Blunder 1.3 can treat a suppressed notice as fatal and override the command's exit status.
            if (!method_exists(Run::class, 'register')) {
                error_clear_last();
            }
            if ($response->getStatusCode() === 0) {
                return $response->withStatus(200);
            }
        }
        return $response;
    }

    /**
     * Check whether this middleware is running in PHP's CLI SAPI.
     *
     * @return bool True when command status normalization applies.
     */
    protected function isCli(): bool
    {
        return PHP_SAPI === 'cli';
    }
}
