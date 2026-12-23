<?php

namespace App\Empresas\Infrastructure\Persistence;

use App\Empresas\Domain\Entities\EmpresaEnriquecida;
use App\Empresas\Domain\Ports\EnriquecimientoRepository;
use App\Models\Contacto;
use App\Models\Entidad;
use App\Models\Persona;

/**
 * PR3 of `complementar-entidad` — Eloquent implementation of the
 * `EnriquecimientoRepository` port.
 *
 * The enrichment completes the entity's OWN columns: the company's tax id,
 * its CIIU codes, its risk class and its economic sector live in `entidad`
 * next to the fields the front already reads. There is no annex table.
 *
 * The columns are assigned one by one (not with `fill()`) so the mass
 * assignment guard keeps them out of reach of a generic `PUT /entidad/{id}`.
 */
class EloquentEnriquecimientoRepository implements EnriquecimientoRepository
{
    /**
     * The cargo the legal representative carries in the contact list.
     */
    private const CARGO_REPRESENTANTE = 'Representante Legal';

    public function upsert(int $entidadId, EmpresaEnriquecida $data): void
    {
        $entidad = Entidad::find($entidadId);

        if ($entidad === null) {
            return;
        }

        $entidad->nit = $data->nit;

        // The NIT the CRM SHOWS (and validates) is `identificacion`, not
        // `nit`: the enrichment was writing the number where nobody reads
        // it, so the owner had to type it by hand in every company.
        //
        // When the registry resolves a NIT and the entity carries none, the
        // company gets it. An identification that already exists is NOT
        // touched: it may be another company's number, and the unique index
        // would reject it anyway.
        //
        // The identification is unique, so a NIT that already belongs to
        // another entity is left out: those two entities are a homonymy,
        // and the merge is what resolves it.
        $nit = trim((string) $data->nit);

        if ($nit !== '' && blank($entidad->identificacion) && $this->identificacionLibre($nit, $entidad->id)) {
            $entidad->identificacion = $nit;

            if (blank($entidad->tipo_id)) {
                $entidad->tipo_id = 'NIT';
            }
        }
        $entidad->ciiu_codigo = $data->ciiu_codigo;
        $entidad->ciiu_codigos = $data->ciiu_codigos;
        $entidad->clase_riesgo_ul_num = $data->clase_riesgo_num;
        $entidad->clase_riesgo_ul_desc = $data->clase_riesgo_desc;
        $entidad->sector_economico = $data->sector_economico;
        $entidad->camara_comercio = $data->camara_comercio;
        $entidad->matricula = $data->matricula;
        $entidad->sigla = $data->sigla;
        $entidad->tipo_sociedad = $data->tipo_sociedad;
        $entidad->organizacion_juridica = $data->organizacion_juridica;
        $entidad->fuente_enriquecimiento = $data->fuente_origen;
        $entidad->estado_registro = $data->estado_registro;
        $entidad->enriquecido_at = $data->enriquecido_at;
        $entidad->enrichment_status = 'enriched';
        // The homonimia list is resolved: it must not outlive the pick.
        $entidad->candidatos_json = null;

        // The headcount only exists for a regional source; a zero means
        // "unknown", so the value the CRM already had is kept.
        if ($data->numero_empleados > 0) {
            $entidad->cantidad_empleados = $data->numero_empleados;
        }

        $entidad->save();

        $this->upsertRepresentanteLegal($entidadId, $data);
    }

    /**
     * Whether the identification is free.
     *
     * The identification is unique, so a NIT that another entity already
     * carries cannot be taken. The deleted ones count: the unique index
     * does not care whether the row is alive.
     */
    private function identificacionLibre(string $identificacion, int $entidadId): bool
    {
        return ! Entidad::withTrashed()
            ->where('identificacion', $identificacion)
            ->where('id', '<>', $entidadId)
            ->exists();
    }

    public function findByEntidadId(int $entidadId): ?Entidad
    {
        /** @var Entidad|null $entidad */
        $entidad = Entidad::find($entidadId);

        return $entidad;
    }

    public function candidatos(int $entidadId): array
    {
        $entidad = $this->findByEntidadId($entidadId);

        if ($entidad === null) {
            return [];
        }

        $candidatos = $entidad->candidatos_json;

        return is_array($candidatos) ? $candidatos : [];
    }

    public function needsSelection(int $entidadId): bool
    {
        $entidad = $this->findByEntidadId($entidadId);

        return $entidad !== null && $entidad->enrichment_status === 'needs_selection';
    }

    /**
     * PR3 helper (not part of the port): persist the candidate list
     * emitted by the `EmpresaEnriquecimientoNecesitaSeleccion` event.
     */
    public function recordNeedsSelection(int $entidadId, array $candidatos): void
    {
        $entidad = $this->findByEntidadId($entidadId);

        if ($entidad === null) {
            return;
        }

        // An entity that already carries the enrichment keeps it: the
        // ambiguity is transient, the data is not. Downgrading it would
        // hide the NIT, the CIIU and the risk class the front has to
        // show, replacing them with a question.
        if ($entidad->enrichment_status === 'enriched') {
            return;
        }

        $entidad->enrichment_status = 'needs_selection';
        $entidad->candidatos_json = $candidatos;
        $entidad->save();
    }

    public function markFailed(int $entidadId): void
    {
        $entidad = $this->findByEntidadId($entidadId);

        if ($entidad === null) {
            return;
        }

        // "failed" means "the registry did not have it AND we have no
        // data". An entity that already carries the enrichment (or a
        // pending homonymy) keeps its state: a re-run that transiently
        // finds nothing must not downgrade it, or the front would hide
        // data the entity already has.
        if (in_array($entidad->enrichment_status, ['enriched', 'needs_selection'], true)) {
            return;
        }

        $entidad->enrichment_status = 'failed';
        $entidad->save();
    }

