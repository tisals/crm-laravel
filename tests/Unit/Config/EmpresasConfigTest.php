<?php

namespace Tests\Unit\Config;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ConfigDefaults;
use Tests\TestCase;

/**
 * PR3 of `complementar-entidad` — work-unit 3.11 (RED).
 *
 * Verifies that `config/empresas.php` exposes the canonical keys with
 * the documented defaults. The defaults are read with the env cleared
 * (`ConfigDefaults`), so a developer's `.env` cannot change the outcome.
 */
class EmpresasConfigTest extends TestCase
{
    #[Test]
    public function config_exposes_canonical_keys(): void
    {
        $expected = [
            'mcp_url',
            'mcp_timeout',
            'cache_ttl',
            'habeas_data_mode',
            'enable_emission',
            'socrata_app_token',
            'mcp_max_retries',
        ];

        foreach ($expected as $key) {
            $this->assertArrayHasKey($key, config('empresas'), "Missing key '{$key}' in config(empresas).");
        }
    }

    #[Test]
    public function defaults_are_safe_no_enrichment_values(): void
    {
        $defaults = ConfigDefaults::of('empresas.php');

        $this->assertSame(86400, $defaults['cache_ttl']);
        $this->assertSame('mask', $defaults['habeas_data_mode']);
        $this->assertTrue($defaults['enable_emission']);
        // The national registry takes 5-40s per lookup -> a generous timeout.
        $this->assertSame(120, $defaults['mcp_timeout']);
        $this->assertSame(3, $defaults['mcp_max_retries']);
    }

    #[Test]
    public function enable_emission_can_be_disabled_via_config(): void
    {
        config()->set('empresas.enable_emission', false);
        $this->assertFalse(config('empresas.enable_emission'));
    }

    #[Test]
    public function socrata_app_token_is_nullable_by_default(): void
    {
        $this->assertNull(config('empresas.socrata_app_token'));
    }
}