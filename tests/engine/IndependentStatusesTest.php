<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TestDb.php';
require_once __DIR__ . '/../../code/conversion.php';

/**
 * Every status is its own conversion type: registrations and first deposits are
 * one per click, repeat deposits and deposit attempts may be many, and none of
 * them pushes another out of the statistics. Attempts are not revenue and do not
 * become the click's status.
 */
final class IndependentStatusesTest extends TestCase
{
    private TestDb $db;
    private string $dbPath;
    private Campaign $campaign;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/greentds_independent_' . uniqid() . '.db';
        $this->db = new TestDb($this->dbPath);
        $this->db->initSchema();
        $settings = json_decode(file_get_contents(__DIR__ . '/../../code/db/default.json'), true);
        $settings['postback']['s2s'] = [];
        $statuses = $settings['conversions']['statuses'];
        foreach ($statuses as &$status) {
            if ($status['name'] === 'Lead') {
                $status['aliases'][] = 'reg';
                $status['per_click'] = 'once';
            }
            if ($status['name'] === 'Purchase') {
                $status['aliases'][] = 'fd';
                $status['per_click'] = 'once';
            }
        }
        unset($status);
        $statuses[] = ['name' => 'rd2', 'aliases' => ['rd'], 'per_click' => 'unlimited'];
        $statuses[] = ['name' => 'dep_attempt', 'aliases' => ['dep_transaction_created'], 'per_click' => 'unlimited', 'revenue' => false, 'sets_click_status' => false];
        $settings['conversions']['statuses'] = $statuses;
        $this->db->seedCampaign(1, 'Test', $settings);
        $this->campaign = new Campaign(1, $settings);
    }

    protected function tearDown(): void
    {
        $this->db->cleanup();
    }

    private function send(string $clickid, string $status, float $payout = 0, ?string $tid = null): array
    {
        return (new ConversionService($this->db))->record($this->campaign, $clickid, $status, 'postback', $payout ?: null, 'USD', $tid);
    }

    public function testPartnerScenarioKeepsEveryStatusAndRevenueHonest(): void
    {
        $this->db->seedClicks([
            ['clickid' => 'a', 'userid' => 'u1', 'time' => 100],
            ['clickid' => 'b', 'userid' => 'u2', 'time' => 100],
        ]);
        foreach ([
            ['a', 'reg', 0, null], ['a', 'dep_transaction_created', 1.84, 't1'], ['a', 'dep_transaction_created', 0.74, 't2'],
            ['a', 'fd', 0.74, 't3'], ['a', 'dep_transaction_created', 0.74, 't4'], ['a', 'rd', 2.0, 't5'], ['a', 'rd', 3.0, 't6'],
            ['b', 'reg', 0, null], ['b', 'fd', 5.0, 't7'], ['b', 'dep_transaction_created', 9.0, 't8'],
        ] as [$clickid, $status, $payout, $tid]) {
            $this->assertTrue($this->send($clickid, $status, $payout, $tid)['accepted'], "$clickid $status");
        }

        // Once per click: a second registration or first deposit is refused even paid.
        $this->assertSame('status_limit', $this->send('a', 'reg')['code']);
        $this->assertSame('status_limit', $this->send('a', 'fd', 1.0, 't9')['code']);

        // Attempts never become the click's status and are not added to its payout.
        $this->assertSame('rd2', $this->db->get_click_by_clickid('a')['status']);
        $this->assertSame('Purchase', $this->db->get_click_by_clickid('b')['status']);
        $this->assertEqualsWithDelta(5.74, $this->db->get_click_by_clickid('a')['payout'], 0.001);

        // The first conversion of a click is its registration, not an attempt.
        $initial = array_values(array_filter($this->db->fetchConversions('a'), static fn(array $row): bool => (int)$row['is_initial'] === 1));
        $this->assertCount(1, $initial);
        $this->assertSame('Lead', $initial[0]['status']);

        $columns = [
            'clicks', 'conversion', 'hold', 'purchase', 'revenue',
            ['field' => 'status.rd2_count', 'title' => 'rd2', 'status' => 'rd2', 'calculation' => 'count', 'status_metric' => true],
            ['field' => 'status.rd2_payout', 'title' => 'rd2 $', 'status' => 'rd2', 'calculation' => 'payout', 'status_metric' => true],
            ['field' => 'status.attempt_count', 'title' => 'attempts', 'status' => 'dep_attempt', 'calculation' => 'count', 'status_metric' => true],
            ['field' => 'status.attempt_payout', 'title' => 'attempts $', 'status' => 'dep_attempt', 'calculation' => 'payout', 'status_metric' => true],
            ['field' => 'status.purchase_payout', 'title' => 'fd $', 'status' => 'Purchase', 'calculation' => 'payout', 'status_metric' => true],
        ];
        $row = $this->db->get_statistics($columns, [], 1, '0', '9999999999', 'UTC')[0];

        $this->assertSame(2, (int)$row['conversion']);
        $this->assertSame(2, (int)$row['hold'], 'both registrations stay counted after deposits');
        $this->assertSame(2, (int)$row['purchase'], 'first deposits stay counted after repeat deposits and attempts');
        $this->assertEqualsWithDelta(10.74, (float)$row['revenue'], 0.001, 'attempts are not revenue');
        $this->assertSame(2, (int)$row['status.rd2_count']);
        $this->assertEqualsWithDelta(5.0, (float)$row['status.rd2_payout'], 0.001);
        $this->assertSame(4, (int)$row['status.attempt_count']);
        $this->assertEqualsWithDelta(12.32, (float)$row['status.attempt_payout'], 0.001, 'attempt amounts stay visible in their own column');
        $this->assertEqualsWithDelta(5.74, (float)$row['status.purchase_payout'], 0.001);
    }

    public function testRevenueFlagAlsoCorrectsPastStatistics(): void
    {
        $this->db->seedClicks([['clickid' => 'a', 'userid' => 'u1', 'time' => 100]]);
        $settings = json_decode(file_get_contents(__DIR__ . '/../../code/db/default.json'), true);
        $this->db->seedConversions([
            ['clickid' => 'a', 'status' => 'Lead', 'time' => 110, 'is_initial' => true],
            ['clickid' => 'a', 'status' => 'dep_attempt', 'time' => 120, 'payout' => 7],
            ['clickid' => 'a', 'status' => 'Purchase', 'time' => 130, 'payout' => 3],
        ]);
        $row = $this->db->get_statistics(['revenue'], [], 1, '0', '9999999999', 'UTC')[0];
        $this->assertEqualsWithDelta(3.0, (float)$row['revenue'], 0.001, 'campaign settings mark dep_attempt as not revenue');

        $dashboard = $this->db->get_campaigns('0', '9999999999', ['revenue', 'purchase', 'hold']);
        $this->assertEqualsWithDelta(3.0, (float)$dashboard[0]['revenue'], 0.001);
        $this->assertSame(1, (int)$dashboard[0]['purchase']);
        $this->assertSame(1, (int)$dashboard[0]['hold']);
    }

    public function testPaidRepeatIsJudgedByHistoryNotByLatestStatus(): void
    {
        $settings = json_decode(file_get_contents(__DIR__ . '/../../code/db/default.json'), true);
        $settings['postback']['s2s'] = [];
        $settings['conversions']['statuses'][] = ['name' => 'Attempt', 'aliases' => ['attempt'], 'per_click' => 'unlimited', 'sets_click_status' => false, 'revenue' => false];
        $campaign = new Campaign(1, $settings);
        $this->db->seedClicks([['clickid' => 'a', 'userid' => 'u1']]);
        $service = new ConversionService($this->db);
        $this->assertTrue($service->record($campaign, 'a', 'purchase', 'postback', 10, 'USD', 't1')['accepted']);
        $this->assertTrue($service->record($campaign, 'a', 'attempt', 'postback')['accepted']);
        $this->assertTrue($service->record($campaign, 'a', 'lead', 'postback')['accepted']);
        // The latest status is Lead now, but the click already had Purchase.
        $this->assertSame('duplicate_status', $service->record($campaign, 'a', 'purchase', 'postback')['code']);
    }

    public function testSwitchingFlagsRestoresPastClicksWithoutTouchingHistory(): void
    {
        // History recorded while attempts still counted as revenue and click status.
        $settings = json_decode(file_get_contents(__DIR__ . '/../../code/db/default.json'), true);
        $settings['postback']['s2s'] = [];
        $settings['conversions']['statuses'][] = ['name' => 'dep_attempt', 'aliases' => ['attempt'], 'per_click' => 'unlimited'];
        $this->db->seedCampaign(2, 'Old', $settings);
        $old = new Campaign(2, $settings);
        $this->db->seedClicks([['clickid' => 'x', 'userid' => 'u9', 'campaign_id' => 2], ['clickid' => 'y', 'userid' => 'u8', 'campaign_id' => 2]]);
        $service = new ConversionService($this->db);
        foreach ([['x', 'attempt', 4.0, 'a1'], ['x', 'lead', 0, null], ['x', 'purchase', 2.0, 'p1'], ['x', 'attempt', 6.0, 'a2'], ['y', 'attempt', 1.0, 'a3']] as [$c, $st, $p, $t]) {
            $this->assertTrue($service->record($old, $c, $st, 'postback', $p ?: null, 'USD', $t)['accepted']);
        }
        $this->assertSame('dep_attempt', $this->db->get_click_by_clickid('x')['status']);
        $this->assertEqualsWithDelta(12.0, $this->db->get_click_by_clickid('x')['payout'], 0.001);
        $before = array_map(static fn(array $r): array => [$r['id'], $r['status'], $r['payout'], $r['time']], $this->db->fetchConversions('x'));

        $settings['conversions']['statuses'][4]['revenue'] = false;
        $settings['conversions']['statuses'][4]['sets_click_status'] = false;
        $this->assertTrue($this->db->save_campaign_settings(2, $settings, false, false));

        $this->assertSame('Purchase', $this->db->get_click_by_clickid('x')['status']);
        $this->assertEqualsWithDelta(2.0, $this->db->get_click_by_clickid('x')['payout'], 0.001);
        $this->assertNull($this->db->get_click_by_clickid('y')['status'], 'a click with only attempts has no funnel status');
        $this->assertEqualsWithDelta(0.0, $this->db->get_click_by_clickid('y')['payout'], 0.001);
        $after = $this->db->fetchConversions('x');
        $this->assertSame($before, array_map(static fn(array $r): array => [$r['id'], $r['status'], $r['payout'], $r['time']], $after), 'history rows are kept as they were');
        $this->assertSame(['Lead'], array_column(array_filter($after, static fn(array $r): bool => (int)$r['is_initial'] === 1), 'status'));

        $row = $this->db->get_statistics(['conversion', 'hold', 'purchase', 'revenue'], [], 2, '0', '9999999999', 'UTC')[0];
        $this->assertSame(1, (int)$row['conversion']);
        $this->assertSame(1, (int)$row['hold']);
        $this->assertSame(1, (int)$row['purchase']);
        $this->assertEqualsWithDelta(2.0, (float)$row['revenue'], 0.001);
    }

    public function testCatalogStoresFlagsOnlyWhenOff(): void
    {
        $base = array_map(static fn(ConversionStatus $s): array => $s->jsonSerialize(), ConversionSettings::defaultStatuses());
        $normalized = ConversionSettings::normalizeStatusCatalog(array_merge($base, [
            ['name' => 'Attempt', 'aliases' => [], 'revenue' => 'false', 'sets_click_status' => '0'],
            ['name' => 'Dep', 'aliases' => [], 'revenue' => 'true', 'sets_click_status' => true],
        ]));
        $byName = array_column($normalized['statuses'], null, 'name');
        $this->assertFalse($byName['Attempt']['revenue']);
        $this->assertFalse($byName['Attempt']['sets_click_status']);
        $this->assertArrayNotHasKey('revenue', $byName['Dep']);
        $this->assertArrayNotHasKey('sets_click_status', $byName['Dep']);
        $settings = ConversionSettings::fromArray(['statuses' => $normalized['statuses']]);
        $this->assertSame(['Attempt'], $settings->nonRevenueStatuses());
    }
}
