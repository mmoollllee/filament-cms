<?php

use Illuminate\Support\Facades\Cache;
use Workbench\App\Models\Tenant;

/**
 * A site answers with and without `www.`: the spelling that is not in its settings leads to
 * the one that is, on the same page.
 */
it('sends the other spelling on to the domain in the settings', function (string $domain, string $visited) {
    Tenant::factory()->create(['primary_domain' => $domain]);

    $this->get("https://{$visited}/kontakt?betreff=Angebot%20A")
        ->assertStatus(301)
        ->assertRedirect("https://{$domain}/kontakt?betreff=Angebot%20A");

    // Kept under its own domain only: the Host header is anybody's to choose.
    expect(Cache::has("tenant_domain:v2:{$visited}"))->toBeFalse();
})->with([
    'with www. to without' => ['spelling.test', 'www.spelling.test'],
    'without www. to with' => ['www.spelling.test', 'spelling.test'],
    'on a subdomain' => ['jobs.spelling.test', 'www.jobs.spelling.test'],
]);

it('keeps the port and the scheme', function () {
    Tenant::factory()->create(['primary_domain' => 'spelling.test']);

    $this->get('http://www.spelling.test:8000/')->assertRedirect('http://spelling.test:8000/');
});

it('stays on the domain that was asked for, whatever follows the host', function () {
    Tenant::factory()->create(['primary_domain' => 'spelling.test']);

    $this->get('https://www.spelling.test//elsewhere.test/login')
        ->assertRedirect('https://spelling.test//elsewhere.test/login');
});

it('takes the panel along, whose routes know the domain in the settings only', function (string $path) {
    Tenant::factory()->create(['primary_domain' => 'spelling.test']);

    $this->get("https://www.spelling.test{$path}")->assertRedirect("https://spelling.test{$path}");
})->with(['/panel/login', '/panel/contents']);

it('leaves two sites apart that differ in www. only', function () {
    Tenant::factory()->create(['primary_domain' => 'spelling.test', 'name' => 'Ohne']);
    Tenant::factory()->create(['primary_domain' => 'www.spelling.test', 'name' => 'Mit']);

    foreach (['spelling.test', 'www.spelling.test'] as $host) {
        expect($this->get("https://{$host}/robots.txt")->assertOk()->getContent())->toContain("https://{$host}/sitemap.xml");
    }
});

it('answers a host nobody has with a 404, with www. or without', function (string $host) {
    Tenant::factory()->create(['primary_domain' => 'spelling.test']);

    $this->get("https://{$host}/")->assertNotFound();
})->with(['unknown.test', 'www.unknown.test', 'www.www.spelling.test']);

it('sends on what is opened, not what is submitted', function () {
    Tenant::factory()->create(['primary_domain' => 'spelling.test']);

    expect($this->post('https://www.spelling.test/kontakt')->isRedirect())->toBeFalse();
});
