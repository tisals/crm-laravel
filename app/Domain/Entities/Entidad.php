<?php

namespace App\Domain\Entities;

class Entidad
{
    public function __construct(
        public int $id,
        public string $tipo_persona,
        public ?string $tipo_id,
        public ?string $identificacion,
        public string $nombre,
        public ?string $nombre_comercial = null,
        public ?string $direccion = null,
        public ?string $ciudad_cod = null,
        public ?string $dominio = null,
        public ?string $rut = null,
        public ?string $logo = null,
        public string $estado = 'Activo',
        public ?int $created_by = null,
        public ?int $updated_by = null,
        public ?string $created_at = null,
        public ?string $updated_at = null,
        public ?int $contactos_count = null,
        public ?int $oportunidades_count = null,
        public ?string $comercial_asignado = null,
        public ?string $ciudad_nombre = null,
        // The company's public data, resolved from the national registry
        // (Confecamaras) and the Decreto 768/2022 table. It lives in the
        // entity's OWN columns: the annex table was dropped when the
        // enrichment was consolidated here.
        public ?string $nit = null,
        public ?string $ciiu_codigo = null,
        public array $ciiu_codigos = [],
        public ?int $clase_riesgo_ul_num = null,
        public ?string $clase_riesgo_ul_desc = null,
        public ?string $sector_economico = null,
        public ?string $camara_comercio = null,
        public ?string $matricula = null,
        public ?string $sigla = null,
        public ?string $tipo_sociedad = null,
        public ?string $organizacion_juridica = null,
        public ?string $fuente_enriquecimiento = null,
        public ?string $estado_registro = null,
        public ?string $enriquecido_at = null,
        public ?string $enrichment_status = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            tipo_persona: $data['tipo_persona'],
            tipo_id: $data['tipo_id'] ?? null,
            identificacion: $data['identificacion'] ?? null,
            nombre: $data['nombre'],
            nombre_comercial: $data['nombre_comercial'] ?? null,
            direccion: $data['direccion'] ?? null,
            ciudad_cod: $data['ciudad_cod'] ?? null,
            dominio: $data['dominio'] ?? null,
            rut: $data['rut'] ?? null,
            logo: $data['logo'] ?? null,
            estado: $data['estado'] ?? 'Activo',
            created_by: $data['created_by'] ?? null,
            updated_by: $data['updated_by'] ?? null,
            created_at: $data['created_at'] ?? null,
            updated_at: $data['updated_at'] ?? null,
            contactos_count: $data['contactos_count'] ?? null,
            oportunidades_count: $data['oportunidades_count'] ?? null,
            comercial_asignado: $data['comercial_asignado'] ?? null,
            ciudad_nombre: $data['ciudad_nombre'] ?? null,
            nit: $data['nit'] ?? null,
            ciiu_codigo: $data['ciiu_codigo'] ?? null,
            ciiu_codigos: (array) ($data['ciiu_codigos'] ?? []),
            clase_riesgo_ul_num: isset($data['clase_riesgo_ul_num'])
                ? (int) $data['clase_riesgo_ul_num']
                : null,
            clase_riesgo_ul_desc: $data['clase_riesgo_ul_desc'] ?? null,
            sector_economico: $data['sector_economico'] ?? null,
            camara_comercio: $data['camara_comercio'] ?? null,
            matricula: $data['matricula'] ?? null,
            sigla: $data['sigla'] ?? null,
            tipo_sociedad: $data['tipo_sociedad'] ?? null,
            organizacion_juridica: $data['organizacion_juridica'] ?? null,
            fuente_enriquecimiento: $data['fuente_enriquecimiento'] ?? null,
            estado_registro: $data['estado_registro'] ?? null,
            enriquecido_at: $data['enriquecido_at'] ?? null,
            enrichment_status: $data['enrichment_status'] ?? null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tipo_persona' => $this->tipo_persona,
            'tipo_id' => $this->tipo_id,
            'identificacion' => $this->identificacion ?? '',
            'nombre' => $this->nombre,
            'nombre_comercial' => $this->nombre_comercial,
            'direccion' => $this->direccion,
            'ciudad_cod' => $this->ciudad_cod,
            'dominio' => $this->dominio,
            'rut' => $this->rut,
            'logo' => $this->logo,
            'estado' => $this->estado,
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'contactos_count' => $this->contactos_count,
            'oportunidades_count' => $this->oportunidades_count,
            'comercial_asignado' => $this->comercial_asignado,
            'ciudad_nombre' => $this->ciudad_nombre,
            'nit' => $this->nit,
            'ciiu_codigo' => $this->ciiu_codigo,
            'ciiu_codigos' => $this->ciiu_codigos,
            'clase_riesgo_ul_num' => $this->clase_riesgo_ul_num,
            'clase_riesgo_ul_desc' => $this->clase_riesgo_ul_desc,
            'sector_economico' => $this->sector_economico,
            'camara_comercio' => $this->camara_comercio,
            'matricula' => $this->matricula,
            'sigla' => $this->sigla,
            'tipo_sociedad' => $this->tipo_sociedad,
            'organizacion_juridica' => $this->organizacion_juridica,
            'fuente_enriquecimiento' => $this->fuente_enriquecimiento,
            'estado_registro' => $this->estado_registro,
            'enriquecido_at' => $this->enriquecido_at,
            'enrichment_status' => $this->enrichment_status,
        ];
    }
}
