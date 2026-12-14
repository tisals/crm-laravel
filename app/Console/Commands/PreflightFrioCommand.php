<?php

namespace App\Console\Commands;

use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioCuentaCorreo;
use App\Frio\Models\FrioEvento;
use App\Frio\Models\FrioPaso;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\LatidoMotorFrio;
use App\Frio\Services\PlanificadorEnviosService;
use App\Frio\Services\ResolverPlantillasService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The pre-flight of a cold campaign: everything checked BEFORE sending.
 *
 * The pilot of December taught the hard way: the campaign sent 194 emails
 * in four days and measured NOTHING. Not because nobody opened them, but
 * because the links of measurement pointed to a route that does not exist,
 * and the connector of the tunnel was down, so the site could not reach the
 * CRM either. The instrument was disconnected and nobody noticed, because
 * "sent" looked like "working".
 *
 * So before a campaign goes out, everything that has to answer is asked:
 *
 *   1. Does the TRACKING answer from the internet? (the opens, the clicks
 *      and the unsubscribe depend on it)
 *   2. Does the FUNNEL answer? (the registrations depend on it: without
 *      it the emails point to a form that saves nothing)
 *   3. Does the MAIL account work?
 *   4. Is the campaign armed (active, steps approved, window, quota)?
 *   5. Is the AUDIENCE sound (valid emails, no dead mailboxes, no
 *      duplicated address)?
 *   6. Is the COPY complete (no empty placeholder, no broken link)?
 *   7. Is the ENGINE alive (it leaves a heartbeat on every round)?
 *   8. Is the engine SENDING what it should be sending right now (only
 *      when the campaign is inside its window and has somebody to send to)?
 *
 * The command exits with an error when something is not right: a campaign
 * that goes out without a working instrument is a campaign whose results
 * cannot be known.
 */
class PreflightFrioCommand extends Command
{
    protected $signature = 'crm:frio-preflight
        {--campana= : The code of the campaign to check (the active ones by default)}
        {--omitir-publico : Do not check the internet round-trips (offline runs)}';

    /**
     * How many minutes without a sign of life are too many.
     *
     * The engine runs every minute, so five minutes is five missed rounds:
     * enough margin for a slow round, short enough to notice a dead one.
     */
    private const MINUTOS_LATIDO = 5;

    /**
     * How many minutes a send can be old while the engine is still
     * considered to be sending.
     *
     * The sends leave one every ~32 seconds inside the window, so fifteen
     * minutes is a very generous margin.
     */
    private const MINUTOS_ENVIO = 15;

    public function __construct(
        private readonly LatidoMotorFrio $latido,
        private readonly PlanificadorEnviosService $planificador,
    ) {
        parent::__construct();
    }

    protected $description = 'Comprueba que TODO este listo antes de una campana de contacto frio: medicion, funnel, correo, campana, audiencia, copy y motor';

    public function handle(ResolverPlantillasService $resolver): int
    {
        $campanas = $this->campanas();

        if ($campanas->isEmpty()) {
            $this->error('No hay ninguna campana de contacto frio para revisar.');

            return self::FAILURE;
        }

        $fallos = 0;

        foreach ($campanas as $campania) {
            $this->newLine();
            $this->info("=== {$campania->codigo} ({$campania->nombre}) ===");

            foreach ($this->comprobaciones($campania, $resolver) as $comprobacion) {
                if ($comprobacion['ok']) {
                    $this->line('  <fg=green>OK  </> '.$comprobacion['texto']);
                } else {
                    $fallos++;
                    $this->line('  <fg=red>FALLA</> '.$comprobacion['texto']);
                }
            }
        }

        $this->newLine();

        if ($fallos > 0) {
            $this->error("$fallos comprobacion(es) fallaron. NO mandar la campana todavia.");

            return self::FAILURE;
        }

        $this->info('Todo listo. Se puede mandar.');

        return self::SUCCESS;
    }

