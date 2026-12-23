<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Mmoollllee\Cms\Support\Content\RichText;
use Mmoollllee\Cms\Support\Shortcodes;
use Mmoollllee\Cms\Support\Tenancy\CurrentTenant;
use Workbench\App\Models\Tenant;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The contact-link shortcodes register via the package's extension hook
    // (always on — laravel-spamprotect is a package dependency).
    Shortcodes::reset();

    // laravel-spamprotect hashes this key with sha256, so any non-empty value works;
    // set it here so the in-process pest bootstrap has one.
    config()->set('spamprotect.key', 'testbench-spamprotect-key');
});

it('exposes the contact-link merge tags in the default label list', function () {
    expect(Shortcodes::mergeTags())
        ->toHaveKeys(['contact_email_link', 'contact_phone_link']);
});

it('renders [contact_email_link] as a spam-protected token without leaking the address', function () {
    $tenant = Tenant::factory()->create(['contact_email' => 'spam@example.test']);
    app(CurrentTenant::class)->set($tenant);

    $result = Shortcodes::render('[contact_email_link]');

    expect($result)
        ->toContain('data-spamprotect-token=')
        ->not->toContain('spam@example.test');
});

it('renders [contact_phone_link] as a spam-protected token', function () {
    $tenant = Tenant::factory()->create(['contact_phone' => '+49 7304 80392-0']);
    app(CurrentTenant::class)->set($tenant);

    $result = Shortcodes::render('[contact_phone_link]');

    expect($result)
        ->toContain('data-spamprotect-token=')
        ->not->toContain('+49 7304 80392-0');
});

it('passes the class attribute through to the rendered link', function () {
    $tenant = Tenant::factory()->create(['contact_email' => 'spam@example.test']);
    app(CurrentTenant::class)->set($tenant);

    expect(Shortcodes::render('[contact_email_link class="btn"]'))->toContain('btn');
});

it('keeps a class inside its attribute', function () {
    $tenant = Tenant::factory()->create(['contact_email' => 'spam@example.test']);
    app(CurrentTenant::class)->set($tenant);

    expect(Shortcodes::render('[contact_email_link class="btn&gt;&lt;script&gt;alert(1)&lt;/script&gt;"]'))
        ->toContain('data-spamprotect-token=')
        ->not->toContain('<script>');
});

it('labels the link as a contact click, like one the editor set', function (string $shortcode, string $setting, string $value, string $event) {
    config()->set('filami.events', ['links' => true, 'phone_event' => 'phone-click', 'email_event' => 'email-click']);
    $tenant = Tenant::factory()->create([$setting => $value]);
    app(CurrentTenant::class)->set($tenant);

    expect(Shortcodes::render($shortcode))->toContain('data-filami-event="'.$event.'"');
})->with([
    'phone' => ['[contact_phone_link]', 'contact_phone', '+49 7304 80392-0', 'phone-click'],
    'email' => ['[contact_email_link]', 'contact_email', 'spam@example.test', 'email-click'],
]);

it('renders empty when the tenant has no contact value configured', function () {
    $tenant = Tenant::factory()->create(['contact_email' => null, 'contact_phone' => null]);
    app(CurrentTenant::class)->set($tenant);

    expect(Shortcodes::render('[contact_email_link]'))->toBe('')
        ->and(Shortcodes::render('[contact_phone_link]'))->toBe('');
});

it('exposes the contact-link merge tag values', function () {
    $tenant = Tenant::factory()->create(['contact_email' => 'spam@example.test']);
    app(CurrentTenant::class)->set($tenant);

    expect(Shortcodes::mergeTagValues())
        ->toHaveKeys(['contact_email_link', 'contact_phone_link']);
});

it('puts no blank between the address and the text around it', function (string $token, string $setting, string $value) {
    $tenant = Tenant::factory()->create([$setting => $value]);
    app(CurrentTenant::class)->set($tenant);

    $html = RichText::render("<p>Fragen? ({$token}).</p>");

    expect($html)->toContain('data-spamprotect-token=')
        ->and(html_entity_decode(strip_tags($html)))->toBe("Fragen? ({$value}).");
})->with([
    'phone shortcode' => ['[contact_phone_link]', 'contact_phone', '+49 7304 80392-0'],
    'email shortcode' => ['[contact_email_link]', 'contact_email', 'spam@example.test'],
    'phone merge tag' => ['<span data-type="mergeTag" data-id="contact_phone_link"></span>', 'contact_phone', '+49 7304 80392-0'],
    'email merge tag' => ['<span data-type="mergeTag" data-id="contact_email_link"></span>', 'contact_email', 'spam@example.test'],
]);
