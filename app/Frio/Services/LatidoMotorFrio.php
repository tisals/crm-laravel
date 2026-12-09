<?php

namespace App\Frio\Services;

use Illuminate\Support\Facades\Cache;

/**
 * The heartbeat of the engine of the cold campaigns.
 *
 * The engine runs every minute (see routes/console.php). Every round leaves
 * a mark, and that mark is the ONLY honest proof that the engine is alive.
 *
 * Why not "when was the last email sent": that proves that a MAIL went
 * out, not that the engine is running. A campaign that has not started yet
 * (TIS-200 starts on Monday the 7th) has no recent email, and the engine
 * can be perfectly alive: measuring the wrong thing put a dead engine in
 * front of a send that was ready, and the gate blocked it.
 *
 * The mark lives in the cache (the `database` store, so it survives a
 * restart) and it is written at the END of a round that finished well: a
 * round that fails does not renew it, so a broken engine stops giving
 * signs of life and the pre-flight notices.
 */
class LatidoMotorFrio
{
    /**
     * Where the mark lives.
     */
    public const CLAVE = 'frio:motor:latido';

    /**
     * How long the mark survives without being renewed (30 days).
     *
     * Long on purpose: an old mark is still a diagnosis ("the engine died
     * on Tuesday"), and the gate has to be able to say it.
     */
    private const TTL = 2592000;

    /**
     * Leave the mark of this round.
     */
    public function registrar(): void
    {
        Cache::put(self::CLAVE, now()->getTimestamp(), self::TTL);
    }

    /**
     * When the engine ran for the last time (epoch seconds), or null when
     * it never ran.
     */
    public function ultimoLatido(): ?int
    {
        $marca = Cache::get(self::CLAVE);

        return is_numeric($marca) ? (int) $marca : null;
    }

    /**
     * How many minutes ago the engine ran. Null when it never ran.
     */
    public function minutosSinLatido(): ?int
    {
        $ultimo = $this->ultimoLatido();

        if ($ultimo === null) {
            return null;
        }

        return (int) floor((now()->getTimestamp() - $ultimo) / 60);
    }
}
