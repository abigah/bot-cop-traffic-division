<?php

use Abigah\BotCopTrafficDivision\Enums\UptimeStatus;
use Abigah\BotCopTrafficDivision\Events\UptimeCheckFailed;
use Abigah\BotCopTrafficDivision\Events\UptimeCheckRecovered;
use Abigah\BotCopTrafficDivision\Models\MonitorCheck;
use Abigah\BotCopTrafficDivision\Models\MonitorCheckGap;
use Abigah\BotCopTrafficDivision\Models\MonitoredSite;
use Abigah\BotCopTrafficDivision\Models\MonitorIncident;
use Abigah\BotCopTrafficDivision\Models\MonitorProberUsage;
use Abigah\BotCopTrafficDivision\Tests\Support\Kit;
use Abigah\BotCopTrafficDivision\Tests\Support\SignsRequests;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(SignsRequests::class);

beforeEach(function () {
    config()->set('monitoring.tenant', 'acme');
    config()->set('monitoring.uptime.fire_failed_event_after_consecutive_failures', 2);

    $this->site = MonitoredSite::create(['name' => 'Site', 'owner_id' => 1]);
    $this->monitor = $this->site->monitors()->create(['url' => 'https://site.test/']);
});

function delivery(array $results, array $extra = []): array
{
    return [
        'schema' => 1,
        'prober' => ['id' => 'cf-prober-1', 'location' => 'cloudflare'],
        'results' => $results,
        ...$extra,
    ];
}

function result(int|string $monitorId, bool $up, string $checkedAt, array $extra = []): array
{
    return [
        'check_id' => (string) Str::ulid(),
        'monitor_id' => (string) $monitorId,
        'checked_at' => $checkedAt,
        'up' => $up,
        'response_time_ms' => $up ? 120 : null,
        'status_code' => $up ? 200 : null,
        'failure_reason' => $up ? null : 'Connection timed out',
        'served_from_cache' => false,
        ...$extra,
    ];
}

it('replays a batch and reports the cursor back', function () {
    $response = $this->signedPost('monitoring/results', delivery([
        result($this->monitor->id, true, now()->subMinutes(10)->toIso8601ZuluString()),
        result($this->monitor->id, true, now()->subMinutes(5)->toIso8601ZuluString()),
    ]))->assertOk();

    expect($response->json('accepted'))->toBe(2)
        ->and($response->json('accepted_through'))->toBe(MonitorCheck::orderByDesc('check_id')->first()->check_id)
        ->and(Kit::validate('results-response', $response->getContent()))->toBe([]);
});

/**
 * A batch is history and arrives however the prober happened to serialise it.
 * Replayed out of order, a recovery could land before the failure it recovered
 * from and the threshold would count the outage backwards.
 */
it('replays in checked_at order, not the order it was sent', function () {
    Event::fake([UptimeCheckFailed::class]);

    $start = now()->subHour();

    $this->signedPost('monitoring/results', delivery([
        result($this->monitor->id, false, $start->copy()->addMinutes(10)->toIso8601ZuluString()),
        result($this->monitor->id, true, $start->copy()->toIso8601ZuluString()),
        result($this->monitor->id, false, $start->copy()->addMinutes(5)->toIso8601ZuluString()),
    ]))->assertOk();

    Event::assertDispatched(UptimeCheckFailed::class, 1);

    expect($this->monitor->fresh()->uptime_status)->toBe(UptimeStatus::DOWN->value)
        ->and($this->monitor->fresh()->uptime_check_times_failed_in_a_row)->toBe(2)
        ->and(MonitorIncident::count())->toBe(1);
});

it('accepts the same delivery twice without recording it twice', function () {
    $payload = delivery([
        result($this->monitor->id, true, now()->subMinutes(5)->toIso8601ZuluString()),
    ]);

    $this->signedPost('monitoring/results', $payload)->assertOk();
    $second = $this->signedPost('monitoring/results', $payload)->assertOk();

    expect(MonitorCheck::count())->toBe(1)
        ->and($second->json('accepted'))->toBe(1);
});

it('skips a monitor that no longer exists', function () {
    $response = $this->signedPost('monitoring/results', delivery([
        result($this->monitor->id, true, now()->toIso8601ZuluString()),
        result(9999, true, now()->toIso8601ZuluString()),
    ]))->assertOk();

    expect($response->json('accepted'))->toBe(1)
        ->and(MonitorCheck::count())->toBe(1);
});

