<?php

namespace App\Frio\Services;

use App\Frio\Models\EmailRebote;
use App\Frio\Models\FrioSuscriptor;
use Illuminate\Support\Facades\DB;

/**
 * The mailboxes that do not exist.
 *
 * The bounce of a cold campaign arrives by EMAIL to the sender's inbox
 * and says that the address does not exist. This service is what the
 * system does with that information:
 *
 *  - it RECORDS the dead mailbox (so the same bounce is not counted
 *    twice and the reason is on record);
 *  - it EXCLUDES the subscribers of that mailbox (the sequence stops
 *    there: writing again to an address that does not exist is not
 *    persistence, it is noise);
 *  - it answers whether a mailbox is dead, so the audience of a new
 *    campaign does not pick it up again.
 */
class ReboteService
{
    /**
     * Records a bounce and stops the sequence of that mailbox.
     *
     * @return array{rebote: bool, suscriptores: int, contactos: int}
     */
    public function registrar(string $email, ?string $codigo = null, ?string $motivo = null): array
    {
        $email = EmailRebote::normalizar($email);

        if ($email === '' || ! str_contains($email, '@')) {
            return ['rebote' => false, 'suscriptores' => 0, 'contactos' => 0];
        }

        $existente = EmailRebote::where('email', $email)->first();

        if ($existente === null) {
            EmailRebote::create([
                'email' => $email,
                'codigo' => $codigo,
                'motivo' => $motivo,
                'veces' => 1,
                'marcado_at' => now(),
            ]);
        } else {
            $existente->update([
                'codigo' => $codigo ?: $existente->codigo,
                'motivo' => $motivo ?: $existente->motivo,
                'veces' => (int) $existente->veces + 1,
            ]);
        }

        // The subscribers of that mailbox stop here (in EVERY campaign):
        // the address does not exist, so the next step of the sequence
        // would be another bounce.
        $suscriptores = FrioSuscriptor::whereIn('contacto_id', function ($q) use ($email) {
            $q->select('id')
                ->from('contacto')
                ->whereRaw('LOWER(email_contacto) = ?', [$email]);
        })->update([
            'excluido' => true,
            'excluido_motivo' => 'El buzon no existe ('.($codigo ?: 'rebote').')',
            'updated_at' => now(),
        ]);

        // The campaign's own log knows it too: the event says "sent", and
        // the truth is "sent and it bounced". Without this, the metrics of
        // the campaign count a delivery that never arrived.
        $this->registrarEvento($email, $codigo, $motivo);

        return [
            'rebote' => true,
            'suscriptores' => (int) $suscriptores,
            'contactos' => (int) DB::table('contacto')->whereRaw('LOWER(email_contacto) = ?', [$email])->count(),
        ];
    }

    /**
     * Leaves the bounce in the log of every campaign the mailbox was in.
     */
    private function registrarEvento(string $email, ?string $codigo, ?string $motivo): void
    {
        $suscriptores = DB::table('frio_suscriptor as s')
            ->join('contacto as c', 'c.id', '=', 's.contacto_id')
            ->whereRaw('LOWER(c.email_contacto) = ?', [$email])
            ->get(['s.id', 's.campania_id', 's.entidad_id', 's.paso_actual_id']);

        foreach ($suscriptores as $suscriptor) {
            $existe = DB::table('frio_evento')
                ->where('suscriptor_id', $suscriptor->id)
                ->where('evento', 'rebote')
                ->exists();

            if ($existe) {
                continue;
            }

            DB::table('frio_evento')->insert([
                'campania_id' => $suscriptor->campania_id,
                'suscriptor_id' => $suscriptor->id,
                'entidad_id' => $suscriptor->entidad_id,
                'paso_id' => $suscriptor->paso_actual_id,
                'evento' => 'rebote',
                'ts' => now(),
                'meta' => json_encode([
                    'email' => $email,
                    'codigo' => $codigo,
                    'motivo' => $motivo,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Whether the mailbox does not exist.
     */
    public function esRebotado(?string $email): bool
    {
        $email = EmailRebote::normalizar((string) $email);

        if ($email === '' || ! str_contains($email, '@')) {
            return false;
        }

        return EmailRebote::where('email', $email)->exists();
    }

    /**
     * The mailboxes that do not exist (lowercase).
     *
     * @return array<int, string>
     */
    public function rebotados(): array
    {
        return EmailRebote::pluck('email')->map(fn ($e) => strtolower((string) $e))->all();
    }

    /**
     * The ids of the contacts whose mailbox does not exist.
     *
     * @return array<int, int>
     */
    public function contactosRebotados(): array
    {
        $emails = $this->rebotados();

        if ($emails === []) {
            return [];
        }

        return DB::table('contacto')
            ->whereIn(DB::raw('LOWER(email_contacto)'), $emails)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
