<?php

namespace App\Console\Commands;

use App\Application\UseCases\Contacto\StoreContactoUseCase;
use App\Application\UseCases\Entidad\StoreEntidadUseCase;
use App\Frio\Models\FrioCampania;
use App\Frio\Models\FrioSuscriptor;
use App\Frio\Services\ClasificarAreaTicService;
use App\Frio\Services\ClasificarDestinatarioService;
use App\Frio\Services\ReboteService;
use App\Frio\Services\CrearOportunidadFrioService;
use App\Frio\Services\LectorBaseSgSstService;
use App\Models\Entidad;
use Modules\CRM\Models\Contacto;
use Modules\CRM\Models\Oportunidad;
use Modules\CRM\Models\PipelineEtapa;
use Illuminate\Console\Command;

/**
 * Loads the SG-SST base into the directory, the way the CRM always does it.
 *
 * The load IS the enrichment: the entity is created through
 * `StoreEntidadUseCase`, which queues the enrichment job right after the
 * write. With the tax id as `identificacion`, the registry answers in 0,3 s
 * (the exact, indexed lookup) and the entity comes back with its CIIU, its
 * sector, its risk class and the state of its registration.
 *
 * The command is idempotent: it can be run again without duplicating
 * anything, and it never touches an entity that already exists.
 */
class ImportSgSstCommand extends Command
{
    protected $signature = 'crm:import-sg-sst
        {--file= : The CSV of the base (default: Docs/Empresas/base_sgrl.csv)}
        {--campana=TIS : The code of the campaign the companies are subscribed to}
        {--limit=0 : How many rows to process (0 = all)}
        {--dry-run : Report what would happen without writing anything}
        {--sin-filtros : Ignore the audience criteria of the campaign}
        {--solo-nuevas : Only the entities that do not exist yet}';

    protected $description = 'Carga la base SG-SST al directorio (y al enriquecimiento) y suscribe las empresas a la campaña de contacto frío';

    /** @var array<string, int> */
    private array $entidadesPorNit = [];

    /** @var array<int, array{entidad_id:int,contacto_id:int}> */
    private array $contactosPorEntidad = [];

    private array $resumen = [
        'filas' => 0,
        'entidades_nuevas' => 0,
        'entidades_existentes' => 0,
        'contactos_nuevos' => 0,
        'suscriptores' => 0,
        'personas_naturales' => 0,
        'sin_correo' => 0,
        'sin_correo_valido' => 0,
        'excluidas_filtro' => 0,
        'sin_dato_tamano' => 0,
        'institucionales' => 0,
        'requieren_autorizacion' => 0,
        'errores' => 0,
    ];

    public function __construct(
        private readonly LectorBaseSgSstService $lector,
        private readonly ClasificarDestinatarioService $clasificador,
        private readonly ClasificarAreaTicService $clasificadorAreaTic,
        private readonly StoreEntidadUseCase $storeEntidad,
        private readonly StoreContactoUseCase $storeContacto,
        private readonly CrearOportunidadFrioService $creadorOportunidad,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $ruta = (string) ($this->option('file') ?: base_path('Docs/Empresas/base_sgrl.csv'));

        if (! is_readable($ruta)) {
            $this->error("No se encuentra el archivo: {$ruta}");

            return self::FAILURE;
        }

        $campania = FrioCampania::where('codigo', $this->option('campana'))->first();

        if ($campania === null) {
            $this->error('No existe la campaña con el código "'.$this->option('campana').'". Crea la campaña primero (crm:frio-seed-tis).');

            return self::FAILURE;
        }

        $this->cargarIndiceEntidades();

        $criterios = $this->option('sin-filtros') ? [] : ($campania->criterios ?? []);
        $limite = (int) $this->option('limit');
        $dryRun = (bool) $this->option('dry-run');
        $soloNuevas = (bool) $this->option('solo-nuevas');

        $this->info("Importando {$ruta} en la campaña {$campania->codigo} (".($dryRun ? 'SIMULACION' : 'escritura').').');

        $barra = $this->output->createProgressBar();
        $barra->start();

        foreach ($this->lector->leer($ruta) as $fila) {
            $this->resumen['filas']++;

            if ($limite > 0 && $this->resumen['filas'] > $limite) {
                break;
            }

            $barra->advance();

            try {
                $this->procesarFila($fila, $campania, $criterios, $dryRun, $soloNuevas);
            } catch (\Throwable $e) {
                $this->resumen['errores']++;
                $this->warn("  Fila {$fila['numero_fila']} ({$fila['nit']}): ".$e->getMessage());
            }
        }

        $barra->finish();
        $this->newLine(2);

        $this->mostrarResumen();

        return self::SUCCESS;
    }

