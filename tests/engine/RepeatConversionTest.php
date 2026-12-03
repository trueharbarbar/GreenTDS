<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TestDb.php';
require_once __DIR__ . '/../../code/conversion.php';
require_once __DIR__ . '/../../code/admin/campaignvalidation.php';

/**
 * Repeat statuses: Dep2 = 2nd Dep, Dep3 = 3rd Dep, Dep4+ = 4th and later.
 */
final class RepeatConversionTest extends TestCase
{
    private TestDb $db;
    private string $dbPath;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/greentds_repeat_' . uniqid() . '.db';
        $this->db = new TestDb($this->dbPath);
        $this->db->initSchema();
        $this->db->seedCampaign();
    }

    protected function tearDown(): void
    {
        $this->db->cleanup();
    }

    private function campaign(array $extraStatuses): Campaign
    {
        $settings = json_decode(file_get_contents(__DIR__ . '/../../code/db/default.json'), true);
        $settings['postback']['s2s'] = [];
        foreach ($extraStatuses as $status) {
            $settings['conversions']['statuses'][] = $status;
        }
        return new Campaign(1, $settings);
    }

    private function depositCampaign(): Campaign
    {
        return $this->campaign([
            ['name' => 'Dep', 'aliases' => ['dep', 'deposit']],
            ['name' => 'Dep2', 'aliases' => [], 'repeat' => ['of' => 'dep', 'number' => 2]],
            ['name' => 'Dep3', 'aliases' => [], 'repeat' => ['of' => 'Dep', 'number' => 3]],
            ['name' => 'Dep4Plus', 'aliases' => [], 'repeat' => ['of' => 'Dep', 'number' => '4', 'and_later' => 'true']],
            ['name' => 'DepAttempt', 'aliases' => ['dep_attempt', 'attempt']],
        ]);
    }

    public function testRepeatsOfBaseStatusGetTheirOwnStatuses(): void
    {
        $this->db->seedClicks([['clickid' => 'c1', 'userid' => 'u1', 'flow' => 'Flow 1']]);
        $campaign = $this->depositCampaign();
        $service = new ConversionService($this->db);

        $statuses = [];
        foreach (['t1', 't2', 't3', 't4', 't5'] as $index => $tid) {
            $result = $service->record($campaign, 'c1', 'deposit', 'postback', 10 + $index, 'USD', $tid);
            $this->assertTrue($result['accepted'], json_encode($result));
            $statuses[] = $result['status'];
        }

        $this->assertSame(['Dep', 'Dep2', 'Dep3', 'Dep4Plus', 'Dep4Plus'], $statuses);
        $rows = $this->db->fetchConversions('c1');
        $this->assertSame(['Dep', 'Dep2', 'Dep3', 'Dep4Plus', 'Dep4Plus'], array_column($rows, 'status'));
        $this->assertSame(['deposit', 'deposit', 'deposit', 'deposit', 'deposit'], array_column($rows, 'raw_status'));
        $this->assertSame('Dep4Plus', $this->db->get_click_by_clickid('c1')['status']);
        $this->assertEqualsWithDelta(60, $this->db->get_click_by_clickid('c1')['payout'], 0.001);
    }

    public function testOtherStatusesDoNotCountAsRepeats(): void
    {
        $this->db->seedClicks([['clickid' => 'c1', 'userid' => 'u1', 'flow' => 'Flow 1']]);
        $campaign = $this->depositCampaign();
        $service = new ConversionService($this->db);

        $this->assertTrue($service->record($campaign, 'c1', 'lead', 'postback')['accepted']);
        $this->assertTrue($service->record($campaign, 'c1', 'attempt', 'postback')['accepted']);
        $first = $service->record($campaign, 'c1', 'dep', 'postback', 50, 'USD', 'a');
        $this->assertSame('Dep', $first['status']);
        $second = $service->record($campaign, 'c1', 'dep', 'postback', 20, 'USD', 'b');
        $this->assertSame('Dep2', $second['status']);
    }

    public function testRepeatWithoutPayoutOrWithUsedTidIsRejected(): void
    {
        $this->db->seedClicks([['clickid' => 'c1', 'userid' => 'u1', 'flow' => 'Flow 1']]);
        $campaign = $this->depositCampaign();
        $service = new ConversionService($this->db);

        $this->assertTrue($service->record($campaign, 'c1', 'dep', 'postback', 10, 'USD', 't1')['accepted']);
        $this->assertSame('duplicate_tid', $service->record($campaign, 'c1', 'dep', 'postback', 10, 'USD', 't1')['code']);
        $this->assertSame('duplicate_status', $service->record($campaign, 'c1', 'dep', 'postback')['code']);
        $this->assertSame('tid_required', $service->record($campaign, 'c1', 'dep', 'postback', 5)['code']);
        $this->assertCount(1, $this->db->fetchConversions('c1'));
    }

    public function testRepeatPlanCoversOnlyTheBaseFamily(): void
    {
        $this->db->seedClicks([['clickid' => 'c1', 'userid' => 'u1', 'flow' => 'Flow 1']]);
        $campaign = $this->depositCampaign();
        $plan = $campaign->conversions->repeatPlan('Dep');
        $this->assertSame(['Dep', 'Dep2', 'Dep3', 'Dep4Plus'], $plan['family']);
        $this->assertNull($campaign->conversions->repeatPlan('Dep2'));
        $this->assertNull($campaign->conversions->repeatPlan('Lead'));
    }

    public function testStatusForOccurrencePrefersExactRuleThenHighestAndLater(): void
    {
        $plan = [
            'base' => 'Dep',
            'family' => ['Dep', 'Redep', 'Dep3'],
            'rules' => [
                ['name' => 'Redep', 'number' => 2, 'and_later' => true],
                ['name' => 'Dep3', 'number' => 3, 'and_later' => false],
            ],
        ];
        $this->assertSame('Redep', ConversionSettings::statusForOccurrence($plan, 2));
        $this->assertSame('Dep3', ConversionSettings::statusForOccurrence($plan, 3));
        $this->assertSame('Redep', ConversionSettings::statusForOccurrence($plan, 4));

        $onlyExact = ['base' => 'Dep', 'family' => ['Dep', 'Dep2'], 'rules' => [['name' => 'Dep2', 'number' => 2, 'and_later' => false]]];
        $this->assertSame('Dep', ConversionSettings::statusForOccurrence($onlyExact, 3));
    }

    public function testCatalogValidatesRepeatRules(): void
    {
        $base = array_map(
            static fn(ConversionStatus $status): array => $status->jsonSerialize(),
            ConversionSettings::defaultStatuses()
        );
        $base[] = ['name' => 'Dep', 'aliases' => ['dep']];

        $normalized = ConversionSettings::normalizeStatusCatalog(array_merge($base, [
            ['name' => 'Dep2', 'aliases' => '', 'repeat' => ['of' => 'dep', 'number' => '2']],
            ['name' => 'Plain', 'aliases' => '', 'repeat' => ['of' => '', 'number' => '']],
        ]));
        $byName = array_column($normalized['statuses'], null, 'name');
        $this->assertSame(['of' => 'Dep', 'number' => 2, 'and_later' => false], $byName['Dep2']['repeat']);
        $this->assertArrayNotHasKey('repeat', $byName['Plain']);

        $invalid = [
            'unknown' => [['name' => 'X2', 'aliases' => [], 'repeat' => ['of' => 'Nope', 'number' => 2]]],
            'itself' => [['name' => 'X2', 'aliases' => [], 'repeat' => ['of' => 'X2', 'number' => 2]]],
            'number' => [['name' => 'X2', 'aliases' => [], 'repeat' => ['of' => 'Dep', 'number' => 1]]],
            'chain' => [
                ['name' => 'Dep2', 'aliases' => [], 'repeat' => ['of' => 'Dep', 'number' => 2]],
                ['name' => 'Dep3', 'aliases' => [], 'repeat' => ['of' => 'Dep2', 'number' => 3]],
            ],
            'slot' => [
                ['name' => 'Dep2', 'aliases' => [], 'repeat' => ['of' => 'Dep', 'number' => 2]],
                ['name' => 'Redep', 'aliases' => [], 'repeat' => ['of' => 'Dep', 'number' => 2]],
            ],
        ];
        foreach ($invalid as $case => $rows) {
            try {
                ConversionSettings::normalizeStatusCatalog(array_merge($base, $rows));
                $this->fail("Expected '{$case}' repeat rule to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $builtIn = $base;
        $builtIn[0]['repeat'] = ['of' => 'Dep', 'number' => 2];
        $this->expectException(InvalidArgumentException::class);
        ConversionSettings::normalizeStatusCatalog($builtIn);
    }

    public function testOnceStatusAcceptsOnlyOneConversionPerClick(): void
    {
        $this->db->seedClicks([['clickid' => 'c1', 'userid' => 'u1', 'flow' => 'Flow 1']]);
        $campaign = $this->campaign([
            ['name' => 'Reg', 'aliases' => ['reg'], 'per_click' => 'once'],
            ['name' => 'Dep', 'aliases' => ['dep'], 'per_click' => 'once'],
            ['name' => 'Dep2', 'aliases' => [], 'repeat' => ['of' => 'Dep', 'number' => 2]],
        ]);
        $service = new ConversionService($this->db);

        $this->assertTrue($service->record($campaign, 'c1', 'reg', 'postback')['accepted']);
        $this->assertTrue($service->record($campaign, 'c1', 'lead', 'postback')['accepted']);
        // Status moved on to Lead, but Reg stays once per click, even paid with a new tid.
        $this->assertSame('status_limit', $service->record($campaign, 'c1', 'reg', 'postback', 5, 'USD', 'r2')['code']);
        $this->assertTrue($service->record($campaign, 'c1', 'dep', 'postback', 10, 'USD', 'd1')['accepted']);
        $this->assertSame('status_limit', $service->record($campaign, 'c1', 'dep', 'postback', 10, 'USD', 'd2')['code']);
        $this->assertSame(['Reg', 'Lead', 'Dep'], array_column($this->db->fetchConversions('c1'), 'status'));
    }

    public function testStatusLimitIsAConflictForIncomingPostbacks(): void
    {
        $this->assertMatchesRegularExpression(
            "/'status_limit'[^\\n]*=> 409/",
            (string)file_get_contents(__DIR__ . '/../../code/api/postback.php')
        );
    }

    public function testUnlimitedStatusAcceptsRepeatsWithoutPayout(): void
    {
        $this->db->seedClicks([['clickid' => 'c1', 'userid' => 'u1', 'flow' => 'Flow 1']]);
        $campaign = $this->campaign([
            ['name' => 'DepAttempt', 'aliases' => ['attempt'], 'per_click' => 'unlimited'],
        ]);
        $service = new ConversionService($this->db);

        $this->assertTrue($service->record($campaign, 'c1', 'attempt', 'postback')['accepted']);
        $this->assertTrue($service->record($campaign, 'c1', 'attempt', 'postback')['accepted']);
        $this->assertTrue($service->record($campaign, 'c1', 'attempt', 'postback', 0, 'USD', 'x1')['accepted']);
        $this->assertSame('duplicate_tid', $service->record($campaign, 'c1', 'attempt', 'postback', 0, 'USD', 'x1')['code']);
        $rows = $this->db->fetchConversions('c1');
        $this->assertCount(3, $rows);
        $this->assertSame([1, 2, 3], array_map('intval', array_column($rows, 'status_occurrence')));
    }

    public function testPerClickModeIsValidatedAndStoredOnlyWhenNotDefault(): void
    {
        $base = array_map(
            static fn(ConversionStatus $status): array => $status->jsonSerialize(),
            ConversionSettings::defaultStatuses()
        );
        $normalized = ConversionSettings::normalizeStatusCatalog(array_merge($base, [
            ['name' => 'A', 'aliases' => [], 'per_click' => 'ONCE'],
            ['name' => 'B', 'aliases' => [], 'per_click' => 'paid_repeats'],
        ]));
        $byName = array_column($normalized['statuses'], null, 'name');
        $this->assertSame('once', $byName['A']['per_click']);
        $this->assertArrayNotHasKey('per_click', $byName['B']);
        $this->assertArrayNotHasKey('per_click', $byName['Lead']);

        $this->expectException(InvalidArgumentException::class);
        ConversionSettings::normalizeStatusCatalog(array_merge($base, [['name' => 'C', 'aliases' => [], 'per_click' => 'twice']]));
    }

    public function testRepeatRuleSurvivesSaveAndReload(): void
    {
        $input = ['conversions' => ['statuses' => array_merge(
            array_map(static fn(ConversionStatus $s): array => $s->jsonSerialize(), ConversionSettings::defaultStatuses()),
            [
                ['name' => 'Dep', 'aliases' => 'dep'],
                ['name' => 'Dep2', 'aliases' => '', 'repeat' => ['of' => 'Dep', 'number' => '2', 'and_later' => 'false']],
            ]
        )]];
        $this->assertNull(normalize_conversion_input($input));
        $saved = json_decode(json_encode(ConversionSettings::fromArray($input['conversions'])), true);
        $reloaded = new Campaign(1, ['conversions' => $saved] + json_decode(file_get_contents(__DIR__ . '/../../code/db/default.json'), true));
        $dep2 = null;
        foreach ($reloaded->conversions->statuses as $status) {
            if ($status->name === 'Dep2') {
                $dep2 = $status;
            }
        }
        $this->assertNotNull($dep2);
        $this->assertSame(['of' => 'Dep', 'number' => 2, 'and_later' => false], $dep2->repeat);
    }
}
