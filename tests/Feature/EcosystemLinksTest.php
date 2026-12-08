<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * HR-01 (ecosystem audit): the platform list pointed at *.infodot.app, a domain the ecosystem does not own, so every
 * link on the 404 page was dead, and the content policy trusted that domain. Every address is on infodot.co.za.
 */
class EcosystemLinksTest extends TestCase
{
    public function test_every_platform_address_is_on_the_ecosystems_own_domain(): void
    {
        foreach (config('ecosystem.platforms') as $key => $platform) {
            $host = (string) parse_url($platform['url'], PHP_URL_HOST);
            $this->assertMatchesRegularExpression('/(^|\.)infodot\.co\.za$/', $host, "{$key} points at {$host}.");
        }
    }

    public function test_the_three_platforms_whose_address_differs_from_their_name_are_right(): void
    {
        $this->assertSame('https://doc.infodot.co.za', config('ecosystem.platforms.docs.url'));
        $this->assertSame('https://pres.infodot.co.za', config('ecosystem.platforms.press.url'));
        $this->assertSame('https://sheets.infodot.co.za', config('ecosystem.platforms.sheet.url'));
    }

    public function test_the_404_page_and_the_content_policy_no_longer_name_the_unowned_domain(): void
    {
        $response = $this->get('/a-page-that-does-not-exist')->assertNotFound();

        foreach (array_keys(config('ecosystem.platforms')) as $key) {
            $this->assertStringNotContainsString("https://{$key}.infodot.app", (string) $response->getContent());
        }
        $this->assertStringContainsString('href="https://finance.infodot.co.za"', (string) $response->getContent());
        $this->assertStringNotContainsString('infodot.app', (string) $response->headers->get('Content-Security-Policy'));
    }
}
