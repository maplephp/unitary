<?php
namespace MaplePHP\Unitary\Console;

use MaplePHP\Blunder\Interfaces\AbstractHandlerInterface;
use MaplePHP\Blunder\Run;
use MaplePHP\Container\Container;
use MaplePHP\Http\Environment;
use MaplePHP\Http\ServerRequest;
use MaplePHP\Http\Uri;
use MaplePHP\Unitary\Support\Helpers;
use MaplePHP\Emitron\Kernel as EmitronKernel;
use MaplePHP\Unitary\Console\Middlewares\{AddCommandMiddleware,
    CheckAllowedProps,
    CliInitMiddleware,
    ConfigPropsMiddleware,
    LocalMiddleware};

final class Application
{
    private array $middlewares = [
        AddCommandMiddleware::class,
        CheckAllowedProps::class,
        ConfigPropsMiddleware::class,
        LocalMiddleware::class,
        CliInitMiddleware::class
    ];

    public function __construct()
    {
        $directory = getcwd();
        $projectConfig = $directory === false ? null : Helpers::projectDirectory($directory) . '/unitary.config.php';
        EmitronKernel::setConfigFilePath($projectConfig !== null && is_file($projectConfig)
            ? $projectConfig
            : __DIR__ . '/../../unitary.config.php');
        EmitronKernel::setRouterFilePath(__DIR__ . "/ConsoleRouter.php");
    }

    /**
     * Clear the default middlewares, be careful with this
     *
     * @return $this
     */
    public function clearDefaultMiddleware(): self
    {
        $inst = clone $this;
        $inst->middlewares = [];
        return $inst;
    }

    /**
     * Clear the default middlewares, be careful with this
     *
     * @return $this
     */
    public function unsetMiddleware(string $class): self
    {

        $inst = clone $this;
        foreach($inst->middlewares as $key => $middleware) {
            if($middleware === $class) {
                unset($inst->middlewares[$key]);
                break;
            }
        }
        return $inst;
    }

    /**
     * Add custom middlewares, follow PSR convention
     *
     * @param array $middleware
     * @return $this
     */
    public function withMiddleware(array $middleware): self
    {
        $inst = clone $this;
        $inst->middlewares = array_merge($inst->middlewares, $middleware);
        return $inst;
    }

    /**
     * Change router file
     *
     * @param string $path
     * @return $this
     */
    public function withRouter(string $path): self
    {
        $inst = clone $this;
        EmitronKernel::setRouterFilePath($path);
        return $inst;
    }

    /**
     * Change the config file
     *
     * @param string $path
     * @return $this
     */
    public function withConfig(string $path): self
    {
        $inst = clone $this;
        EmitronKernel::setConfigFilePath($path);
        return $inst;
    }

    /**
     * Default error handler boot
     * @param AbstractHandlerInterface $handler
     * @return $this
     */
    public function withErrorHandler(AbstractHandlerInterface $handler): self
    {
        $inst = clone $this;
        $run = new Run($handler);
        $run->severity()
            ->excludeSeverityLevels([E_USER_WARNING, E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED])
            ->redirectTo(function () {
                // Let PHP’s default error handler process excluded severities
                return false;
            });
        $run->setExitCode(1);
        $run->load();
        return $inst;
    }

    /**
     * @param array $parts
     * @return Kernel
     * @throws \Exception
     */
    public function boot(array $parts): Kernel
    {
        $env = new Environment();
        $request = new ServerRequest(new Uri($env->getUriParts($parts)), $env);
        $kernel = new Kernel(new Container(), $this->middlewares);
        $kernel->run($request);
        return $kernel;
    }
}
