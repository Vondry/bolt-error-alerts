<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Tomvondracek\ErrorAlerts\Exception\InvalidConfigurationException;

/**
 * Loads the extension config for services (they can't use `BaseExtension::getConfig()`, which
 * derives the filename from the calling class's namespace).
 *
 * Same files as Bolt's `ConfigTrait`: the project's `config/extensions/tomvondracek-erroralerts.yaml`,
 * overridden by `…_local.yaml`, falling back to the defaults shipped with the package. The path
 * doesn't come from Bolt's Config: a syntax error in config/bolt/ breaks that service and the whole
 * site, which is exactly when an alert is needed.
 */
final readonly class AlertsConfigLoader
{
    public const CONFIG_BASENAME = 'tomvondracek-erroralerts';

    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    /**
     * @throws InvalidConfigurationException
     */
    public function load(): AlertsConfig
    {
        $path = $this->projectDir . '/config/extensions/' . self::CONFIG_BASENAME;
        $main = $path . '.yaml';
        $config = [];

        try {
            foreach ([is_file($main) ? $main : self::defaultConfigFile(), $path . '_local.yaml'] as $file) {
                // An unreadable one is an error: the defaults would send nothing without a word.
                $parsed = is_file($file) ? Yaml::parseFile($file) : null;
                $config = array_merge($config, is_array($parsed) ? $parsed : []);
            }
        } catch (ParseException $exception) {
            throw new InvalidConfigurationException('The Error Alerts configuration is not valid YAML: ' . $exception->getMessage(), 0, $exception);
        }

        return AlertsConfig::fromArray($config);
    }

    /**
     * @internal
     */
    public static function defaultConfigFile(): string
    {
        return dirname(__DIR__) . '/config/config.yaml';
    }
}