    /**
     * The person decided to leave the company as it is.
     *
     * The data the CRM already has is kept (the enrichment never
     * overwrites it) and the homonymy list is dropped: the company is not
     * pending anymore, it was looked at.
     */
    public function markSkipped(int $entidadId): void
    {
        $entidad = $this->findByEntidadId($entidadId);

        if ($entidad === null) {
            return;
        }

        $entidad->enrichment_status = 'skipped';
        $entidad->candidatos_json = null;
        $entidad->save();
    }

    /**
     * Record the company's legal representative.
     *
     * The registry publishes a legal representative for 45% of the active
     * companies, but the field is dirty: 4,6% is junk ("-", ".  .") and
     * 20,6% is another COMPANY (the representative is a legal person). Only
     * what looks like a natural person becomes a record.
     *
     * The person goes to `personas` (the person registry, with the identity)
     * and the link to the company to `contacto` (the person in the context
     * of this entity), which is where the CRM works its contacts.
     *
     * @param  string  $nombre     The name, as the registry publishes it.
     * @param  string  $documento  The document of the representative.
     */
    private function upsertRepresentanteLegal(int $entidadId, EmpresaEnriquecida $data): void
    {
        $nombre = trim($data->representante_legal);

        if ($nombre === '' || ! $this->esNombreDePersona($nombre)) {
            return;
        }

        $documento = $this->normalizarDocumento($data->representante_legal_id);

        $persona = $this->findOrCreatePersona($nombre, $documento);

        if ($persona === null) {
            return;
        }

        $contacto = Contacto::where('entidad_id', $entidadId)
            ->where('cargo', self::CARGO_REPRESENTANTE)
            ->first();

        if ($contacto === null) {
            $contacto = new Contacto();
            $contacto->entidad_id = $entidadId;
            $contacto->cargo = self::CARGO_REPRESENTANTE;
        }

        $contacto->persona_id = $persona->id;
        $contacto->nombres = $nombre;
        $contacto->apellidos = '';
        $contacto->rol = self::CARGO_REPRESENTANTE;
        $contacto->fuente = 'rues';
        $contacto->estado = 'Activo';
        $contacto->save();
    }

    /**
     * Find the person or create it — by document first, then by name.
     */
    private function findOrCreatePersona(string $nombre, string $documento): ?Persona
    {
        if ($documento !== '') {
            $persona = Persona::where('identificacion_numero', $documento)->first();

            if ($persona !== null) {
                return $persona;
            }
        }

        $persona = Persona::where('nombres', $nombre)->where('apellidos', '')->first();

        if ($persona !== null) {
            if ($documento !== '' && $persona->identificacion_numero === null) {
                $persona->identificacion_numero = $documento;
                $persona->identificacion_tipo = $this->tipoDeDocumento($documento);
                $persona->save();
            }

            return $persona;
        }

        $persona = new Persona();
        $persona->nombres = $nombre;
        $persona->apellidos = '';

        if ($documento !== '') {
            $persona->identificacion_numero = $documento;
            $persona->identificacion_tipo = $this->tipoDeDocumento($documento);
        }

        $persona->save();

        return $persona;
    }

    /**
     * Whether the published name is a natural person and not a company.
     *
     * A company as representative carries its legal form or its tax id:
     * "1717 FREEMASON COFFEE COMPANY S.A.S.", "900836120".
     */
    private function esNombreDePersona(string $nombre): bool
    {
        $nombre = trim($nombre);

        if (mb_strlen($nombre) < 5) {
            return false;
        }

        if (preg_match('/\d/', $nombre) === 1) {
            return false;
        }

        if (preg_match('/\b(S\.?\s?A\.?S|S\.?\s?A\.?|LTDA|LIMITADA|E\.?\s?U\.?|C\.?I\.?A\.?|CIA|COMPANIA|S\.?\s?R\.?\s?L)\b/i', $nombre) === 1) {
            return false;
        }

        // Two words at least: "AADIL HMAMOUCH".
        return count(preg_split('/\s+/', $nombre) ?: []) >= 2;
    }

    /**
     * The document of the representative, cleaned. Empty when it is junk.
     *
     * The registry stores the raw number without its type, and the field
     * holds placeholders ("0000000000000", "-") and the tax id of the
     * representative when it is a company.
     */
    private function normalizarDocumento(string $documento): string
    {
        $documento = trim($documento);

        if ($documento === '' || in_array($documento, ['-', '.', '.  .', '0', 'NO REPORTA', 'NO APLICA'], true)) {
            return '';
        }

        // All zeros — a placeholder.
        if (preg_match('/^0+$/', $documento) === 1) {
            return '';
        }

        // A 9-digit tax id is a company, not a person.
        if (preg_match('/^\d{9}$/', $documento) === 1) {
            return '';
        }

        return $documento;
    }

    /**
     * The type of the document, when the number says it.
     *
     * The registry publishes the raw number, so the type is only known when
     * it carries its prefix. Anything else stays unknown rather than
     * guessed.
     */
    private function tipoDeDocumento(string $documento): ?string
    {
        $documento = strtoupper(trim($documento));

        foreach (['CC', 'CE', 'PP', 'NIT'] as $tipo) {
            if (str_starts_with($documento, $tipo)) {
                return $tipo;
            }
        }

        return null;
    }
}
