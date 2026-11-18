<?php

namespace Tests\Support;

/**
 * Reads a config file's DEFAULTS — the values the app falls back to when the
 * matching env vars are absent.
 *
 * A test that asserts the defaults must not read the developer's `.env`:
 * the runtime config legitimately carries whatever the environment sets. The
 * env vars are cleared while the file is evaluated, and restored afterwards.
 */
final class ConfigDefaults
{
    /**
     * @param  string  $configFile  Path relative to the config directory
     *                             (e.g. `empresas.php`).
     * @return array<string, mixed>
     */
    public static function of(string $configFile): array
    {
        $envVars = self::envVarsFor($configFile);

        $backup = [];

        foreach ($envVars as $var) {
            $backup[$var] = $_ENV[$var] ?? $_SERVER[$var] ?? getenv($var);
            putenv($var);
            unset($_ENV[$var], $_SERVER[$var]);
        }

        try {
            /** @var array<string, mixed> $defaults */
            $defaults = require config_path($configFile);
        } finally {
            foreach ($backup as $var => $value) {
                if ($value === false || $value === null) {
                    continue;
                }

                putenv("{$var}={$value}");
                $_ENV[$var] = $value;
                $_SERVER[$var] = $value;
            }
        }

        return $defaults;
    }

    /**
     * The env vars a config file reads.
     *
     * @return array<int, string>
     */
    private static function envVarsFor(string $configFile): array
    {
        $map = [
            'empresas.php' => [
                'EMPRESAS_MCP_URL',
                'EMPRESAS_MCP_TIMEOUT',
                'EMPRESAS_MCP_TTL',
                'EMPRESAS_MCP_MAX_RETRIES',
                'EMPRESAS_MCP_HABEAS_DATA_MODE',
                'EMPRESAS_MCP_SOCRATA_APP_TOKEN',
                'EMIT_EMPRESAS_ENRIQUECIMIENTO',
            ],
        ];

        return $map[$configFile] ?? [];
    }
}
