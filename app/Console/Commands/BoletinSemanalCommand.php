<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioPaso;
use App\Frio\Services\BoletinService;
use Illuminate\Console\Command;

/**
 * Creates the bulletin of the brand.
 *
 * The bulletin is a CAMPAIGN of the same engine: it has its own quota, its
 * own unsubscribe and its own tracking, and its steps are the digests, one
 * per week. The list is its subscribers: nobody is added without having
 * clicked the link of the last cold email.
 *
 * The copy of each digest is DATA (like the copy of the cold campaign):
 * it is edited and approved from the review screen, because what goes out
 * on Friday is decided on Thursday.
 */
class BoletinSemanalCommand extends Command
{
    protected $signature = 'crm:boletin-seed
        {--cuenta= : The id of the mail account that sends it (the first one by default)}
        {--boletin= : The URL where the person lands after clicking (the blog)}
        {--diagnostico= : The landing of the digital diagnostic}
        {--digests= : How many weekly digests to create}';

    protected $description = 'Crea la campana del boletin de la marca: sus digests semanales y su lista';

    public function handle(BoletinService $boletin): int
    {
        $cuenta = FrioCuentaCorreo::query()
            ->when($this->option('cuenta'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->first();

        if ($cuenta === null) {
            $this->error('No hay ninguna cuenta de correo configurada.');

            return self::FAILURE;
        }

        $campania = FrioCampania::where('codigo', BoletinService::CODIGO)->first();
        $creada = $campania === null;

        if ($creada) {
            $campania = FrioCampania::create([
                'nombre' => 'Tecnoinnsoft - Boletin',
                'codigo' => BoletinService::CODIGO,
                'marca' => 'Tecnoinnsoft',
                'dominio' => 'tecnoinnsoft.com',
                'cuenta_correo_id' => $cuenta->id,
                'tope_diario' => 900,
                'activa' => true,
                'diagnostico_url' => $this->option('diagnostico') ?: 'https://tecnoinnsoft.com/test-madurez-digital/',
                'boletin_url' => $this->option('boletin') ?: 'https://tecnoinnsoft.com/blog/',
                'objetivo' => 'Mantener el contacto con las empresas que se apuntaron: un digest por semana con lo que se publica.',
            ]);
        }

        $this->info(($creada ? 'Campana del boletin creada' : 'Campana del boletin ya existia').': '.$campania->codigo);

        $cuantos = (int) ($this->option('digests') ?: BoletinService::DIGESTS);
        $creados = 0;

        for ($i = 1; $i <= $cuantos; $i++) {
            $existe = FrioPaso::where('campania_id', $campania->id)->where('orden', $i)->exists();

            if ($existe) {
                continue;
            }

            FrioPaso::create([
                'campania_id' => $campania->id,
                'orden' => $i,
                'tipo' => FrioPaso::TIPO_COMERCIAL,
                // The first one goes out right away; the others a week
                // apart, counted in WORKING days by the engine.
                'espera_dias' => $i === 1 ? 0 : 7,
                'asunto' => 'Lo que encontramos en las autoevaluaciones de SG-SST',
                'asunto_b' => 'Un caso que se repite en las empresas que autoevaluan su SG-SST',
                'preheader' => 'El boletin de Tecnoinnsoft: lo que vemos en las autoevaluaciones de SG-SST.',
                'cuerpo' => $this->cuerpo(),
                'cta_etiqueta' => 'Ver lo que publicamos',
                'cta_url' => '{{BOLETIN_URL}}',
                'estado' => FrioPaso::ESTADO_APROBADO,
                'activo' => true,
            ]);

            $creados++;
        }

        $this->info("Digests: $creados nuevos | {$cuantos} en total.");
        $this->newLine();
        $this->line('La copy de cada digest se edita y aprueba desde la pantalla de revision,');
        $this->line('igual que la campana en frio: lo que sale el viernes se decide el jueves.');
        $this->newLine();
        $this->line('Quien se apunta: con el clic en el enlace del ultimo correo de la campana en frio.');
        $this->line('La lista: los suscriptores de esta campana.');

        return self::SUCCESS;
    }

    /**
     * The copy of a digest. It is data: the operator writes the real one.
     */
    private function cuerpo(): string
    {
        return <<<'TXT'
        Cordial saludo, {{nombre}}:

        Este es el boletin de Tecnoinnsoft: lo que vamos encontrando en las empresas que hacen su autoevaluacion de estandares minimos SG-SST.

        No es un catalogo de productos ni un aviso. Son cosas que se repiten, con lo que se ve y lo que se puede hacer. Si le sirve, compartalo con quien lleva el tema en su empresa.

        Lo que publicamos esta aqui: {{BOLETIN_URL}}

        Y si algun dia quiere el mapa de la suya, el diagnostico sigue siendo gratis y toma unos veinte minutos: {{DIAGNOSTICO_LINK}}

        Un cordial saludo,

        {{SENDER_NAME}}

        --
        Puede darse de baja de estos mensajes con este enlace: {{UNSUBSCRIBE_LINK}} | Remitente: {{remitente_email}}
        TXT;
    }
}
