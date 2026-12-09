<?php

namespace Tests\Unit\Models;

use App\Models\EntidadCanal;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `complementar-entidad` — the contact channel's taxonomy.
 *
 * The CRM stores one social URL per entity without saying which network it
 * is; the host of the URL says it.
 */
class EntidadCanalTest extends TestCase
{
    #[Test]
    public function it_detects_the_social_network_from_the_url(): void
    {
        $this->assertSame('facebook', EntidadCanal::tipoDesdeUrl('facebook.com/Dmsingenieriaydesarrollo'));
        $this->assertSame('instagram', EntidadCanal::tipoDesdeUrl('instagram.com/frigonovillo'));
        $this->assertSame('linkedin', EntidadCanal::tipoDesdeUrl('co.linkedin.com/company/lemy-ingenieria-sas'));
        $this->assertSame('linkedin', EntidadCanal::tipoDesdeUrl('https://www.linkedin.com/in/manar-fruit-sas'));
        $this->assertSame('twitter', EntidadCanal::tipoDesdeUrl('twitter.com/tecnoinnsoft'));
        $this->assertSame('tiktok', EntidadCanal::tipoDesdeUrl('tiktok.com/@tecnoinnsoft'));
    }

    #[Test]
    public function it_falls_back_to_web_for_an_unknown_host(): void
    {
        $this->assertSame('web', EntidadCanal::tipoDesdeUrl('tecnoinnsoft.com'));
        $this->assertSame('web', EntidadCanal::tipoDesdeUrl('https://tecnoinnsoft.com/contacto'));
    }

    #[Test]
    public function it_falls_back_to_web_for_an_empty_url(): void
    {
        $this->assertSame('web', EntidadCanal::tipoDesdeUrl(''));
        $this->assertSame('web', EntidadCanal::tipoDesdeUrl('   '));
    }

    #[Test]
    public function every_detected_type_is_part_of_the_taxonomy(): void
    {
        foreach ([
            'facebook.com/x',
            'instagram.com/x',
            'co.linkedin.com/x',
            'twitter.com/x',
            'tiktok.com/x',
            'tecnoinnsoft.com',
        ] as $url) {
            $this->assertContains(EntidadCanal::tipoDesdeUrl($url), EntidadCanal::TIPOS);
        }
    }
}