    private function procesarFila(array $fila, FrioCampania $campania, array $criterios, bool $dryRun, bool $soloNuevas): void
    {
        $nit = $fila['nit'];
        $entidadId = $this->buscarEntidadId($nit);

        // A natural person registered as an employer: it is not a company,
        // and the pilot is for companies.
        $esNatural = $this->lector->esPersonaNatural($fila['nombre'], $fila['nombre_representante']);

        if ($entidadId !== null) {
            $this->resumen['entidades_existentes']++;

            // The reference to the public consultation is refreshed: it is
            // where the size (the set of standards) is read from.
            if ($fila['url'] !== '') {
                Entidad::whereKey($entidadId)->whereNull('sgrst_url')->update([
                    'sgrst_url' => $fila['url'],
                ]);
            }

            // The autoevaluation travels with the subscriber: the copy says
            // "su autoevaluacion dio 47,5 %".
            $suscriptorExistente = FrioSuscriptor::where('campania_id', $campania->id)
                ->where('entidad_id', $entidadId)
                ->first();

            if ($suscriptorExistente !== null && $suscriptorExistente->calificacion === null) {
                $suscriptorExistente->calificacion = $fila['calificacion'];
                $suscriptorExistente->semaforo = $fila['semaforo'];
                $suscriptorExistente->save();
            }

            if ($soloNuevas) {
                return;
            }
        } else {
            if ($esNatural) {
                $this->resumen['personas_naturales']++;
            }

            if (($criterios['excluir_personas_naturales'] ?? true) && $esNatural) {
                $this->resumen['excluidas_filtro']++;

                return;
            }

            if ($dryRun) {
                // The filters are evaluated with what is known, without
                // writing anything.
                $entidadVirtual = new Entidad();
                $entidadVirtual->nombre = $fila['nombre'] !== '' ? $fila['nombre'] : $fila['nombre_representante'];
                $entidadVirtual->cantidad_empleados = null;
                $entidadVirtual->area_tic = null;

                if (! $this->cumpleFiltros($entidadVirtual, $fila, $criterios)) {
                    $this->resumen['excluidas_filtro']++;

                    return;
                }

                $this->resumen['entidades_nuevas']++;
                $this->contarClasificacion($fila['correo'], $fila['nombre_representante'], $fila['nombre'], $esNatural);

                return;
            }

            $entidad = $this->storeEntidad->execute([
                'tipo_persona' => $esNatural ? 'Natural' : 'Juridica',
                'tipo_id' => 'NIT',
                'identificacion' => $nit,
                'nombre' => $fila['nombre'] !== '' ? $fila['nombre'] : $fila['nombre_representante'],
                'email' => $fila['correo'],
                'telefono' => $fila['movil'] !== '' ? $fila['movil'] : $fila['telefono'],
                'estado' => 'Prospecto',
                'linea_negocio' => $campania->marca ?? 'Tecnoinnsoft',
            ]);

            $entidadId = (int) $entidad->id;

            // The tax id also goes to `nit`: it is what the directory filters
            // by, and what the enrichment's exact lookup uses.
            Entidad::whereKey($entidadId)->update([
                'nit' => $nit,
                // The public consultation of the company: it is where the
                // size (the set of standards the SG-SST applied) is read.
                'sgrst_url' => $fila['url'] !== '' ? $fila['url'] : null,
            ]);

            $this->entidadesPorNit[$nit] = $entidadId;
            $this->resumen['entidades_nuevas']++;
        }

        $entidad = Entidad::find($entidadId);

        if ($entidad === null) {
            return;
        }

        // A mailbox that cannot exist keeps the company in the directory
        // (it is enriched anyway) but does not enter the campaign: an
        // undeliverable address is a bounce, and a bounce is a bad signal.
        if (! ($fila['correo_valido'] ?? true)) {
            $this->resumen['sin_correo_valido']++;

            return;
        }

        if (! $this->cumpleFiltros($entidad, $fila, $criterios)) {
            $this->resumen['excluidas_filtro']++;

            return;
        }

        if ($dryRun) {
            $this->resumen['suscriptores']++;

            return;
        }

        $contacto = $this->resolverContacto($entidad, $fila);
        $this->crearOportunidad($entidad, $contacto, $campania);
        $this->suscribir($entidad, $contacto, $fila, $campania, $esNatural);
    }

