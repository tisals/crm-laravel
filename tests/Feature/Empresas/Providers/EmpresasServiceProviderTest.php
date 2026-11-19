<?php

namespace Tests\Feature\Empresas\Providers;

use App\Empresas\Application\Filters\HabeasDataFilter;
use App\Empresas\Application\Services\EnriquecerEmpresaService;
use App\Empresas\Domain\Ports\EnriquecimientoRepository;
use App\Empresas\Domain\Ports\McpEmpresaClient;
use App\Empresas\Infrastructure\Mcp\McpEmpresaClientRestFake;
use App\Empresas\Infrastructure\Persistence\EloquentEnriquecimientoRepository;
use App\Empresas\Providers\EmpresasServiceProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ConfigDefaults;
use Tests\TestCase;

/**
 * PR3 of `complementar-entidad` — work-unit 3.10 (RED).
 *
 * The EmpresasServiceProvider wires the Empresas module into the
 * Laravel container. In `testing` env, `McpEmpresaClient` resolves
 * to the RestFake; in production env, to the Http adapter.
 */
class EmpresasServiceProviderTest extends TestCase
{
    #[Test]
    public function provider_class_resolves_from_bootstrap(): void
    {
        // The provider should be in the bootstrapped list.
        $providers = $this->app->getLoadedProviders();
        $this->assertArrayHasKey(EmpresasServiceProvider::class, $providers);
        $this->assertArrayHasKey(\App\Providers\AppServiceProvider::class, $providers);
    }

    #[Test]
    public function mcp_empresa_client_resolves_to_rest_fake_in_testing(): void
    {
        $this->assertInstanceOf(McpEmpresaClientRestFake::class, $this->app->make(McpEmpresaClient::class));
    }

    #[Test]
    public function enriquecimiento_repository_resolves_to_eloquent_impl(): void
    {
        $this->assertInstanceOf(EloquentEnriquecimientoRepository::class, $this->app->make(EnriquecimientoRepository::class));
    }

    #[Test]
    public function habeas_data_filter_resolves_to_concrete(): void
    {
        $f = $this->app->make(HabeasDataFilter::class);
        $this->assertInstanceOf(HabeasDataFilter::class, $f);
    }

    #[Test]
    public function enriquecer_empresa_service_resolves_with_all_dependencies(): void
    {
        $service = $this->app->make(EnriquecerEmpresaService::class);
        $this->assertInstanceOf(EnriquecerEmpresaService::class, $service);
    }

    #[Test]
    public function empresas_config_is_merged_from_default_path(): void
    {
        // The runtime config must expose every key the module reads.
        $this->assertNotNull(config('empresas.mcp_url'));
        $this->assertGreaterThan(0, config('empresas.cache_ttl'));
        $this->assertContains(config('empresas.habeas_data_mode'), ['mask', 'exclude', 'raw']);
        $this->assertTrue(config('empresas.enable_emission'));
        $this->assertGreaterThan(0, config('empresas.mcp_timeout'));
        $this->assertGreaterThan(0, config('empresas.mcp_max_retries'));
    }

    #[Test]
    public function empresas_config_declares_the_documented_defaults(): void
    {
        // The DEFAULTS (what the module falls back to when the env is absent)
        // must not depend on the developer's .env.
        $defaults = ConfigDefaults::of('empresas.php');

        $this->assertSame('http://localhost:8000', $defaults['mcp_url']);
        // The national registry takes 5-40s per lookup -> a generous timeout.
        $this->assertSame(120, $defaults['mcp_timeout']);
        $this->assertSame(86400, $defaults['cache_ttl']);
        $this->assertSame(3, $defaults['mcp_max_retries']);
        $this->assertSame('mask', $defaults['habeas_data_mode']);
        $this->assertTrue($defaults['enable_emission']);
    }
}