it('records a reported gap rather than mistaking it for uptime', function () {
    $this->signedPost('monitoring/results', delivery(
        [result($this->monitor->id, true, now()->toIso8601ZuluString())],
        ['dropped' => [[
            'monitor_id' => (string) $this->monitor->id,
            'count' => 3,
            'oldest' => now()->subDay()->toIso8601ZuluString(),
            'newest' => now()->subHours(20)->toIso8601ZuluString(),
        ]]],
    ))->assertOk();

    $gap = MonitorCheckGap::first();

    expect($gap->dropped_count)->toBe(3)
        ->and($gap->prober_id)->toBe('cf-prober-1');
});

it('records a clamp so a request for faster checking stays visible', function () {
    $this->signedPost('monitoring/results', delivery(
        [result($this->monitor->id, true, now()->toIso8601ZuluString())],
        ['clamped' => [[
            'monitor_id' => (string) $this->monitor->id,
            'requested_interval_minutes' => 1,
            'effective_interval_minutes' => 5,
            'reason' => 'tenant-minimum',
        ]]],
    ))->assertOk();

    expect($this->monitor->fresh()->clamped_interval_minutes)->toBe(5)
        ->and($this->monitor->fresh()->clamped_reason)->toBe('tenant-minimum');
});

it('keeps a durable copy of the month-to-date usage', function () {
    $this->signedPost('monitoring/results', delivery(
        [result($this->monitor->id, true, now()->toIso8601ZuluString())],
        ['usage' => ['month' => '2026-09', 'checks' => 14320, 'pings' => 486]],
    ))->assertOk();

    $usage = MonitorProberUsage::first();

    expect($usage->checks)->toBe(14320)
        ->and($usage->pings)->toBe(486)
        ->and($usage->month)->toBe('2026-09');

    // Delivered again, higher. The figure is a running total, not a delta.
    $this->signedPost('monitoring/results', delivery(
        [result($this->monitor->id, true, now()->addMinute()->toIso8601ZuluString())],
        ['usage' => ['month' => '2026-09', 'checks' => 14400, 'pings' => 490]],
    ))->assertOk();

    expect(MonitorProberUsage::count())->toBe(1)
        ->and(MonitorProberUsage::first()->checks)->toBe(14400);
});

it('accepts the kit example verbatim', function () {
    // The example names monitors 20 and 21; give them somewhere to land.
    $site = MonitoredSite::create(['name' => 'Kit site', 'owner_id' => 1]);

    foreach ([20, 21, 11, 10] as $id) {
        $monitor = $site->monitors()->create(['url' => "https://kit.test/{$id}"]);
        $monitor->forceFill(['id' => $id])->save();
    }

    $response = $this->signedPost('monitoring/results', Kit::example('results'))->assertOk();

    expect($response->json('accepted'))->toBe(3);
});

/**
 * A prober that could not deliver for hours sends its whole backlog at once.
 * Every result is history worth keeping, but told one at a time each outage and
 * recovery in it would page somebody about something long over — prism took
 * 686 notices in ten minutes that way. A delivery is told as at most one piece
 * of news per monitor, decided from where it started and where it ended up.
 */
function flapping(int|string $monitorId, CarbonInterface $start, array $pattern): array
{
    return collect($pattern)
        ->map(fn (bool $up, int $index) => result($monitorId, $up, $start->copy()->addMinutes($index * 5)->toIso8601ZuluString()))
        ->all();
}

it('tells nothing about a backlog that flapped and ended where it started', function () {
    Event::fake([UptimeCheckFailed::class, UptimeCheckRecovered::class]);

    $this->signedPost('monitoring/results', delivery(flapping($this->monitor->id, now()->subHours(2), [
        true, false, false, false, true, false, false, true, false, false, false, true,
    ])))->assertOk();

    Event::assertNotDispatched(UptimeCheckFailed::class);
    Event::assertNotDispatched(UptimeCheckRecovered::class);

    expect(MonitorCheck::count())->toBe(12)
        ->and(MonitorIncident::count())->toBe(3)
        ->and(MonitorIncident::query()->whereNull('resolved_at')->count())->toBe(0);
});

