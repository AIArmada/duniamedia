<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Api\BrowserConsentCookie;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Models\SignalProjectionWork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schedule;

uses(RefreshDatabase::class);

it('requires an explicit analytics preference on the public website and respects withdrawal', function (): void {
    $this->withoutVite();

    $preferences = route('signals.consent.show');
    $page = route('privacy');

    $this->get($page)
        ->assertOk()
        ->assertSee($preferences)
        ->assertDontSee('data-signals-tracker', false);

    $this->get($preferences)
        ->assertOk()
        ->assertSee('not allowed');

    $this->post($preferences, ['decision' => 'deny'])
        ->assertRedirect($preferences);

    $response = $this->post($preferences, ['decision' => 'allow'])
        ->assertRedirect($preferences);

    $cookies = array_values(array_filter(
        $response->headers->getCookies(),
        static fn ($cookie): bool => str_starts_with($cookie->getName(), 'signals_consent_'),
    ));

    expect($cookies)->toHaveCount(1);

    $name = $cookies[0]->getName();
    $cookie = $response->getCookie($name);

    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue();

    $this->withCookie($name, $cookie->getValue())
        ->get($preferences)
        ->assertOk()
        ->assertSee('currently allowed');

    $this->get($page)
        ->assertOk()
        ->assertSee('data-signals-tracker', false)
        ->assertDontSee($cookie->getValue(), false);

    $property = TrackedProperty::query()->where('slug', 'duniamedia-website')->sole();
    $grant = SignalConsent::query()->sole();
    $event = ['event_name' => 'custom.site.consent_probe', 'idempotency_key' => 'site-consent-1', 'consent_revision' => $grant->revision()];

    $this->withCookie($name, $cookie->getValue())
        ->withCredentials()
        ->postJson(route('signals.collect.browser-batch'), ['write_key' => $property->write_key, 'events' => [$event]])
        ->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending');

    $this->post($preferences, ['decision' => 'deny'])
        ->assertRedirect($preferences)
        ->assertCookieExpired($name);

    expect($grant->fresh()->status)->toBe('withdrawn')
        ->and(SignalInbox::query()->sole()->status)->toBe('discarded');

    $this->withCredentials()
        ->postJson(route('signals.collect.browser-batch'), ['write_key' => $property->write_key, 'events' => [[...$event, 'idempotency_key' => 'site-consent-2']]])
        ->assertAccepted()
        ->assertJsonPath('receipts.0.code', 'consent_denied');

    $this->get($page)
        ->assertOk()
        ->assertDontSee('data-signals-tracker', false);
});

it('renders the tracker on public pages but not admin pages with valid consent', function (): void {
    $this->withoutVite();

    $preferences = route('signals.consent.show');
    $response = $this->post($preferences, ['decision' => 'allow'])->assertRedirect($preferences);
    $property = TrackedProperty::query()->where('slug', 'duniamedia-website')->sole();
    $name = BrowserConsentCookie::nameFor($property->id);
    $value = $response->getCookie($name)?->getValue();

    expect($value)->not->toBeNull();

    $this->withCookie($name, $value)
        ->get(route('privacy'))
        ->assertOk()
        ->assertSee('data-signals-tracker', false);

    $this->withCookie($name, $value)
        ->get('/admin/login')
        ->assertOk()
        ->assertDontSee('data-signals-tracker', false);
});

it('processes pending inbox receipts and drains projections on the scheduled commands', function (): void {
    $this->withoutVite();

    $this->artisan('schedule:list')->assertSuccessful();

    $commands = collect(Schedule::events())->map(static fn ($event): string => (string) $event->command);

    expect($commands->contains(static fn (string $command): bool => str_contains($command, 'signals:process-inbox')))->toBeTrue()
        ->and($commands->contains(static fn (string $command): bool => str_contains($command, 'signals:process-projections')))->toBeTrue();

    $preferences = route('signals.consent.show');
    $response = $this->post($preferences, ['decision' => 'allow'])->assertRedirect($preferences);
    $property = TrackedProperty::query()->where('slug', 'duniamedia-website')->sole();
    $name = BrowserConsentCookie::nameFor($property->id);
    $value = $response->getCookie($name)?->getValue();
    $grant = SignalConsent::query()->sole();

    $event = ['event_name' => 'custom.site.consent_probe', 'idempotency_key' => 'site-processing-1', 'consent_revision' => $grant->revision()];

    $this->withCookie($name, $value)
        ->withCredentials()
        ->postJson(route('signals.collect.browser-batch'), ['write_key' => $property->write_key, 'events' => [$event]])
        ->assertAccepted()
        ->assertJsonPath('receipts.0.status', 'pending');

    $receipt = SignalInbox::query()->sole();

    expect($receipt->status)->toBe('pending');

    $this->artisan('signals:process-inbox')->assertSuccessful();

    $receipt->refresh();

    expect($receipt->status)->toBe('processed')
        ->and($receipt->event_id)->not->toBeNull()
        ->and(SignalProjectionWork::query()->count())->toBeGreaterThan(0);

    $this->artisan('signals:process-projections')->assertSuccessful();

    expect(SignalProjectionWork::query()->count())->toBe(0);
});
