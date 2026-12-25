<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts;

use Bolt\Configuration\Config;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\ExceptionInterface;
use Throwable;

/**
 * What an alert needs from config/bolt/config.yaml.
 *
 * From Bolt's Config or, when that can't be created (a syntax error in config/bolt/ takes the whole
 * site down), from the container parameters Bolt's kernel made of the same file.
 */
final readonly class BoltSettings
{
    /**
     * The sender in the config.yaml of a new project. Its domain accepts no email from anyone.
     */
    private const PLACEHOLDER_DOMAIN = '@example.org';

    /**
     * @param Closure(): mixed $config
     */
    public function __construct(
        #[AutowireServiceClosure(Config::class)]
        private Closure $config,
        private ContainerBagInterface $parameters,
    ) {
    }

    /**
     * `sitename`, or else the host.
     */
    public function name(): string
    {
        $name = $this->string('sitename');

        return $name === '' ? $this->host() ?? 'Bolt site' : $name;
    }

    /**
     * The host of `canonical`. Never the host of the request: anyone can make one up.
     */
    public function host(): ?string
    {
        $canonical = $this->string('canonical');
        $host = parse_url(str_contains($canonical, '://') ? $canonical : 'https://' . $canonical, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }

    /**
     * The sender of Bolt's password reset emails, or null while it isn't set up.
     */
    public function sender(): ?Address
    {
        $address = $this->string('reset_password_settings/mail_from');
        if ($address === '' || str_ends_with($address, self::PLACEHOLDER_DOMAIN)) {
            return null;
        }

        try {
            return new Address($address, $this->string('reset_password_settings/mail_name'));
        } catch (ExceptionInterface) {
            return null;
        }
    }

    public function isInMaintenance(): bool
    {
        return (bool) $this->get('maintenance_mode');
    }

    private function string(string $key): string
    {
        $value = $this->get($key);

        return is_string($value) ? mb_trim($value) : '';
    }

    private function get(string $key): mixed
    {
        try {
            $config = ($this->config)();

            return $config instanceof Config ? $config->get('general/' . $key) : null;
        } catch (Throwable) {
            $parameter = 'bolt.' . str_replace('/', '.', $key);

            return $this->parameters->has($parameter) ? $this->parameters->get($parameter) : null;
        }
    }
}
