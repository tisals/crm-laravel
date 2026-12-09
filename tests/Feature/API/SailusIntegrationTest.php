<?php

namespace Tests\Feature\API;

use App\Models\Ciudad;
use App\Models\Entidad;
use App\Models\Producto;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\CRM\Models\Pipeline;
use Modules\CRM\Models\PipelineEtapa;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SailusIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private string $apiKey;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        // The seed of the whole CRM is NOT used here, and it CANNOT be
        // used: the maestro seeder truncates tables, and in MySQL a
        // TRUNCATE is DDL, which COMMITS implicitly. That kills the
        // transaction of the test, and the savepoints of the application
        // break with it ("SAVEPOINT trans3 does not exist"): the webhook
        // works inside a transaction, so it died with it. It also made this
        // class take 35 minutes.
        //
        // What this class really needs is here, and it is small: a role
        // (the user points to it), the pipeline of the quotation and its
        // first stage (the ingestion of a lead creates an opportunity
        // there). The pipeline and the stage come from the migrations, so
        // they are only ENSURED here: the ingestion needs them to exist.
        $rol = Rol::create(['nombre' => 'Super Admin', 'estado' => 'Activo']);

        $pipeline = Pipeline::firstOrCreate(
            ['codigo' => 'COTIZACION'],
            ['nombre' => 'Cotizacion', 'habilitado' => true],
        );

        PipelineEtapa::firstOrCreate(
            ['pipeline_id' => $pipeline->id, 'nombre' => 'Borrador'],
            ['orden' => 0, 'habilitado' => true],
        );

        // The ingestion defaults the city of a new entity to Medellin
        // (ResolveOrCreateEntidad: 'ciudad_cod' => $data['ciudad_cod'] ?? '05001'),
        // so Medellin has to exist or the foreign key of the entity rejects it.
        Ciudad::firstOrCreate(
            ['cod_municipio' => '05001'],
            ['nombre' => 'Medellin', 'departamento' => 'Antioquia'],
        );

        Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '999999999-9',
            'nombre' => 'SAIlus Bot',
            'dominio' => 'sailus_bot_test_key',
            'estado' => 'Activo',
        ]);

        $user = Usuario::create([
            'nombre' => 'Test',
            'email' => 'test@sailus.dev',
            'password_hash' => bcrypt('password'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);
        $this->token = $user->createToken('test')->plainTextToken;
        $this->apiKey = 'sailus_bot_test_key';
    }

    #[Test]
    public function validate_key_returns_200_with_valid_key()
    {
        $response = $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->getJson('/api/v1/auth/validate-key');

        $response->assertStatus(200)
            ->assertJson([
                'valid' => true,
                'name' => 'SAIlus Bot',
            ])
            ->assertJsonStructure(['bot_id']);
    }

    #[Test]
    public function validate_key_returns_401_with_invalid_key()
    {
        $response = $this->withHeaders(['X-API-Key' => 'invalid_key'])
            ->getJson('/api/v1/auth/validate-key');

        $response->assertStatus(401)
            ->assertJson(['valid' => false]);
    }

    #[Test]
    public function plans_returns_only_suscripcion_products()
    {
        Producto::create(['nombre' => 'Plan Pro', 'tipo' => 'suscripcion', 'precio' => 50000, 'estado' => 'Activo']);
        Producto::create(['nombre' => 'Curso SST', 'tipo' => 'producto', 'precio' => 25000, 'estado' => 'Activo']);

        $response = $this->withToken($this->token)
            ->getJson('/api/v1/plans');

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertEquals('Plan Pro', $data[0]['name']);
    }

    #[Test]
    public function sailus_entidad_returns_entity()
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '888888888-8',
            'nombre' => 'Test Corp',
            'estado' => 'Activo',
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/api/v1/sailus/entidad/{$entidad->id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.nombre', 'Test Corp');
    }

    /**
     * The tenant of the entity: Mercury derives the tenant of its
     * snapshots (entities and people) from THIS field and fails closed
     * when it is missing.
     */
    #[Test]
    public function sailus_entidad_devuelve_el_tenant_de_la_empresa()
    {
        // The tenant of the house is NOT seeded here (see setUp): this
        // test creates its own tenant of the brand, and the tenant of a
        // company is resolved BY DOMAIN (tenantDeEntidad), so the domain
        // it uses has to be its own.
        $tenant = Entidad::create([
            'tipo_persona' => 'Juridica',
            'nombre' => 'Tecnoinnsoft SAS BIC',
            'dominio' => 'tecnoinnsoft.com',
            'estado' => 'Propia',
        ]);

        $appId = (int) DB::table('apps')->insertGetId([
            'slug' => 'minerva-'.uniqid(),
            'nombre' => 'Minerva CRM',
            'tipo' => 'internal',
            'auth_type' => 'sanctum',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('app_entidad')->insert([
            'app_id' => $appId,
            'entidad_id' => $tenant->id,
            'estado' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // A company of the directory: its tenant is the brand of its last
        // opportunity.
        //
        // Its NIT is NOT the one of the bot of setUp(): the index of
        // `entidad.identificacion` is unique, and the seeder of setUp()
        // COMMITS (it leaves the transaction open for nothing), so the bot
        // is already in the table when this test runs.
        $empresa = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '999999999-8',
            'nombre' => 'Empresa del directorio',
            'estado' => 'Cliente',
        ]);

        foreach ([['2026-01-05', 'Deseguridad'], ['2026-06-05', 'Tecnoinnsoft']] as [$fecha, $linea]) {
            DB::table('oportunidad')->insert([
                'codigo' => 'OP-'.uniqid(),
                'entidad_id' => $empresa->id,
                'fecha' => $fecha,
                'linea_negocio' => $linea,
                'estado' => 'Activa',
                'is_latest' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->withToken($this->token)
            ->getJson("/api/v1/sailus/entidad/{$tenant->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.tenant_id', $tenant->id);

        $this->withToken($this->token)
            ->getJson("/api/v1/sailus/entidad/{$empresa->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.tenant_id', $tenant->id);
    }

    #[Test]
    public function webhook_registration_creates_entity_contact_servicio()
    {
        $response = $this->withToken($this->token)
            ->postJson('/api/v1/webhook/registration', [
                'organization_name' => 'Test Org',
                'contact_name' => 'Juan Pérez',
                'contact_email' => 'juan@test.com',
                'plan_type' => 'pro',
                'service_name' => 'la-llave',
                'source' => 'wordpress',
                'diagnostico_data' => ['eje' => 'tecnologia'],
            ]);

        $response->assertStatus(201);
        $this->assertNotNull($response->json('org_id'));
        $this->assertNotNull($response->json('contact_id'));

        $this->assertDatabaseHas('entidad', ['nombre' => 'Test Org']);
        $this->assertDatabaseHas('contacto', ['email_contacto' => 'juan@test.com']);
        $this->assertDatabaseHas('servicios', ['nombre' => 'la-llave']);
    }

    #[Test]
    public function webhook_returns_409_for_duplicate_email()
    {
        $this->withToken($this->token)->postJson('/api/v1/webhook/registration', [
            'organization_name' => 'Org 1',
            'contact_name' => 'Juan Pérez',
            'contact_email' => 'duplicate@test.com',
            'service_name' => 'test',
        ]);

        $response = $this->withToken($this->token)->postJson('/api/v1/webhook/registration', [
            'organization_name' => 'Org 2',
            'contact_name' => 'Juan Pérez',
            'contact_email' => 'duplicate@test.com',
            'service_name' => 'test',
        ]);

        $response->assertStatus(409);
    }
}
