<?php

namespace Elcreator\aFinaBuymeacoffee\Connection;

/** Validated settings of one connection: non-secret config, environment and the write-only secret. */
final class ConnectionSettings
{
    public const ENVIRONMENTS = ['live', 'test'];
    private const LABEL_LIMIT = 100;
    private const SECRET_LIMIT = 256;

    private function __construct(public readonly string $label)
    {
    }

    /** @param array<string, mixed> $config */
    public static function fromArray(array $config): self
    {
        $label = trim((string) ($config['label'] ?? ''));

        if (mb_strlen($label) > self::LABEL_LIMIT) {
            throw new BuymeacoffeeSettingsException('aFinaBuymeacoffee::global.error_settings_invalid');
        }

        return new self($label);
    }

    public static function assertEnvironment(string $environment): void
    {
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            throw new BuymeacoffeeSettingsException('aFinaBuymeacoffee::global.error_settings_invalid');
        }
    }

    /** Returns the secret as submitted; the exception never echoes it. */
    public static function assertSigningSecret(string $secret): string
    {
        if ($secret === '' || strlen($secret) > self::SECRET_LIMIT || preg_match('/\s|[[:cntrl:]]/', $secret) === 1) {
            throw new BuymeacoffeeSettingsException('aFinaBuymeacoffee::global.error_secret_invalid');
        }

        return $secret;
    }
}
