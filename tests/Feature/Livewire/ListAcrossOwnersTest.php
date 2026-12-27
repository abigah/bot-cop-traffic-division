<?php

use Abigah\BotCopTrafficDivision\Enums\UptimeStatus;
use Abigah\BotCopTrafficDivision\Facades\Monitoring;
use Abigah\BotCopTrafficDivision\Livewire\Incidents;
use Abigah\BotCopTrafficDivision\Livewire\Sites;
use Abigah\BotCopTrafficDivision\Models\Monitor;
use Abigah\BotCopTrafficDivision\Models\MonitoredSite;
use Abigah\BotCopTrafficDivision\Support\CheckResult;
use Abigah\BotCopTrafficDivision\Tests\Fixtures\User;
use Livewire\Livewire;

/**
 * Someone who runs several owners, such as an agency with a team per client,
 * sees every one of those owners' sites and incidents on one screen once the
 * host opts in, each row saying whose it is. Without the opt-in, the screens
 * stay on the current owner.
 */
beforeEach(function () {
    config()->set('monitoring.uptime.fire_failed_event_after_consecutive_failures', 1);
    config()->set('monitoring.uptime.minimum_interval_minutes', 5);

    $this->owner = User::create(['name' => 'Agency', 'email' => 'agency@test.dev']);
    $this->client = User::create(['name' => 'Client Co.', 'email' => 'client@test.dev']);
    $this->stranger = User::create(['name' => 'Stranger', 'email' => 'stranger@test.dev']);

    Monitoring::resolveCurrentOwnerUsing(fn () => $this->owner);
    Monitoring::resolveDashboardOwnersUsing(fn () => [$this->owner, $this->client]);
    Monitoring::resolveSitesUsing(fn ($owner) => MonitoredSite::where('owner_id', $owner->id)->get());
    Monitoring::resolveOwnerForSiteUsing(fn ($site) => User::find($site->owner_id));
    Monitoring::resolveOwnerUrlUsing(fn ($owner, string $url) => 'https://host.test/switch/'.$owner->id.'?to='.urlencode($url));
    Monitoring::resolveRecipientsUsing(fn () => []);
    Monitoring::resolveChannelsUsing(fn () => []);

    $this->siteFor = function (User $owner, string $domain): MonitoredSite {
        $site = MonitoredSite::create(['name' => $domain, 'owner_id' => $owner->id]);
        $site->monitors()->create(['url' => "https://{$domain}/", 'owner_id' => $owner->id, 'critical' => true, 'uptime_status' => UptimeStatus::UP->value]);

        return $site;
    };

    $this->ours = ($this->siteFor)($this->owner, 'agency.test');
    $this->theirs = ($this->siteFor)($this->client, 'client.test');
    $this->strangers = ($this->siteFor)($this->stranger, 'stranger.test');
});

it('lists only the current owner\'s sites and incidents until the host opts in', function () {
    $this->theirs->monitors()->first()->recordUptimeResult(CheckResult::down('Timed out'));

    Livewire::test(Sites::class)
        ->assertSee('agency.test')
        ->assertDontSee('client.test')
        ->assertDontSee('Client Co.');

    Livewire::test(Incidents::class)->assertDontSee('https://client.test/');
});

it('lists every listed owner\'s sites, saying whose each is and opening it as that owner', function () {
    Monitoring::listAcrossOwners();

    Livewire::test(Sites::class)
        ->assertSee('agency.test')
        ->assertSee('client.test')
        ->assertSee('Client Co.')
        ->assertDontSee('stranger.test')
        ->assertSeeHtml('href="https://host.test/switch/'.$this->client->id.'?to='.urlencode(route('monitoring.site', ['site' => $this->theirs->id])).'"')
        ->assertSeeHtml('href="'.route('monitoring.site', ['site' => $this->ours->id]).'"')
        ->set('search', 'Client Co')
        ->assertSee('client.test')
        ->assertDontSee('agency.test');
});

it('lists every listed owner\'s incidents and dismisses one of theirs', function () {
    Monitoring::listAcrossOwners();
    $theirMonitor = $this->theirs->monitors()->first();
    $theirMonitor->recordUptimeResult(CheckResult::down('Timed out'));
    $incident = $theirMonitor->incidents()->ongoing()->first();

    Livewire::test(Incidents::class)
        ->assertSee('https://client.test/')
        ->assertSee('Client Co.')
        ->assertSeeHtml('href="https://host.test/switch/'.$this->client->id.'?to='.urlencode(route('monitoring.monitor.history', ['monitor' => $theirMonitor->id])).'"')
        ->call('openDismissModal', $incident->id)
        ->set('dismissalReason', 'deployment')
        ->call('dismissIncident');

    expect($incident->fresh()->archived_at)->not->toBeNull();
});

it('refuses an incident or site id belonging to an owner it does not list', function () {
    Monitoring::listAcrossOwners();
    $strangerMonitor = $this->strangers->monitors()->first();
    $strangerMonitor->recordUptimeResult(CheckResult::down('Timed out'));
    $incident = $strangerMonitor->incidents()->ongoing()->first();

    Livewire::test(Incidents::class)
        ->call('openDismissModal', $incident->id)
        ->set('dismissalReason', 'deployment')
        ->call('dismissIncident');

    Livewire::test(Sites::class)
        ->set('selected', [(string) $this->strangers->id, (string) $this->theirs->id])
        ->call('bulkSetCritical', false);

    expect($incident->fresh()->archived_at)->toBeNull()
        ->and($strangerMonitor->fresh()->critical)->toBeTrue()
        ->and($this->theirs->monitors()->first()->critical)->toBeFalse();
});

it('gives a monitor added in bulk to the owner of the site it is on', function () {
    Monitoring::listAcrossOwners();

    Livewire::test(Sites::class)
        ->set('selected', [(string) $this->ours->id, (string) $this->theirs->id])
        ->call('openBulkForm')
        ->call('bulkAddMonitor')
        ->assertHasNoErrors();

    expect(Monitor::where('url', 'https://agency.test/up')->value('owner_id'))->toBe($this->owner->id)
        ->and(Monitor::where('url', 'https://client.test/up')->value('owner_id'))->toBe($this->client->id);
});

it('adds a new site to the current owner, and says so', function () {
    Monitoring::listAcrossOwners();

    Livewire::test(Sites::class)
        ->set('showSiteForm', true)
        ->assertSee('It will belong to Agency.')
        ->set('newSiteName', 'new.test')
        ->call('createSite')
        ->assertHasNoErrors();

    expect(MonitoredSite::where('name', 'new.test')->value('owner_id'))->toBe($this->owner->id);
});