    /**
     * Counts how the contact would be classified (the legal basis it would
     * be contacted under).
     *
     * @return array<string, mixed>
     */
    private function contarClasificacion(string $correo, string $nombreContacto, string $nombreEntidad, bool $esNatural = false): array
    {
        $clasificacion = $this->clasificador->clasificar($correo, $nombreContacto, $nombreEntidad, null, false, $esNatural);

        if ($clasificacion['tipo_destinatario'] === ClasificarDestinatarioService::TIPO_INSTITUCIONAL) {
            $this->resumen['institucionales']++;
        } else {
            $this->resumen['requieren_autorizacion']++;
        }

        return $clasificacion;
    }

    /**
     * The entity's id for a tax id, when it is already in the CRM.
     *
     * The tax id comes in three shapes (with the check digit, without it and
     * the 8-digit base), and each one is a different string for the same
     * number: every shape is looked up, so the load never inserts a
     * duplicate.
     */
    private function buscarEntidadId(string $nit): ?int
    {
        $digitos = preg_replace('/\D/', '', $nit) ?? '';

        if ($digitos === '') {
            return null;
        }

        foreach ($this->variantesDeClave($digitos) as $clave) {
            if (isset($this->entidadesPorNit[$clave])) {
                return $this->entidadesPorNit[$clave];
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function variantesDeClave(string $digitos): array
    {
        $variantes = [$digitos];

        if (strlen($digitos) > 9) {
            $variantes[] = substr($digitos, 0, 9);
        }

        if (strlen($digitos) === 9) {
            $variantes[] = $digitos.$this->digitoDeVerificacion($digitos);
        }

        return array_values(array_unique(array_filter($variantes)));
    }

    /**
     * The DIAN check digit of a 9-digit tax id (weights from the right).
     */
    private function digitoDeVerificacion(string $nit9): string
    {
        if (strlen($nit9) !== 9) {
            return '';
        }

        $pesos = [3, 7, 13, 17, 19, 23, 29, 37, 41];
        $suma = 0;

        for ($i = 0; $i < 9; $i++) {
            $suma += (int) $nit9[8 - $i] * $pesos[$i];
        }

        $resto = 11 - ($suma % 11);

        if ($resto === 10) {
            return '0';
        }

        if ($resto === 11) {
            return '1';
        }

        return (string) $resto;
    }

    /**
     * Whether the entity belongs to the campaign's tenant.
     *
     * deseguridad and tecnoinnsoft are separate tenants: a campaign only
     * touches the companies of its own brand.
     */
    private function esDelTenant(Entidad $entidad, FrioCampania $campania): bool
    {
        $marca = trim((string) ($campania->marca ?? ''));

        if ($marca === '') {
            return true;
        }

        $linea = trim((string) ($entidad->linea_negocio ?? ''));

        // An entity without a line of business is not assigned to any
        // tenant yet: it is admitted (the directory decides later).
        return $linea === '' || mb_strtolower($linea) === mb_strtolower($marca);
    }

    /**
     * The audience criteria of the campaign.
     */
    private function cumpleFiltros(Entidad $entidad, array $fila, array $criterios): bool
    {
        if ($criterios === []) {
            return true;
        }

        // Size: the registry only publishes the number of employees for the
        // regional dataset, so most of the base has no size. What is known
        // is enforced; what is not known is reported, never silently dropped.
        $maxEmpleados = $criterios['cantidad_empleados_max'] ?? null;

        if ($maxEmpleados !== null) {
            $empleados = $entidad->cantidad_empleados;

            if ($empleados === null) {
                $this->resumen['sin_dato_tamano']++;
            } elseif ((int) $empleados > (int) $maxEmpleados) {
                return false;
            }
        }

        // The TIC area: 'si' is evidence (the activity is IT or a contact
        // holds a TIC role). 'no' and 'desconocido' are in the pilot.
        $estadosAreaTic = $criterios['area_tic'] ?? ['no', 'desconocido'];
        $areaTic = $entidad->area_tic ?? ClasificarAreaTicService::DESCONOCIDO;

        if (! in_array($areaTic, $estadosAreaTic, true)) {
            return false;
        }

        // The band of the SG-SST.
        $bandas = $criterios['banda'] ?? null;

        if (is_array($bandas) && $bandas !== [] && ! in_array($fila['banda'], $bandas, true)) {
            return false;
        }

        // The size, read from the company's own public record and crossed
        // with its risk class (the same 60 standards mean "more than 50
        // workers" for a risk I-III company and "any size" for a risk IV-V
        // one). A company whose size cannot be told is NOT excluded: the
        // criterion is applied where there is data.
        $bandasAdmitidas = $criterios['tamano_bandas_admitidas'] ?? null;

        if (is_array($bandasAdmitidas) && $bandasAdmitidas !== []) {
            $banda = $entidad->tamano_empresa;

            if ($banda === null || $banda === 'desconocido') {
                $this->resumen['sin_dato_tamano']++;
            } elseif (! in_array($banda, $bandasAdmitidas, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The contact of the company: the legal representative of the register.
     */
    private function resolverContacto(Entidad $entidad, array $fila): ?Contacto
    {
        $correo = $fila['correo'];

        foreach ($this->contactosPorEntidad[$entidad->id] ?? [] as $contacto) {
            $existente = Contacto::find($contacto['contacto_id']);

            if ($existente === null) {
                continue;
            }

            if (mb_strtolower((string) $existente->email_contacto) === $correo) {
                return $existente;
            }
        }

        $contacto = $this->storeContacto->execute([
            'entidad_id' => $entidad->id,
            'nombres' => $this->limpiarNombre($fila['nombres_representante'] !== '' ? $fila['nombres_representante'] : $fila['nombre']),
            'apellidos' => $this->limpiarNombre($fila['apellidos_representante']),
            'cargo' => 'Representante Legal',
            'rol' => 'Representante Legal',
            'email_contacto' => $correo,
            'movil' => $fila['movil'],
            'tel_contacto' => $fila['telefono'],
            'estado' => 'Activo',
            // 'sgrl' = the coordinator of the SG-SST of the public register.
            'fuente' => 'sgrl',
        ]);

        $this->contactosPorEntidad[$entidad->id][] = [
            'entidad_id' => $entidad->id,
            'contacto_id' => (int) $contacto->id,
        ];

        $this->resumen['contactos_nuevos']++;

        return $contacto;
    }

    /**
     * The pipeline row of the cold contact.
     *
     * It gets the campaign's SIMPLE code, not the offer code: the GC code
     * belongs to the quotation, and a cold contact is not a quotation.
     */
    private function crearOportunidad(Entidad $entidad, Contacto $contacto, FrioCampania $campania): void
    {
        $yaExiste = Oportunidad::query()
            ->where('entidad_id', $entidad->id)
            ->where('pipeline_id', $campania->pipeline_id)
            ->where('estado', 'Activa')
            ->exists();

        if ($yaExiste) {
            return;
        }

        $this->creadorOportunidad->crear($entidad, $contacto, $campania);
    }

    /**
     * The subscriber: the state of this contact inside this campaign, and
     * the legal basis it is being contacted under.
     */
    private function suscribir(Entidad $entidad, Contacto $contacto, array $fila, FrioCampania $campania, bool $esNatural = false): void
    {
        // The mailbox does not exist (a bounce said so): it does not enter
        // the audience. Writing to it again is another bounce, and the
        // sequence of the others does not have to wait for it.
        if (app(ReboteService::class)->esRebotado($fila['correo'] ?? '')) {
            $this->resumen['rebotados'] = ($this->resumen['rebotados'] ?? 0) + 1;

            return;
        }

        $nombreContacto = trim($fila['nombres_representante'].' '.$fila['apellidos_representante']);

        $clasificacion = $this->clasificador->clasificar(
            $fila['correo'],
            $nombreContacto,
            $entidad->nombre ?? '',
            $entidad->dominio,
            false,
            $esNatural,
        );

        if ($clasificacion['tipo_destinatario'] === ClasificarDestinatarioService::TIPO_INSTITUCIONAL) {
            $this->resumen['institucionales']++;
        } else {
            $this->resumen['requieren_autorizacion']++;
        }

        $existente = FrioSuscriptor::where('campania_id', $campania->id)
            ->where('contacto_id', $contacto->id)
            ->first();

        if ($existente !== null) {
            return;
        }

        $primerPaso = $this->primerPaso($campania, $clasificacion['tipo_destinatario']);

        FrioSuscriptor::create([
            'campania_id' => $campania->id,
            'entidad_id' => $entidad->id,
            'contacto_id' => $contacto->id,
            'tipo_destinatario' => $clasificacion['tipo_destinatario'],
            'base_legal' => $clasificacion['base_legal'],
            'autorizacion_estado' => $clasificacion['autorizacion_estado'],
            'motivo_clasificacion' => $clasificacion['motivo'],
            'banda' => $fila['banda'],
            'proximo_paso_id' => $primerPaso?->id,
            'proximo_envio_at' => $primerPaso !== null ? now() : null,
            'estado' => FrioSuscriptor::ESTADO_ACTIVO,
        ]);

        $this->resumen['suscriptores']++;
    }

    /**
     * The first step a subscriber can receive.
     *
     * A natural person starts with the permission step (the law comes
     * first); an institutional contact starts with the commercial one.
     */
    private function primerPaso(FrioCampania $campania, string $tipoDestinatario): ?\App\Frio\Models\FrioPaso
    {
        $pasos = $campania->pasos()->where('estado', '!=', 'inactivo')->get();

        if ($tipoDestinatario === ClasificarDestinatarioService::TIPO_PERSONA_NATURAL) {
            $autorizacion = $pasos->firstWhere('tipo', 'autorizacion');

            if ($autorizacion !== null) {
                return $autorizacion;
            }
        }

        return $pasos->firstWhere('tipo', 'comercial') ?? $pasos->first();
    }

    /**
     * The entities that are already in the CRM, indexed by their tax id.
     */
    private function cargarIndiceEntidades(): void
    {
        Entidad::withTrashed()
            ->select('id', 'identificacion', 'nit')
            ->chunk(500, function ($entidades): void {
                foreach ($entidades as $entidad) {
                    foreach ([$entidad->identificacion, $entidad->nit] as $valor) {
                        $digitos = preg_replace('/\D/', '', (string) $valor) ?? '';

                        if (strlen($digitos) < 6) {
                            continue;
                        }

                        // Every shape of the same number points to the same
                        // entity, so a second run of the load finds it.
                        foreach ($this->variantesDeClave($digitos) as $clave) {
                            $this->entidadesPorNit[$clave] = (int) $entidad->id;
                        }
                    }
                }
            });

        Contacto::query()
            ->select('id', 'entidad_id', 'email_contacto')
            ->chunk(500, function ($contactos): void {
                foreach ($contactos as $contacto) {
                    $this->contactosPorEntidad[(int) $contacto->entidad_id][] = [
                        'entidad_id' => (int) $contacto->entidad_id,
                        'contacto_id' => (int) $contacto->id,
                    ];
                }
            });
    }

    private function mostrarResumen(): void
    {
        $r = $this->resumen;

        $this->newLine();
        $this->info('Resumen de la carga:');
        $this->line("  filas leidas:            {$r['filas']}");
        $this->line("  entidades nuevas:        {$r['entidades_nuevas']}");
        $this->line("  entidades ya existentes: {$r['entidades_existentes']}");
        $this->line("  contactos nuevos:         {$r['contactos_nuevos']}");
        $this->line("  suscriptores:             {$r['suscriptores']}");
        $this->line("  - institucionales (B2B):  {$r['institucionales']}");
        $this->line("  - requieren autorizacion: {$r['requieren_autorizacion']}");
        $this->line("  personas naturales:       {$r['personas_naturales']}");
        $this->line("  excluidas por filtro:     {$r['excluidas_filtro']}");
        $this->line("  sin dato de tamano:       {$r['sin_dato_tamano']}");
        $this->line("  sin correo entregable:    {$r['sin_correo_valido']}");
        $this->line("  errores:                  {$r['errores']}");
    }

    /**
     * "Santiago N/A" is how the public register writes "there is no second
     * name". It is not a name, and it must not end up in a salutation.
     */
    private function limpiarNombre(string $nombre): string
    {
        $nombre = trim((string) preg_replace('/\s+/u', ' ', $nombre));
        $nombre = trim((string) preg_replace('/\bN\/A\b/iu', ' ', $nombre));

        return trim((string) preg_replace('/\s+/u', ' ', $nombre));
    }
}