    /**
     * The campaigns to check.
     *
     * @return \Illuminate\Support\Collection<int, FrioCampania>
     */
    private function campanas()
    {
        $codigo = trim((string) $this->option('campana'));

        if ($codigo !== '') {
            return FrioCampania::where('codigo', $codigo)->get();
        }

        return FrioCampania::whereIn('codigo', ['TIS', 'TIS-PILOTO'])->get();
    }

    /**
     * @return array<int, array{ok: bool, texto: string}>
     */
    private function comprobaciones(FrioCampania $campania, ResolverPlantillasService $resolver): array
    {
        $comprobaciones = [];

        if (! $this->option('omitir-publico')) {
            $comprobaciones[] = $this->medicionPublica();
            $comprobaciones[] = $this->funnelPublico();
        }

        $comprobaciones[] = $this->correo($campania);
        $comprobaciones[] = $this->campanaArmada($campania);
        $comprobaciones[] = $this->audiencia($campania);
        $comprobaciones[] = $this->copy($campania, $resolver);
        $comprobaciones[] = $this->motor();
        $comprobaciones[] = $this->enviosRecientes($campania);

        return $comprobaciones;
    }

    /**
     * The measurement answers from the internet.
     *
     * An invalid token has to answer with the tracker's own JSON ("Token
     * invalido"). An empty 404 means the route does not exist: the emails
     * would go out with links that go nowhere and nothing would be counted.
     *
     * The User-Agent is a browser's on purpose: Cloudflare's bot fight
     * answers 1010 (or hangs) to a request that does not look like a
     * browser, and that would make this check lie about a route that works
     * perfectly for the people who open the emails.
     */
    private function medicionPublica(): array
    {
        $base = trim((string) (config('frio.tracking_base') ?: ''));

        if ($base === '') {
            return ['ok' => false, 'texto' => 'No hay URL publica de medicion (FRIO_TRACKING_BASE vacio): los links del correo darian 404.'];
        }

        try {
            $r = Http::timeout(25)
                ->withHeaders(['User-Agent' => $this->navegador(), 'Accept' => 'application/json'])
                ->get($base.'/token-que-no-existe');
        } catch (\Throwable $e) {
            return ['ok' => false, 'texto' => 'La medicion publica no responde: '.$e->getMessage()];
        }

        $json = $r->json();
        $ok = $r->status() === 404 && is_array($json) && isset($json['error']);

        if (! $ok) {
            return ['ok' => false, 'texto' => "La medicion publica no responde como el tracker (HTTP {$r->status()}): la ruta no llega al CRM o Cloudflare la esta bloqueando."];
        }

        // Y el pixel: es lo que cuenta las aperturas.
        try {
            $p = Http::timeout(25)
                ->withHeaders(['User-Agent' => $this->navegador(), 'Accept' => 'image/gif'])
                ->get($base.'/token-que-no-existe.gif');
            $pixelOk = $p->status() === 200 && str_contains((string) $p->header('Content-Type'), 'image');
        } catch (\Throwable $e) {
            $pixelOk = false;
        }

        if (! $pixelOk) {
            return ['ok' => false, 'texto' => 'El pixel de la apertura no responde (no se van a contar las aperturas).'];
        }

        return ['ok' => true, 'texto' => 'La medicion publica responde (tracker y pixel). Las aperturas, los clics y las bajas se van a contar.'];
    }

    /**
     * The User-Agent of a browser.
     *
     * Cloudflare's bot fight answers 1010 to a request that does not look
     * like a browser: la comprobacion diria que la ruta no funciona
     * cuando si funciona, y los correos van a un sitio donde la
     * gente abre los correos con un navegador de verdad.
     */
    private function navegador(): string
    {
        return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
    }

