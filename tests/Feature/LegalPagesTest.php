<?php

namespace Tests\Feature;

use Tests\TestCase;

class LegalPagesTest extends TestCase
{
    public function test_privacy_policy_page_is_publicly_accessible(): void
    {
        $response = $this->get('/privacy-policy');

        $response->assertOk();
        $response->assertSee('Privacy Policy');
    }

    public function test_terms_of_service_page_is_publicly_accessible(): void
    {
        $response = $this->get('/terms-of-service');

        $response->assertOk();
        $response->assertSee('Terms of Service');
    }
}
