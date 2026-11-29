<?php

declare(strict_types=1);

namespace MaplePHP\Unitary\Config;

use InvalidArgumentException;
use MaplePHP\Emitron\AbstractConfigProps;

/**
 * Defines the set of allowed configuration properties and CLI arguments.
 *
 * CLI arguments with matching property names will override configuration file values.
 *
 * Note:
 * - All properties are nullable, indicating they have not been explicitly set.
 * - Null values allow the system to distinguish between "not provided" and "intentionally set".
 * - Do not use array values or multiple data types
 *
 * @api
 */
class ConfigProps extends AbstractConfigProps
{
    public ?string $coveragePath = null;
    public ?string $discoverPattern = null;
    public ?string $exclude = null;
    public ?string $show = null;
    public ?string $timezone = null;
    public ?string $locale = null;
    public ?string $type = null;
    public ?string $path = null;
    public ?int $exitCode = null;
    public ?bool $verbose = null;
    public ?bool $alwaysShowFiles = null;
    public ?bool $errorsOnly = null;
    public ?bool $smartSearch = null;
    public ?bool $failFast = null;
    public ?string $helpController = null;
    public ?array $configuration = null;

    /**
     * Hydrate the properties/object with expected data, and handle unexpected data
     *
     * @param string|bool $key
     * @param mixed $value
     * @return void
     */
    #[\Override]
    protected function propsHydration(string|bool $key, mixed $value): void
    {
        switch ($key) {
            case 'path':
                $this->path = (!is_string($value) || $value === '') ? null : $value;
                break;
            case 'coveragePath':
                $this->coveragePath = is_string($value) && $value !== '' ? $value : null;
                break;
            case 'discoverPattern':
                $this->discoverPattern = (!is_string($value) || $value === '') ? null : $value;
                break;
            case 'exclude':
                $this->exclude = (!is_string($value) || $value === '') ? null : $value;
                break;
            case 'show':
                $this->show = (!is_string($value) || $value === '') ? null : $value;
                break;
            case 'type':
                $this->type = (!is_string($value) || $value === '') ? null : $value;
                break;
            case 'helpController':
                $this->helpController = (!is_string($value) || $value === '') ? null : $value;
                break;
            case 'timezone':
                // The default timezone is 'CET'
                $this->timezone = (!is_string($value) || $value === '') ? 'Europe/Stockholm' : $value;
                break;
            case 'locale':
                // The default timezone is 'CET'
                $this->locale = (!is_string($value) || $value === '') ? 'en_US' : $value;
                if(!$this->isValidLocale($this->locale)) {
                    throw new InvalidArgumentException(
                        "Invalid locale '{$this->locale}'. Expected format like 'en_US' (language_COUNTRY)."
                    );
                }
                break;
            case 'exitCode':
                $this->exitCode = ($value === null) ? null : (int)$value;
                break;
            case 'verbose':
                $this->verbose = $this->dataToBool($value);
                break;
            case 'alwaysShowFiles':
                $this->alwaysShowFiles = $this->dataToBool($value);
                break;
            case 'smartSearch':
                $this->smartSearch = $this->dataToBool($value);
                break;
            case 'errorsOnly':
                $this->errorsOnly = $this->dataToBool($value);
                break;
            case 'failFast':
                $this->failFast = $this->dataToBool($value);
                break;
            case 'configuration':
                $this->configuration = (array)$value;
                break;
        }
    }

    /**
     * Interpret the values accepted by Emitron's configuration and CLI options.
     *
     * @param mixed $value
     */
    #[\Override]
    public function dataToBool(mixed $value): bool
    {
        return $value !== null && $value !== false && $value !== 'false';
    }
}