    /**
     * The funnel answers: the form of the diagnostic saves something.
     */
    private function funnelPublico(): array
    {
        $url = 'https://mercury.tecnoinnsoft.com/api/v1/webhook/wordpress';

        try {
            $r = Http::timeout(20)->acceptJson()->post($url, []);
        } catch (\Throwable $e) {
            return ['ok' => false, 'texto' => 'El funnel publico no responde: '.$e->getMessage()];
        }

        // 422 = llego y valido lo que le mandaron (un payload vacio es
        // invalido). 405 = llego pero es solo POST. Cualquiera de los dos
        // dice que el camino existe.
        $ok = in_array($r->status(), [405, 422], true);

        if (! $ok) {
            return ['ok' => false, 'texto' => "El funnel publico respondio HTTP {$r->status()}: el formulario del diagnostico no esta llegando al CRM."];
        }

        return ['ok' => true, 'texto' => 'El funnel publico responde: el formulario del diagnostico llega al CRM.'];
    }

    /**
     * The mail account works.
     */
    private function correo(FrioCampania $campania): array
    {
        $cuenta = $campania->cuentaCorreo;

        if ($cuenta === null) {
            return ['ok' => false, 'texto' => 'La campana no tiene cuenta de correo.'];
        }

        if (! $cuenta->activa) {
            return ['ok' => false, 'texto' => 'La cuenta de correo esta inactiva.'];
        }

        try {
            $clave = $cuenta->clave();
        } catch (\Throwable $e) {
            return ['ok' => false, 'texto' => 'No se puede leer la clave de la cuenta: '.$e->getMessage()];
        }

        if ($clave === '' || $clave === null) {
            return ['ok' => false, 'texto' => 'La cuenta no tiene clave guardada.'];
        }

        // El servidor responde (sin enviar nada).
        $conexion = @fsockopen($cuenta->host, (int) $cuenta->puerto, $errno, $errstr, 10);

        if ($conexion === false) {
            return ['ok' => false, 'texto' => "El servidor de correo ({$cuenta->host}:{$cuenta->puerto}) no acepta conexiones: {$errstr}."];
        }

        fclose($conexion);

        return ['ok' => true, 'texto' => "La cuenta de correo responde ({$cuenta->host}:{$cuenta->puerto}, {$cuenta->usuario})."];
    }

    /**
     * The campaign is armed.
     */
    private function campanaArmada(FrioCampania $campania): array
    {
        if (! $campania->activa) {
            return ['ok' => false, 'texto' => 'La campana esta INACTIVA: no sale nada.'];
        }

        $pasos = FrioPaso::where('campania_id', $campania->id)->orderBy('orden')->get();

        if ($pasos->isEmpty()) {
            return ['ok' => false, 'texto' => 'La campana no tiene pasos.'];
        }

        $sinAprobar = $pasos->filter(fn ($p) => $p->estado !== FrioPaso::ESTADO_APROBADO)->count();

        if ($sinAprobar > 0) {
            return ['ok' => false, 'texto' => "{$sinAprobar} paso(s) sin aprobar: lo que no se aprueba, no se manda."];
        }

        $cuenta = $campania->cuentaCorreo;

        if ($cuenta === null) {
            return ['ok' => false, 'texto' => 'La campana no tiene cuenta de correo.'];
        }

        $detalle = sprintf(
            'jornada %d:%02d-%d:%02d, tope %d/dia, %d paso(s) aprobados',
            (int) $cuenta->jornada_inicio,
            (int) $cuenta->jornada_inicio_min,
            (int) $cuenta->jornada_fin,
            (int) $cuenta->jornada_fin_min,
            (int) $cuenta->tope_diario,
            $pasos->count(),
        );

        return ['ok' => true, 'texto' => 'La campana esta armada ('.$detalle.').'];
    }

