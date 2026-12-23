<?php

namespace Modules\CRM\Http\Controllers;

use App\Http\Controllers\API\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Etiqueta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\CRM\Models\Contacto;

/**
 * The labels of a contact.
 *
 * The campaign asks for ONE word and the answer arrives by email: the
 * owner reads it and places the label here, so the CRM knows who said
 * "Contestar" and who said "Captar" (and a campaign can segment by that).
 *
 * Placing a label twice does not duplicate it, and removing it leaves the
 * contact as it was.
 */
class ContactoEtiquetaController extends Controller
{
    use ApiResponse;

    /**
     * The labels of a contact.
     */
    public function index(int $id): JsonResponse
    {
        return $this->successResponse([
            'etiquetas' => $this->contacto($id)->etiquetas()->orderBy('nombre')->get(),
        ]);
    }

    /**
     * Places a label on a contact.
     */
    public function store(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate([
            'etiqueta_id' => ['required', 'integer', 'exists:etiquetas,id'],
        ]);

        $contacto = $this->contacto($id);
        $etiqueta = Etiqueta::findOrFail($datos['etiqueta_id']);

        // firstOrAttach: the same label twice is the same label.
        $contacto->etiquetas()->syncWithoutDetaching([$etiqueta->id]);

        return $this->successResponse([
            'etiquetas' => $contacto->etiquetas()->orderBy('nombre')->get(),
        ], 200, 'Etiqueta colocada.');
    }

    /**
     * Takes a label off a contact.
     */
    public function destroy(int $id, int $etiqueta): JsonResponse
    {
        $contacto = $this->contacto($id);

        $contacto->etiquetas()->detach($etiqueta);

        return $this->successResponse([
            'etiquetas' => $contacto->etiquetas()->orderBy('nombre')->get(),
        ], 200, 'Etiqueta quitada.');
    }

    /**
     * The contact, or nothing at all (404).
     */
    private function contacto(int $id): Contacto
    {
        $contacto = Contacto::find($id);

        if ($contacto === null) {
            abort(404, 'Contacto no encontrado.');
        }

        return $contacto;
    }
}
