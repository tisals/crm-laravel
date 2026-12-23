<?php

namespace Tests\Feature;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Models\Entidad;
use App\Models\Etiqueta;
use App\Models\Permiso;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\CRM\Models\Contacto;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Las etiquetas como forma de SEGMENTAR la base.
 *
 * El correo de la campana pide una sola palabra (Captar, Contestar,
 * Seguimiento o Presupuestos) y el dueno responde por correo. Esa palabra
 * es la unica senal de a que area le duele: si no se puede colocar a
 * mano, la respuesta se pierde y la campana no puede segmentar.
 *
 * Las cuatro areas se siembran solas (para que se puedan colocar desde el
 * primer dia) y se pueden poner y quitar desde la pantalla.
 */
class EtiquetasTest extends TestCase
{
    use RefreshDatabase;

    private function authenticate(): string
    {
        $rol = Rol::create(['nombre' => 'Admin', 'estado' => 'Activo']);
        Permiso::create(['rol_id' => $rol->id, 'vista' => '*']);

        $usuario = Usuario::create([
            'nombre' => 'Admin User',
            'email' => 'admin@test.com',
            'password_hash' => bcrypt('password123'),
            'rol_id' => $rol->id,
            'estado' => 'Activo',
        ]);

        return $usuario->createToken('test-token')->plainTextToken;
    }

    private function contacto(string $email, string $nombre = 'EMPRESA'): Contacto
    {
        $entidad = Entidad::create([
            'tipo_persona' => 'Juridica',
            'tipo_id' => 'NIT',
            'identificacion' => '900'.mt_rand(100000, 999999).'-1',
            'nombre' => $nombre,
            'estado' => 'Prospecto',
            'linea_negocio' => 'Tecnoinnsoft',
        ]);

        return Contacto::create([
            'entidad_id' => $entidad->id,
            'nombres' => 'Ana',
            'apellidos' => 'Restrepo',
            'email_contacto' => $email,
            'estado' => 'Activo',
        ]);
    }

    /**
     * The four areas exist from the first day: the owner can tag a reply
     * without having to create the label first.
     */
    #[Test]
    public function las_cuatro_areas_de_la_campana_estan_sembradas(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $nombres = Etiqueta::whereIn('nombre', ['Captar', 'Contestar', 'Seguimiento', 'Presupuestos'])
            ->where('estado', 'Activo')
            ->pluck('nombre')
            ->all();

        sort($nombres);

        $this->assertSame(['Captar', 'Contestar', 'Presupuestos', 'Seguimiento'], $nombres);
    }

    /**
     * A tag is placed on a contact and taken off again.
     */
    #[Test]
    public function una_etiqueta_se_pone_y_se_quita_de_un_contacto(): void
    {
        $token = $this->authenticate();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $contacto = $this->contacto('captar@ejemplo.com');
        $etiqueta = Etiqueta::where('nombre', 'Contestar')->firstOrFail();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/contacto/'.$contacto->id.'/etiquetas', ['etiqueta_id' => $etiqueta->id])
            ->assertStatus(200);

        $this->assertSame(
            ['Contestar'],
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/contacto/'.$contacto->id)
                ->assertStatus(200)
                ->json('data.etiquetas.*.nombre')
        );

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->deleteJson('/api/v1/contacto/'.$contacto->id.'/etiquetas/'.$etiqueta->id)
            ->assertStatus(200);

        $this->assertSame(
            [],
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/contacto/'.$contacto->id)
                ->assertStatus(200)
                ->json('data.etiquetas.*.nombre')
        );
    }

    /**
     * The segmentation: the contacts can be filtered by the tag.
     */
    #[Test]
    public function los_contactos_se_filtran_por_etiqueta(): void
    {
        $token = $this->authenticate();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $etiqueta = Etiqueta::where('nombre', 'Captar')->firstOrFail();

        $conEtiqueta = $this->contacto('con@ejemplo.com');
        $sinEtiqueta = $this->contacto('sin@ejemplo.com');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/contacto/'.$conEtiqueta->id.'/etiquetas', ['etiqueta_id' => $etiqueta->id])
            ->assertStatus(200);

        $ids = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/contacto?etiqueta='.$etiqueta->nombre)
            ->assertStatus(200)
            ->json('data.data.*.id');

        $this->assertContains($conEtiqueta->id, $ids, 'El contacto etiquetado aparece en el filtro');
        $this->assertNotContains($sinEtiqueta->id, $ids, 'El contacto sin etiqueta no aparece');
    }

    /**
     * And the campaign's audience can be filtered the same way: that is the
     * list from which a segment is picked for the next email.
     */
    #[Test]
    public function los_suscriptores_de_la_campana_se_filtran_por_etiqueta(): void
    {
        $token = $this->authenticate();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $campania = FrioCampania::create([
            'nombre' => 'TIS - Diagnostico digital SG-SST',
            'codigo' => 'TIS',
            'marca' => 'Tecnoinnsoft',
            'dominio' => 'tecnoinnsoft.com',
            'objetivo' => 'Que la empresa se registre al diagnostico.',
            'tope_diario' => 900,
            'activa' => false,
        ]);

        $paso = FrioPaso::create([
            'campania_id' => $campania->id,
            'orden' => 2,
            'tipo' => 'comercial',
            'espera_dias' => 0,
            'asunto' => 'Le cuento un caso',
            'cuerpo' => 'El cuerpo.',
            'estado' => 'aprobado',
        ]);

        $contacto = $this->contacto('susc@ejemplo.com');
        $otro = $this->contacto('otro@ejemplo.com');

        foreach ([$contacto, $otro] as $c) {
            FrioSuscriptor::create([
                'campania_id' => $campania->id,
                'entidad_id' => $c->entidad_id,
                'contacto_id' => $c->id,
                'estado' => FrioSuscriptor::ESTADO_ACTIVO,
                'tipo_destinatario' => 'institucional',
                'base_legal' => 'b2b_institucional',
                'autorizacion_estado' => FrioSuscriptor::AUTORIZACION_NO_REQUERIDA,
                'proximo_paso_id' => $paso->id,
                'proximo_envio_at' => now()->subMinute(),
            ]);
        }

        $etiqueta = Etiqueta::where('nombre', 'Seguimiento')->firstOrFail();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/contacto/'.$contacto->id.'/etiquetas', ['etiqueta_id' => $etiqueta->id])
            ->assertStatus(200);

        $respuesta = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/frio/campanias/'.$campania->id.'/suscriptores?etiqueta='.$etiqueta->nombre)
            ->assertStatus(200);

        $ids = collect($respuesta->json('data.data'))->pluck('id')->all();

        $this->assertCount(1, $ids, 'Solo el suscriptor etiquetado aparece');
        $this->assertSame(
            ['Seguimiento'],
            $respuesta->json('data.data.0.etiquetas.*.nombre'),
            'El suscriptor trae sus etiquetas para que se vean de un vistazo'
        );
    }
}