    /**
     * The audience is sound.
     */
    private function audiencia(FrioCampania $campania): array
    {
        $suscriptores = FrioSuscriptor::where('campania_id', $campania->id)->get();

        if ($suscriptores->isEmpty()) {
            return ['ok' => false, 'texto' => 'La campana no tiene suscriptores.'];
        }

        $ids = $suscriptores->pluck('contacto_id')->all();

        $correos = \Illuminate\Support\Facades\DB::table('contacto')
            ->whereIn('id', $ids)
            ->whereNotNull('email_contacto')
            ->where('email_contacto', '<>', '')
            ->pluck('email_contacto')
            ->map(fn ($e) => strtolower(trim((string) $e)))
            ->all();

        $sinCorreo = $suscriptores->count() - count(array_unique(array_filter($correos)));

        if ($sinCorreo > 0) {
            return ['ok' => false, 'texto' => "{$sinCorreo} suscriptor(es) sin direccion de correo: no les va a llegar nada."];
        }

        // La misma direccion en dos empresas: el rebote de una mata a las dos.
        $repetidos = array_filter(array_count_values($correos), fn ($n) => $n > 1);

        if ($repetidos !== []) {
            return ['ok' => false, 'texto' => count($repetidos).' direccion(es) estan repetidas en mas de una empresa: un rebote las afecta a todas.'];
        }

        // Las direcciones muertas que quedan en la lista (las que ya estan
        // excluidas por el rebote van justamente excluidas: ese es el
        // trabajo del rebote, no un problema de la lista).
        $muertas = \Illuminate\Support\Facades\DB::table('email_rebote')->pluck('email')->all();
        $excluidas = $suscriptores->where('excluido', true)->pluck('contacto_id')->all();

        $enLaLista = 0;
        $correosVivos = \Illuminate\Support\Facades\DB::table('contacto')
            ->whereIn('id', $ids)
            ->whereNotIn('id', $excluidas)
            ->pluck('email_contacto')
            ->map(fn ($e) => strtolower(trim((string) $e)))
            ->all();

        $enLaLista = count(array_intersect($correosVivos, array_map('strtolower', $muertas)));

        if ($enLaLista > 0) {
            return ['ok' => false, 'texto' => $enLaLista.' direccion(es) de la lista ya rebotaron y NO estan excluidas: no hay que mandarlas.'];
        }

        $excluidos = $suscriptores->where('excluido', true)->count();

        return ['ok' => true, 'texto' => sprintf(
            'La audiencia esta sana: %d suscriptor(es), %d direccion(es) distintas, %d excluido(s) por rebote.',
            $suscriptores->count(),
            count(array_unique($correos)),
            $excluidos,
        )];
    }

    /**
     * The copy is complete.
     */
    private function copy(FrioCampania $campania, ResolverPlantillasService $resolver): array
    {
        $pasos = FrioPaso::where('campania_id', $campania->id)->where('estado', FrioPaso::ESTADO_APROBADO)->orderBy('orden')->get();

        $suscriptor = FrioSuscriptor::where('campania_id', $campania->id)->first();

        if ($suscriptor === null) {
            return ['ok' => false, 'texto' => 'No hay suscriptores para probar la copy.'];
        }

        foreach ($pasos as $paso) {
            $contenido = $resolver->resolver($paso, $suscriptor, $campania);

            if ($contenido['placeholders_vacios'] !== []) {
                return ['ok' => false, 'texto' => 'El paso '.$paso->orden.' tiene placeholders sin resolver ('.implode(', ', $contenido['placeholders_vacios']).').'];
            }

            // Los links del cuerpo: tienen que ser URLs de verdad.
            preg_match_all('#https?://[^\s<>"]+#', $contenido['cuerpo'], $coincidencias);

            foreach ($coincidencias[0] as $link) {
                if (! preg_match('#^https://tecnoinnsoft\.com/test-madurez-digital/?$#', $link)
                    && ! str_contains($link, '/frio/tracking/')
                    && ! str_contains($link, 'tecnoinnsoft.com')) {
                    return ['ok' => false, 'texto' => 'El paso '.$paso->orden.' tiene un link raro: '.$link];
                }
            }
        }

        return ['ok' => true, 'texto' => 'La copy esta completa: '.$pasos->count().' paso(s) sin placeholders vacios ni links raros.'];
    }