it('tells one failure for a backlog that ends down', function () {
    Event::fake([UptimeCheckFailed::class, UptimeCheckRecovered::class]);

    $this->signedPost('monitoring/results', delivery(flapping($this->monitor->id, now()->subHours(2), [
        false, false, true, false, false, false, true, false, false,
    ])))->assertOk();

    Event::assertDispatched(UptimeCheckFailed::class, 1);
    Event::assertNotDispatched(UptimeCheckRecovered::class);

    expect($this->monitor->fresh()->uptime_status)->toBe(UptimeStatus::DOWN->value)
        ->and(MonitorIncident::query()->whereNull('resolved_at')->count())->toBe(1);
});

it('tells one recovery for a backlog that ends up after an alert already sent', function () {
    Event::fake([UptimeCheckFailed::class, UptimeCheckRecovered::class]);

    $start = now()->subHours(3);

    // Live: the outage is told as it starts.
    $this->signedPost('monitoring/results', delivery(flapping($this->monitor->id, $start, [false, false])))->assertOk();
    Event::assertDispatched(UptimeCheckFailed::class, 1);

    // Then the backlog, flapping its way back up.
    $this->signedPost('monitoring/results', delivery(flapping($this->monitor->id, $start->copy()->addMinutes(10), [
        false, true, false, false, true, false, false, true,
    ])))->assertOk();

    Event::assertDispatched(UptimeCheckFailed::class, 1);
    Event::assertDispatched(UptimeCheckRecovered::class, 1);
});

it('tells nothing for a backlog that flapped back down after an alert already sent', function () {
    Event::fake([UptimeCheckFailed::class, UptimeCheckRecovered::class]);

    $start = now()->subHours(3);

    $this->signedPost('monitoring/results', delivery(flapping($this->monitor->id, $start, [false, false])))->assertOk();

    $this->signedPost('monitoring/results', delivery(flapping($this->monitor->id, $start->copy()->addMinutes(10), [
        true, false, false, true, false, false,
    ])))->assertOk();

    Event::assertDispatched(UptimeCheckFailed::class, 1);
    Event::assertNotDispatched(UptimeCheckRecovered::class);
});

it('repeats an outage that went on through the backlog only once', function () {
    config()->set('monitoring.uptime.resend_failed_notification_every_minutes', 60);

    Event::fake([UptimeCheckFailed::class, UptimeCheckRecovered::class]);

    $start = now()->subHours(3);

    $this->signedPost('monitoring/results', delivery(flapping($this->monitor->id, $start, [false, false])))->assertOk();

    // Two and a half hours of down: two resends due, told as one.
    $this->signedPost('monitoring/results', delivery(flapping(
        $this->monitor->id,
        $start->copy()->addMinutes(10),
        array_fill(0, 30, false),
    )))->assertOk();

    Event::assertDispatched(UptimeCheckFailed::class, 2);
    Event::assertNotDispatched(UptimeCheckRecovered::class);
});

it('tells each monitor in a backlog its own news', function () {
    $other = $this->site->monitors()->create(['url' => 'https://other.test/']);

    Event::fake([UptimeCheckFailed::class, UptimeCheckRecovered::class]);

    $start = now()->subHour();

    $this->signedPost('monitoring/results', delivery([
        ...flapping($this->monitor->id, $start, [false, false, true, false, false]),
        ...flapping($other->id, $start, [false, false, true]),
    ]))->assertOk();

    Event::assertDispatched(UptimeCheckFailed::class, fn (UptimeCheckFailed $event) => $event->monitor->is($this->monitor));
    Event::assertDispatched(UptimeCheckFailed::class, 1);
    Event::assertNotDispatched(UptimeCheckRecovered::class);
});

it('records a shuffled backlog in the order its checks were taken', function () {
    $rows = flapping($this->monitor->id, now()->subHours(2), array_fill(0, 24, true));
    shuffle($rows);

    $this->signedPost('monitoring/results', delivery($rows))->assertOk();

    $recorded = MonitorCheck::query()->orderBy('id')->pluck('checked_at')->map->getTimestamp()->all();
    $sorted = $recorded;
    sort($sorted);

    expect($recorded)->toBe($sorted);
});
