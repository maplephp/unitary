<?php

namespace MaplePHP\Unitary\Console\Middlewares;

use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** @api Example route middleware. */
class TestMiddleware implements MiddlewareInterface
{
    /**
     * Just a test middleware to test execution
     *
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     */
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $response->getBody()->write("\n");
        $response->getBody()->write("Hello World from: " . get_class($this));
        $response->getBody()->write("\n");
        return $response;
    }
}