    /**
     * The engine is alive.
     *
     * The proof is the HEARTBEAT the engine leaves on every round (it runs
     * every minute), NOT the age of the last email: that one proves that a
     * MAIL went out, not that the engine is running. A campaign that has
     * not started yet has no recent email and the engine can be perfectly
     * alive, and the gate said "the engine is not running" with the engine
     * running: that blocked the send of Monday.
     */
    private function motor(): array
    {
        $minutos = $this->latido->minutosSinLatido();

        if ($minutos === null) {
            return ['ok' => false, 'texto' => 'El motor no ha dado ninguna señal de vida: el planificador no lo esta corriendo.'];
        }

        if ($minutos > self::MINUTOS_LATIDO) {
            return ['ok' => false, 'texto' => 'El motor no da señales de vida desde hace '.$minutos.' minutos: el planificador no lo esta corriendo.'];
        }

        return ['ok' => true, 'texto' => 'El motor esta vivo (ultimo latido hace '.$minutos.' min).'];
    }

    /**
     * The engine is sending what it should be sending.
     *
     * This one only applies when the campaign SHOULD be sending right now:
     * inside the window, on a business day, with the turn of its account
     * and somebody to send to. Outside of that there is nothing to send,
     * and the age of the last email says nothing about the engine.
     */
    private function enviosRecientes(FrioCampania $campania): array
    {
        $cuenta = $campania->cuentaCorreo;

        if ($cuenta === null) {
            return ['ok' => true, 'texto' => 'La campana no tiene cuenta de correo: no hay envios que medir.'];
        }

        if (! $this->deberiaEnviarAhora($campania, $cuenta)) {
            return ['ok' => true, 'texto' => 'Ahora no hay nada que enviar: no se exige ningun envio reciente.'];
        }

        $ultimo = FrioEvento::where('evento', FrioEvento::CORREO_ENVIADO)
            ->where('campania_id', $campania->id)
            ->orderByDesc('ts')
            ->first();

        if ($ultimo === null) {
            return ['ok' => false, 'texto' => 'La campana deberia estar enviando ahora y no ha enviado ni un correo: el motor no esta sacando trabajo.'];
        }

        // The `ts` of the event is written with the NOW OF THE APP (the
        // local hour of Bogota) and the database keeps it as it is.
        // Reading it back through the model shifts it five hours (the
        // connection reads UTC), and the gate said "the last send was 154
        // minutes ago" when it was 94.
        $ultimoEnvio = Carbon::parse($ultimo->getRawOriginal('ts'));

        $minutos = (int) floor(abs($ultimoEnvio->diffInMinutes(now())));

        if ($minutos > self::MINUTOS_ENVIO) {
            return ['ok' => false, 'texto' => 'La campana deberia estar enviando ahora y el ultimo envio fue hace '.$minutos.' minutos.'];
        }

        return ['ok' => true, 'texto' => 'La campana esta enviando (ultimo envio hace '.$minutos.' min).'];
    }

    /**
     * Whether the campaign has to be sending at this very moment.
     *
     * It reuses the rules of the engine (the same service that picks the
     * emails), so the gate cannot disagree with the engine about what
     * "now" means.
     */
    private function deberiaEnviarAhora(FrioCampania $campania, FrioCuentaCorreo $cuenta): bool
    {
        // The rotation: with more than one account each one sends on its
        // own days, and today may not be the turn of this one.
        $totalCuentas = FrioCampania::where('activa', true)
            ->with('cuentaCorreo')
            ->get()
            ->pluck('cuentaCorreo')
            ->filter()
            ->unique('id')
            ->count();

        if (! $this->planificador->laCuentaMandaHoy($cuenta, $totalCuentas)) {
            return false;
        }

        // The window: outside it (and on Saturdays, Sundays and holidays)
        // nothing goes out.
        if (! $this->planificador->dentroDeLaJornada($cuenta)) {
            return false;
        }

        // The rate: at the beginning of the window there is no allowance
        // yet, so nothing has to go out.
        if ($this->planificador->permitidosAhora($cuenta) - $this->planificador->cuotaUsada($cuenta) <= 0) {
            return false;
        }

        // Somebody to send to.
        return $this->planificador->elegibles($campania, 1)->isNotEmpty();
    }
}
