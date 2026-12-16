<?php

use App\Events\DomainEventDispatched;
use App\Models\DomainEventOutbox;
use App\Models\Tenant;
use App\Support\OutboxRecorder;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

test('outbox records carry the current tenant and dispatch only via relay', function () {
    Event::fake([DomainEventDispatched::class]);

    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->set($tenant);

    $row = app(OutboxRecorder::class)->record('tenant.created', 'tenant', $tenant->id, ['slug' => $tenant->slug]);

    expect($row->tenant_id)->toBe($tenant->id)
        ->and($row->status)->toBe('pending');

    Event::assertNotDispatched(DomainEventDispatched::class);

    $this->artisan('outbox:relay')->assertSuccessful();

    Event::assertDispatched(DomainEventDispatched::class);
    expect(DomainEventOutbox::find($row->id)->status)->toBe('dispatched');
});

test('rolled back work leaves no outbox row', function () {
    try {
        DB::transaction(function () {
            app(OutboxRecorder::class)->record('should.not.persist');
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(DomainEventOutbox::where('event_type', 'should.not.persist')->exists())->toBeFalse();
});
