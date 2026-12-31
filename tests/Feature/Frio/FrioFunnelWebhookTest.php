<?php

namespace Tests\Feature\Frio;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioSuscriptor;
use App\Models\Entidad;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\Pipeline;
use Modules\CRM\Models\PipelineEtapa;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The events of the TIS funnel (the digital diagnostic).
 *
 * The plugin signs the payload with an HMAC-SHA256 and the CRM verifies it:
 * without the signature nobody can make the CRM believe that a company
 * registered for the diagnostic (and, with it, that it authorized the
 * contact).
 *
 * The registration IS the consent: the event is what records the
 * permission and moves the company along the pipeline.
 */
class FrioFunnelWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETO = 'el-secreto-compartido-con-el-plugin';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.tis.webhook_secret' => self::SECRETO]);
    }

    /**
     * Signs the payload the way the plugin does: the HMAC of the payload
     * without the signature, and the signature itself.
     */
    private function payload(array $datos, string $evento = 'funnel.test_completado'): array
    {
        $payload = [
            'event_id' => 'uuid-de-prueba',
            'evento' => $evento,
            'version' => '1.0',
            'occurred_at' => gmdate('c'),
            'site_id' => 'tecnoinnsoft.com',
            'tenant' => 'tecnoinnsoft',
            'datos' => $datos,
        ];

        $payload['firma'] = hash_hmac('sha256', (string) json_encode($payload), self::SECRETO);

        return $payload;
    }

    private function escenario(): array
    {
        $pipeline = Pipeline::create([
            'nombre' => 'Contacto frío TIS',
            'codigo' => 'FRIO_TIS',
            'activo' => true,
        ]);

        PipelineEtapa::create([
            'pipeline_id' => $pipeline->id,
            'nombre' => 'Se registro al diagnostico',
            'orden' => 1,
        ]);

        $campania = FrioCampania::create([
            'nombre' => 'TIS - Diagnostico digital SG-SST',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'pipeline_id' => $pipeline->id,
            'tope_diario' => 900,
            'activa' => true,
        ]);

        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900999888-1',
            'nit' => '900999888',
            'nombre' => 'INDUSTRIAS DEL NORTE S.A.S.',
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        $contacto = Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Carlos',
            'apellidos' => 'Mendoza',
            'email_contacto' => 'sst@industriasnorte.com',
        ]);

        $suscriptor = FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => 'persona_natural',
            'base_legal' => 'persona_natural_registro_publico',
            'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_PENDIENTE,
            'motivo_clasificacion' => 'Clasificado antes de escribirle.',
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
        ]);

        return [$campania, $entidad, $contacto, $suscriptor, $pipeline->id];
    }

    #[Test]
    public function un_evento_sin_firma_es_rechazado(): void
    {
        $this->escenario();

        $this->postJson('/api/v1/frio/funnel', [
            'evento' => 'funnel.test_completado',
            'datos' => ['lead' => ['nit' => '900999888', 'email' => 'sst@industriasnorte.com']],
        ])->assertStatus(401);
    }

    #[Test]
    public function un_evento_con_firma_invalida_es_rechazado(): void
    {
        $this->escenario();

        $this->postJson('/api/v1/frio/funnel', [
            'evento' => 'funnel.test_completado',
            'datos' => ['lead' => ['nit' => '900999888']],
            'firma' => 'firma-falsa',
        ])->assertStatus(401);
    }

    #[Test]
    public function el_registro_en_el_diagnostico_es_el_consentimiento(): void
    {
        [$campania, $entidad, $contacto, $suscriptor, $pipelineId] = $this->escenario();

        $response = $this->postJson('/api/v1/frio/funnel', $this->payload([
            'lead' => [
                'nombre' => 'Carlos Mendoza',
                'empresa' => 'INDUSTRIAS DEL NORTE S.A.S.',
                'email' => 'sst@industriasnorte.com',
                'nit' => '900999888',
            ],
            'datos' => ['score' => 47],
        ]));

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.procesado', true)
            ->assertJsonPath('data.entidad_id', $entidad->id);

        // The permission is recorded.
        $suscriptor->refresh();
        $this->assertSame(FrioSuscriptor::AUTORIZACION_AUTORIZADO, $suscriptor->autorizacion_estado);

        // The event is logged.
        $this->assertSame(1, FrioEvento::where('suscriptor_id', $suscriptor->id)
            ->where('evento', FrioEvento::DIAGNOSTICO)->count());
    }

    #[Test]
    public function sin_secreto_configurado_el_endpoint_rechaza_todo(): void
    {
        config(['services.tis.webhook_secret' => '']);

        $this->escenario();

        $this->postJson('/api/v1/frio/funnel', $this->payload([
            'lead' => ['nit' => '900999888'],
        ]))->assertStatus(401);
    }

    #[Test]
    public function una_empresa_desconocida_se_crea_con_su_contacto(): void
    {
        $response = $this->postJson('/api/v1/frio/funnel', $this->payload([
            'lead' => [
                'nombre' => 'Ana Restrepo',
                'empresa' => 'COMERCIAL NUEVA S.A.S.',
                'email' => 'ana@comercialnueva.co',
                'telefono' => '3001234567',
            ],
            'datos' => ['score' => 62, 'ruta' => 'C', 'cuadrante' => 'Delegativo-Resultados', 'origen' => 'test-liderazgo'],
        ]));

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.procesado', true)
            ->assertJsonPath('data.empresa', 'creada')
            ->assertJsonPath('data.contacto', 'creado')
            ->assertJsonPath('data.campania', false);

        $entidad = Entidad::where('nombre', 'COMERCIAL NUEVA S.A.S.')->first();
        $this->assertNotNull($entidad);
        $this->assertSame('Prospecto', $entidad->estado);
        $this->assertSame('Deseguridad', $entidad->linea_negocio);
        $this->assertSame('comercialnueva.co', $entidad->dominio);

        $contacto = Contacto::whereRaw('LOWER(email_contacto) = ?', ['ana@comercialnueva.co'])->first();
        $this->assertNotNull($contacto);
        $this->assertSame($entidad->id, (int) $contacto->entidad_id);
        $this->assertSame('Ana', $contacto->nombres);
        $this->assertSame('Restrepo', $contacto->apellidos);
        $this->assertSame('3001234567', $contacto->tel_contacto);
    }

    #[Test]
    public function el_contacto_queda_marcado_con_el_test_y_la_ruta(): void
    {
        $this->postJson('/api/v1/frio/funnel', $this->payload([
            'lead' => [
                'nombre' => 'Ana Restrepo',
                'empresa' => 'COMERCIAL NUEVA S.A.S.',
                'email' => 'ana@comercialnueva.co',
            ],
            'datos' => ['score' => 62, 'ruta' => 'C', 'origen' => 'test-liderazgo'],
        ]))->assertStatus(200);

        $contacto = Contacto::whereRaw('LOWER(email_contacto) = ?', ['ana@comercialnueva.co'])->first();
        $this->assertNotNull($contacto);

        $this->assertSame('test-liderazgo', $contacto->fuente);
        $this->assertSame(62, (int) $contacto->score);

        $datos = (array) $contacto->diagnostico_data;
        $this->assertSame('C', $datos['ruta']);
        $this->assertSame(62, (int) $datos['score']);

        $nombres = $contacto->etiquetas()->pluck('nombre')->all();
        $this->assertContains('Test de Liderazgo', $nombres);
        $this->assertContains('Hizo el test', $nombres);
        $this->assertContains('Ruta C', $nombres);
    }

    #[Test]
    public function un_contacto_que_ya_existe_se_actualiza_y_no_se_duplica(): void
    {
        [$campania, $entidad, $contacto] = $this->escenario();

        $this->postJson('/api/v1/frio/funnel', $this->payload([
            'lead' => [
                'nombre' => 'Carlos Mendoza',
                'empresa' => 'INDUSTRIAS DEL NORTE S.A.S.',
                'email' => 'sst@industriasnorte.com',
                'telefono' => '3109876543',
            ],
            'datos' => ['score' => 40, 'origen' => 'test-liderazgo'],
        ]))->assertStatus(200)
            ->assertJsonPath('data.contacto', 'actualizado');

        $this->assertSame(1, Contacto::whereRaw('LOWER(email_contacto) = ?', ['sst@industriasnorte.com'])->count());

        $contacto->refresh();
        $this->assertSame($entidad->id, (int) $contacto->entidad_id);
        $this->assertSame('Carlos', $contacto->nombres);
        $this->assertSame('3109876543', $contacto->tel_contacto);
    }

    #[Test]
    public function la_reserva_mueve_la_prioridad_de_etiquetas(): void
    {
        $lead = [
            'nombre' => 'Ana Restrepo',
            'empresa' => 'COMERCIAL NUEVA S.A.S.',
            'email' => 'ana@comercialnueva.co',
        ];

        // Primero hizo el test: queda marcada como "hizo el test" con su ruta.
        $this->postJson('/api/v1/frio/funnel', $this->payload([
            'lead' => $lead,
            'datos' => ['score' => 62, 'ruta' => 'C', 'origen' => 'test-liderazgo'],
        ]))->assertStatus(200);

        // Despues reserva: la prioridad se mueve, el segmento se queda.
        $this->postJson('/api/v1/frio/funnel', $this->payload([
            'lead' => $lead,
            'datos' => [
                'origen' => 'reserva-test-liderazgo',
                'entry_id' => 900,
                'que_quiere_resolver' => 'Ordenar el equipo',
                'acepta_contacto' => true,
            ],
        ], 'funnel.reserva_creada'))->assertStatus(200)
            ->assertJsonPath('data.procesado', true);

        $contacto = Contacto::whereRaw('LOWER(email_contacto) = ?', ['ana@comercialnueva.co'])->first();
        $this->assertNotNull($contacto);

        $nombres = $contacto->etiquetas()->pluck('nombre')->all();

        $this->assertContains('Reservó el lugar', $nombres);
        $this->assertNotContains('Hizo el test', $nombres);
        // El segmento (un hecho) no se quita.
        $this->assertContains('Test de Liderazgo', $nombres);
        $this->assertContains('Ruta C', $nombres);

        $datos = (array) $contacto->diagnostico_data;
        $this->assertSame('Ordenar el equipo', $datos['reserva']['que_quiere_resolver']);
        $this->assertTrue((bool) $datos['reserva']['acepta_contacto']);
    }

    #[Test]
    public function la_reserva_mueve_la_empresa_a_la_etapa_de_reserva(): void
    {
        [$campania, $entidad, $contacto, $suscriptor, $pipelineId] = $this->escenario();

        PipelineEtapa::create([
            'pipeline_id' => $pipelineId,
            'nombre' => 'Reservó el lugar',
            'orden' => 2,
        ]);

        app(\App\Frio\Services\CrearOportunidadFrioService::class)->crear($entidad, $contacto, $campania);

        $this->postJson('/api/v1/frio/funnel', $this->payload([
            'lead' => [
                'nombre' => 'Carlos Mendoza',
                'empresa' => 'INDUSTRIAS DEL NORTE S.A.S.',
                'email' => 'sst@industriasnorte.com',
                'nit' => '900999888',
            ],
            'datos' => ['origen' => 'reserva-test-liderazgo', 'entry_id' => 901],
        ], 'funnel.reserva_creada'))->assertStatus(200)
            ->assertJsonPath('data.campania', true);

        $etapa = PipelineEtapa::where('pipeline_id', $pipelineId)
            ->where('nombre', 'Reservó el lugar')
            ->first();

        $oportunidad = Oportunidad::where('entidad_id', $entidad->id)
            ->where('pipeline_id', $pipelineId)
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($oportunidad);
        $this->assertSame((int) $etapa->id, (int) $oportunidad->pipeline_etapa_id);

        $this->assertSame(1, FrioEvento::where('suscriptor_id', $suscriptor->id)
            ->where('evento', FrioEvento::AGENDA)->count());

        $suscriptor->refresh();
        $this->assertSame(FrioSuscriptor::AUTORIZACION_AUTORIZADO, $suscriptor->autorizacion_estado);
    }

    #[Test]
    public function una_empresa_fuera_de_la_campana_tambien_se_registra(): void
    {
        // La empresa no esta en ninguna campana: el evento no se descarta, se marca.
        $this->postJson('/api/v1/frio/funnel', $this->payload([
            'lead' => [
                'nombre' => 'Luis tanks',
                'empresa' => 'SIN CAMPANA S.A.S.',
                'email' => 'luis@sincampana.co',
            ],
            'datos' => ['score' => 55],
        ]))->assertStatus(200)
            ->assertJsonPath('data.procesado', true)
            ->assertJsonPath('data.campania', false)
            ->assertJsonPath('data.empresa', 'creada');

        $this->assertNotNull(Entidad::where('nombre', 'SIN CAMPANA S.A.S.')->first());
        $this->assertNotNull(Contacto::whereRaw('LOWER(email_contacto) = ?', ['luis@sincampana.co'])->first());
    }
}
