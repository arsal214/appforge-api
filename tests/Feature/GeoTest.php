<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GeoTest extends TestCase
{
    #[Test]
    public function the_country_comes_from_the_proxy_header(): void
    {
        $this->getJson('/api/public/apps/any/geo', ['CF-IPCountry' => 'pk'])
            ->assertOk()
            ->assertExactJson(['data' => ['country' => 'PK']]);
    }

    #[Test]
    public function the_next_header_is_used_when_the_first_is_missing(): void
    {
        $this->getJson('/api/public/apps/any/geo', ['CloudFront-Viewer-Country' => 'GB'])
            ->assertExactJson(['data' => ['country' => 'GB']]);
    }

    #[Test]
    public function no_header_unknown_or_junk_gives_null(): void
    {
        $this->getJson('/api/public/apps/any/geo')
            ->assertExactJson(['data' => ['country' => null]]);

        foreach (['XX', 'T1', 'Pakistan', '<b>', ''] as $junk) {
            $this->getJson('/api/public/apps/any/geo', ['CF-IPCountry' => $junk])
                ->assertExactJson(['data' => ['country' => null]]);
        }
    }
}
