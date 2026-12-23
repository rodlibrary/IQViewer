<?php

use PHPUnit\Framework\TestCase;
use App\Libraries\Charts\ChartQueryBuilder;
use App\Libraries\Charts\StarterCharts;
use App\Libraries\Sentiment\SentimentColumnPicker;

/**
 * Every ready-made analytics chart must be accepted by the builder it will run on.
 */
class AnalyticsStartersUnitTest extends TestCase
{
    private $comm = [
        'id' => 'int(10) unsigned', 'communication_id' => 'int(11)', 'address_id' => 'int(11)', 'communication_type' => 'varchar(30)',
        'communication_code' => 'varchar(30)', 'status' => 'varchar(30)', 'date_in' => 'int(11)', 'date_out' => 'int(11)', 'text' => 'longtext',
    ];
    private $addr = [
        'id' => 'int(10) unsigned', 'address_id' => 'int(11)', 'city' => 'varchar(40)', 'state_code' => 'varchar(30)', 'county' => 'varchar(40)',
    ];
    private $cfg = ['blocked_columns' => ['/name/i', '/text/i', '/zip/i'], 'min_cell_size' => 10];
    private $sent = ['table_id' => 7, 'table' => 'sentiment_scores'];

    private function ids(array $starters) { return array_column($starters, 'id'); }

    public function testSingleTableStartersAllNormalize()
    {
        foreach ([null, $this->sent] as $sent) {
            $b = new ChartQueryBuilder('2A1', $this->comm, $this->cfg, null, $sent);
            foreach (StarterCharts::forColumns(array_keys($b->usableColumns())) as $s) {
                $this->assertNotEmpty($b->query($b->normalize($s['spec']), []) ['sql'], $s['id']);
            }
        }
        $b = new ChartQueryBuilder('1B1', $this->addr, $this->cfg);
        $ids = $this->ids(StarterCharts::forColumns(array_keys($b->usableColumns())));
        foreach (['addresses_state_map', 'addresses_county_map', 'iowa_addresses_county_map'] as $id) {
            $this->assertContains($id, $ids);
        }
        foreach (StarterCharts::forColumns(array_keys($b->usableColumns())) as $s) {
            $b->query($b->normalize($s['spec']), []);
        }
    }

    public function testSentimentStartersOnlyWhenScored()
    {
        $plain = new ChartQueryBuilder('2A1', $this->comm, $this->cfg);
        $scored = new ChartQueryBuilder('2A1', $this->comm, $this->cfg, null, $this->sent);
        $this->assertNotContains('sentiment_by_topic', $this->ids(StarterCharts::forColumns(array_keys($plain->usableColumns()))));
        $this->assertContains('sentiment_by_topic', $this->ids(StarterCharts::forColumns(array_keys($scored->usableColumns()))));
    }

    public function testJoinStartersIncludingIowaRunOnTheBuilder()
    {
        $j = ['table' => '1B1', 'columns' => $this->addr];
        $b = new ChartQueryBuilder('2A1', $this->comm, $this->cfg, $j, $this->sent);
        $starters = StarterCharts::forJoin(array_keys($b->usableColumns('a')), array_keys($b->usableColumns('b')));
        $ids = $this->ids($starters);
        foreach (['iowa_comms_county_map', 'iowa_topics_by_county', 'iowa_topics_by_county_row', 'iowa_counties_by_year',
                  'iowa_sentiment_county_map', 'iowa_sentiment_by_county_topic', 'comms_state_map'] as $id) {
            $this->assertContains($id, $ids);
        }
        foreach ($starters as $s) {
            $q = $b->query($b->normalize($s['spec']), ['a' => [], 'b' => []]);
            $this->assertStringContainsString('JOIN', $q['sql'], $s['id']);
        }
    }

    public function testSentimentJoinStartersAreNotOfferedWhenTheScoredTableIsTheJoinedOne()
    {
        $b = new ChartQueryBuilder('1B1', $this->addr, $this->cfg, ['table' => '2A1', 'columns' => $this->comm]);
        $ids = $this->ids(StarterCharts::forJoin(array_keys($b->usableColumns('a')), array_keys($b->usableColumns('b'))));
        $this->assertNotContains('iowa_sentiment_county_map', $ids);
        $this->assertContains('iowa_topics_by_county', $ids);   // plain charts still work in either orientation
    }

    public function testColumnPicker()
    {
        $this->assertSame('Text', SentimentColumnPicker::pick(['id' => 'int', 'Notes' => 'longtext', 'Text' => 'longtext']));
        $this->assertSame('Notes', SentimentColumnPicker::pick(['id' => 'int', 'Notes' => 'text', 'x' => 'varchar']));
        $this->assertNull(SentimentColumnPicker::pick(['id' => 'int', 'x' => 'varchar']));
        $this->assertTrue(SentimentColumnPicker::valid(['Text' => 'longtext'], 'Text'));
        $this->assertFalse(SentimentColumnPicker::valid(['x' => 'varchar'], 'x'));
        $this->assertFalse(SentimentColumnPicker::valid(['x' => 'text'], 'y; DROP TABLE'));
    }
}
