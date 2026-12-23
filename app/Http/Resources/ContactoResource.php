<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ContactoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'entidad_id' => $this->entidad_id,
            'entidad_nombre' => $this->entidad_nombre ?? $this->entidad?->nombre,
            // The labels of the contact: the word that answered the
            // campaign (Captar, Contestar, Seguimiento o Presupuestos).
            'etiquetas' => collect($this->etiquetas ?? [])
                ->map(fn ($etiqueta) => [
                    'id' => $etiqueta['id'] ?? null,
                    'nombre' => $etiqueta['nombre'] ?? null,
                    'estado' => $etiqueta['estado'] ?? null,
                ])
                ->values()
                ->all(),
            'nombres' => $this->nombres,
            'apellidos' => $this->apellidos,
            'area' => $this->area,
            'cargo' => $this->cargo,
            'tel_contacto' => $this->tel_contacto,
            'movil' => $this->movil,
            'email_contacto' => $this->email_contacto,
            'email_secundario' => $this->email_secundario,
            'rol' => $this->rol,
            'etapa' => $this->etapa,
            'estado' => $this->estado,
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'diagnostico_data' => $this->diagnostico_data,
            'fuente' => $this->fuente,
        ];
    }
}
