<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ApiAccessLoggerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A log that cannot be written must not take the request down with it.
     *
     * The daily access log is a file per day, created by whoever writes
     * first. The scheduler loops of the container run as root, so a day
     * whose file was created by a root process belongs to root, and
     * PHP-FPM (www-data) cannot append to it: every API request threw,
     * and the error page render hangs until nginx cuts it at 60 s. The
     * whole API answered 504 with a perfectly healthy app.
     */
    #[Test]
    public function it_answers_even_when_the_access_log_cannot_be_written(): void
    {
        config(['logging.channels.api.path' => '/proc/acceso-negado/api.log']);

        $response = $this->getJson('/api/v1/plans');

        $response->assertStatus(200);
    }
}
