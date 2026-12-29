<?php

namespace Tests\Feature\Console;

use App\Models\Entidad;
use App\Models\Rol;
use App\Models\Usuario;
use Database\Seeders\OportunidadCsvSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `crm:actualizar-csv`: actualizar los clientes desde el CSV sobre la
 * base VIVA, sin migraciones y sin perder el enriquecimiento.
 */
class ActualizarCsvCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $csvPath = '';

    protected function tearDown(): void
    {
        if ($this->csvPath !== '' && file_exists($this->csvPath)) {
            @unlink($this->csvPath);
        }

        parent::tearDown();
    }

    /**
     * Escribe un CSV de clientes en un archivo temporal y le dice al
     * importador de donde leerlo.
     *
     * @param  array<int, array<string, string>>  $filas
     */
    private function csvClientes(array $filas): void
    {
        $this->csvPath = tempnam(sys_get_temp_dir(), 'entidades_').'.csv';

        $encabezado = 'ID;Tipo Persona;Nombre;Dominio;Logo;Estado;Tipo_ID;Identificacion;Direccion;Nombre comercial;Ciudad;Fecha Creacion;Fecha actualizacion;Asignado';
        $lineas = [$encabezado];

        foreach ($filas as $i => $fila) {
            $lineas[] = implode(';', [
                $fila['id'] ?? (string) ($i + 2),
                $fila['tipo_persona'] ?? '18',
                $fila['nombre'] ?? 'SIN NOMBRE',
                $fila['dominio'] ?? '',
                '',
                $fila['estado'] ?? '26',
                '14',
                $fila['identificacion'] ?? '',
                $fila['direccion'] ?? '',
                $fila['nombre_comercial'] ?? '',
                '',
                '01/02/2020',
                '03/04/2024',
                '',
            ]);
        }

        file_put_contents($this->csvPath, implode("\n", $lineas));

        config(['crm.csv.rutas.entidades' => $this->csvPath]);
    }

    #[Test]
    public function it_updates_the_client_without_touching_the_enrichment_or_the_id(): void
    {
        // La ficha viva: tiene el NIT COMPLETO (con digito) y el
        // enriquecimiento del registro.
        $entidad = Entidad::factory()->create([
            'nombre' => 'FACCEL',
            'identificacion' => '9008911954',
            'nit' => '900891195',
            'direccion' => 'LA VIEJA 123',
            'nombre_comercial' => 'FACCEL VIEJO',
            'estado' => 'Cliente',
            'enrichment_status' => 'enriched',
            'ciiu_codigo' => '6202',
            'clase_riesgo_ul_desc' => 'III',
            'dominio' => 'faccel.com',
        ]);

        // El CSV trae el NIT de 9 digitos (la base) y datos nuevos.
        $this->csvClientes([[
            'nombre' => 'FACCEL INGENIERIA ELECTRICA',
            'identificacion' => '900891195',
            'direccion' => 'LA NUEVA 456',
            'nombre_comercial' => 'FACCEL',
            'dominio' => 'faccel-nuevo.com',
        ]]);

        $this->artisan('crm:actualizar-csv', ['--solo' => 'entidades'])->assertSuccessful();

        $entidad->refresh();

        // Lo que el CSV trae se actualiza.
        $this->assertSame('FACCEL INGENIERIA ELECTRICA', $entidad->nombre);
        $this->assertSame('LA NUEVA 456', $entidad->direccion);
        $this->assertSame('FACCEL', $entidad->nombre_comercial);

        // El enriquecimiento NO se toca: ni el NIT con digito, ni el CIIU,
        // ni la clase de riesgo, ni el dominio (el registro manda).
        $this->assertSame('9008911954', $entidad->identificacion);
        $this->assertSame('900891195', $entidad->nit);
        $this->assertSame('6202', $entidad->ciiu_codigo);
        $this->assertSame('III', $entidad->clase_riesgo_ul_desc);
        $this->assertSame('faccel.com', $entidad->dominio);
        $this->assertSame('enriched', $entidad->enrichment_status);
    }

    #[Test]
    public function it_creates_the_clients_that_are_not_in_the_database(): void
    {
        $this->csvClientes([[
            'nombre' => 'CLIENTE NUEVO DEL CSV',
            'identificacion' => '901234567',
        ]]);

        $this->artisan('crm:actualizar-csv', ['--solo' => 'entidades'])->assertSuccessful();

        // Se crea con el NIT COMPLETO (la forma que leen las apps):
        // 901234567 + digito de verificacion 7.
        $this->assertDatabaseHas('entidad', [
            'nombre' => 'CLIENTE NUEVO DEL CSV',
            'identificacion' => '9012345677',
        ]);
    }

    /**
     * Escribe un CSV de clientes de FACTURACION (el export del cliente:
     * separado por coma, con el NIT de 9 digitos y con el contacto).
     *
     * @param  array<int, array<string, string>>  $filas
     */
    private function csvFacturacion(array $filas): void
    {
        $this->csvPath = tempnam(sys_get_temp_dir(), 'facturacion_').'.csv';

        $encabezado = 'NIT,Nombre,Tipo cliente,Direccion,Nombre Comercial,Departamento,Correo,Telefono,Tipo Identificacion,,,Nombre del contacto,Numero,Correo';
        $lineas = [$encabezado];

        foreach ($filas as $fila) {
            $lineas[] = implode(',', [
                $fila['nit'] ?? '',
                $fila['nombre'] ?? '',
                $fila['tipo_cliente'] ?? 'PJ',
                $fila['direccion'] ?? '',
                $fila['nombre_comercial'] ?? '',
                $fila['departamento'] ?? 'Bogotá',
                $fila['correo'] ?? '',
                $fila['telefono'] ?? '',
                $fila['tipo_identificacion'] ?? 'NIT',
                '',
                '',
                $fila['nombre_del_contacto'] ?? '',
                $fila['numero'] ?? '',
                $fila['correo_contacto'] ?? '',
            ]);
        }

        file_put_contents($this->csvPath, implode("\n", $lineas));

        config(['crm.csv.rutas.facturacion_clientes' => $this->csvPath]);
    }

    #[Test]
    public function it_updates_the_client_and_its_contact_from_the_billing_export(): void
    {
        // La ficha viva: tiene el NIT COMPLETO (con digito).
        $entidad = Entidad::factory()->create([
            'nombre' => 'ww pack SAS',
            'identificacion' => '9001531325',
            'nit' => '900153132',
            'email' => 'viejo@wwpack.com',
            'telefono' => '111',
            'estado' => 'Cliente',
        ]);

        // El export trae el NIT de 9 digitos (la base) y los datos
        // nuevos, mas el contacto.
        $this->csvFacturacion([[
            'nit' => '900153132',
            'nombre' => 'ww pack SAS',
            'direccion' => 'CL 31 7 12 BRR SANTA ISABEL',
            'nombre_comercial' => 'WW PACK',
            'correo' => 'nuevo@wwpack.com',
            'telefono' => '312 704 4597',
            'tipo_identificacion' => 'NIT',
            'nombre_del_contacto' => 'Juan Perez Lopez',
            'numero' => '3001234567',
            'correo_contacto' => 'jperez@wwpack.com',
        ]]);

        $this->artisan('crm:actualizar-csv', ['--solo' => 'facturacion'])->assertSuccessful();

        $entidad->refresh();

        // Los datos del export se aplican.
        $this->assertSame('CL 31 7 12 BRR SANTA ISABEL', $entidad->direccion);
        $this->assertSame('nuevo@wwpack.com', $entidad->email);
        $this->assertSame('312 704 4597', $entidad->telefono);

        // El NIT con digito NO se toca (el export trae la base).
        $this->assertSame('9001531325', $entidad->identificacion);
        $this->assertSame('900153132', $entidad->nit);

        // Y el contacto se crea.
        $this->assertDatabaseHas('contacto', [
            'entidad_id' => $entidad->id,
            'email_contacto' => 'jperez@wwpack.com',
            'nombres' => 'Juan',
            'apellidos' => 'Perez Lopez',
            'tel_contacto' => '3001234567',
        ]);
    }

    #[Test]
    public function it_does_not_touch_the_brand_of_the_house(): void
    {
        $propia = Entidad::factory()->create([
            'nombre' => 'TECNOINNsoft SAS BIC',
            'identificacion' => '9009354530',
            'nit' => '900935453',
            'estado' => 'Propia',
        ]);

        $this->csvClientes([[
            'nombre' => 'TECNOINNsoft SAS BIC',
            'identificacion' => '900935453',
            'direccion' => 'NO DEBERIA TOCARSE',
        ]]);

        $this->artisan('crm:actualizar-csv', ['--solo' => 'entidades'])->assertSuccessful();

        $propia->refresh();

        $this->assertNotSame('NO DEBERIA TOCARSE', $propia->direccion);
    }

    #[Test]
    public function the_dry_run_changes_nothing(): void
    {
        $entidad = Entidad::factory()->create([
            'nombre' => 'FACCEL',
            'identificacion' => '9008911954',
            'nit' => '900891195',
            'direccion' => 'LA VIEJA 123',
        ]);

        $this->csvClientes([[
            'nombre' => 'OTRO NOMBRE',
            'identificacion' => '900891195',
            'direccion' => 'LA NUEVA 456',
        ]]);

        $this->artisan('crm:actualizar-csv', ['--solo' => 'entidades', '--dry-run' => true])
            ->assertSuccessful();

        $entidad->refresh();

        $this->assertSame('FACCEL', $entidad->nombre);
        $this->assertSame('LA VIEJA 123', $entidad->direccion);
    }

    #[Test]
    public function a_buried_entity_resolves_to_the_one_that_survived(): void
    {
        // La ficha que sobrevivio (con el NIT) y la que quedo enterrada
        // (fusionada): las dos tienen el mismo NIT del registro.
        $viva = Entidad::factory()->create([
            'nombre' => 'ALTYCOM BPO S.A.S',
            'identificacion' => '9012220674',
            'nit' => '901222067',
            'dominio' => 'altycom.co',
        ]);

        $enterrada = Entidad::factory()->create([
            'nombre' => 'ALTYCOM',
            'identificacion' => null,
            'nit' => '901222067',
            'dominio' => 'altycom.com',
        ]);

        $enterrada->delete();

        // El mapa del import resuelve el nombre viejo a la ficha viva.
        $seeder = new class extends OportunidadCsvSeeder
        {
            public function mapa(): array
            {
                return $this->buildEntityMap();
            }
        };

        $mapa = $seeder->mapa()['map'];

        $this->assertSame($viva->id, $mapa['altycom'] ?? null);
        $this->assertSame($viva->id, $mapa['altycom bpo s.a.s'] ?? null);
    }
}
