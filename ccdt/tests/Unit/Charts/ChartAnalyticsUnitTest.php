<?php

use PHPUnit\Framework\TestCase;
use App\Libraries\Charts\ChartQueryBuilder;
use App\Libraries\Charts\ChartSpecException;

/**
 * Tests for the heatmap, map, weekday / month-of-year and sentiment additions to the
 * chart spec -> SQL builder. Pure PHP, no database.
 */
class ChartAnalyticsUnitTest extends TestCase
{
    private function comm() {
        return [
            'id' => 'int(10) unsigned', 'communication_id' => 'int(11)', 'address_id' => 'int(11)',
            'communication_type' => 'varchar(30)', 'communication_code' => 'varchar(30)', 'status' => 'varchar(30)',
            'date_in' => 'int(11)', 'date_out' => 'int(11)', 'text' => 'longtext',
        ];
    }

    private function addr() {
        return [
            'id' => 'int(10) unsigned', 'address_id' => 'int(11)', 'city' => 'varchar(40)', 'state_code' => 'varchar(30)',
            'county' => 'varchar(40)', 'zip_code' => 'varchar(10)',
        ];
    }

    private $config = ['blocked_columns' => ['/name/i', '/text/i', '/zip/i'], 'min_cell_size' => 10];

    private function builder(array $join = null, array $sentiment = null, array $config = []) {
        return new ChartQueryBuilder('2A1', $this->comm(), array_merge($this->config, $config), $join, $sentiment);
    }

    private function withAddress(array $sentiment = null) {
        return $this->builder(['table' => '1B1', 'columns' => $this->addr()], $sentiment);
    }

    private function scored() {
        return ['table_id' => 7, 'table' => 'sentiment_scores'];
    }

    private function assertRejected($message, callable $fn) {
        try {
            $fn();
        } catch (ChartSpecException $e) {
            $this->assertStringContainsStringIgnoringCase($message, $e->getMessage());
            return;
        }
        $this->fail("Expected ChartSpecException containing '{$message}'");
    }

    // ---------------------------------------------------------------- weekday / month of year

    public function testWeekdayBarCountsByDayOfWeek() {
        $b = $this->builder();
        $spec = $b->normalize(['chart' => 'bar', 'x' => ['column' => 'date_in', 'bucket' => 'weekday'], 'measure' => ['fn' => 'count']]);
        $this->assertSame('cycle', $spec['x']['kind']);
        $q = $b->query($spec);
        $this->assertStringContainsString("WEEKDAY(IF(DAY(STR_TO_DATE(CAST(`date_in` AS CHAR), '%Y%m%d')) <= DAY(LAST_DAY(", $q['sql']);
        $this->assertStringContainsString('ORDER BY 1 ASC', $q['sql']);                       // calendar order, not "biggest first"
        $this->assertStringContainsString('IS NOT NULL', $q['sql']);                          // impossible dates are left out
        $this->assertStringContainsString('BETWEEN 19000101 AND 20991231', $q['sql']);
    }

    public function testShapeShowsEveryWeekdayInOrderEvenWithNoRecords() {
        $b = $this->builder();
        $spec = $b->normalize(['chart' => 'bar', 'x' => ['column' => 'date_in', 'bucket' => 'weekday'], 'measure' => ['fn' => 'count']]);
        $shaped = $b->shape([['x' => 4, 'v' => 50, 'n' => 50], ['x' => 0, 'v' => 80, 'n' => 80]], $spec);
        $this->assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], $shaped['x']);
        $this->assertSame([80, 0, 0, 0, 50, 0, 0], $shaped['series'][0]['values']);
        $this->assertSame('category', $shaped['x_kind']);
        $this->assertSame('Date In (weekday)', $shaped['x_label']);
    }

    public function testMonthOfYearUsesCalendarOrderAndSuppressesSmallMonths() {
        $b = $this->builder();
        $spec = $b->normalize(['chart' => 'bar', 'x' => ['column' => 'date_in', 'bucket' => 'month_of_year'], 'measure' => ['fn' => 'count']]);
        $this->assertStringContainsString('(FLOOR(CAST(`date_in` AS UNSIGNED) / 100) % 100) AS x', $b->query($spec)['sql']);
        $shaped = $b->shape([['x' => 12, 'v' => 40, 'n' => 40], ['x' => 1, 'v' => 3, 'n' => 3]], $spec);
        $this->assertSame(12, count($shaped['x']));
        $this->assertSame('Jan', $shaped['x'][0]);
        $this->assertNull($shaped['series'][0]['values'][0]);                                  // 3 records: hidden
        $this->assertSame(40, $shaped['series'][0]['values'][11]);
        $this->assertSame(1, $shaped['suppressed']);
    }

    public function testWeekdayAsHeatmapAcrossCategories() {
        $b = $this->builder();
        $spec = $b->normalize(['chart' => 'heatmap', 'x' => ['column' => 'date_in', 'bucket' => 'weekday'],
                               'group' => ['column' => 'communication_type'], 'measure' => ['fn' => 'count']]);
        $this->assertSame(['group'], $b->lookups($spec));
    }

    public function testCycleGroupingsAreRefusedWhereTheyMakeNoSense() {
        $b = $this->builder();
        $this->assertRejected('bar, stacked and heatmap', function () use ($b) {
            $b->normalize(['chart' => 'line', 'x' => ['column' => 'date_in', 'bucket' => 'weekday'], 'measure' => ['fn' => 'count']]);
        });
        $this->assertRejected('bar, stacked and heatmap', function () use ($b) {
            $b->normalize(['chart' => 'map', 'x' => ['column' => 'date_in', 'bucket' => 'weekday'], 'measure' => ['fn' => 'count']]);
        });
    }

    // ---------------------------------------------------------------- heatmaps

    private function topicHeatmap(array $extra = []) {
        return array_merge(['chart' => 'heatmap', 'x' => ['column' => 'date_in', 'bucket' => 'month'],
                            'group' => ['column' => 'communication_code'], 'measure' => ['fn' => 'count']], $extra);
    }

    public function testHeatmapRowsDefaultToTwentyFiveAndAreCapped() {
        $b = $this->builder();
        $this->assertSame(25, $b->normalize($this->topicHeatmap())['rows']);
        $this->assertSame(99, $b->normalize($this->topicHeatmap(['rows' => 99]))['rows']);
        $this->assertSame(100, $b->normalize($this->topicHeatmap(['rows' => 5000]))['rows']);
        $this->assertSame(2, $b->normalize($this->topicHeatmap(['rows' => 0]))['rows']);
        $this->assertNull($b->normalize(['chart' => 'bar', 'x' => ['column' => 'status'], 'measure' => ['fn' => 'count']])['rows']);
    }

    public function testHeatmapRowCountDrivesTheTopValuesLookupAndTheLimit() {
        $b = $this->builder();
        $spec = $b->normalize($this->topicHeatmap(['rows' => 40]));
        $top = $b->topValuesQuery($spec, 'group');
        $this->assertStringContainsString('LIMIT 40', $top['sql']);
        $q = $b->query($spec, ['group' => ['A', 'B']]);
        $this->assertStringContainsString('LIMIT ' . (2000 * 41), $q['sql']);                  // buckets x (rows + Other)

        $line = $b->normalize(['chart' => 'line', 'x' => ['column' => 'date_in', 'bucket' => 'month'],
                               'group' => ['column' => 'communication_code'], 'measure' => ['fn' => 'count']]);
        $this->assertStringContainsString('LIMIT 8', $b->topValuesQuery($line, 'group')['sql']);   // other charts: unchanged
    }

    public function testHeatmapScaleIsValidated() {
        $b = $this->builder();
        $this->assertSame('row', $b->normalize($this->topicHeatmap(['scale' => 'row']))['scale']);
        $this->assertSame('none', $b->normalize($this->topicHeatmap())['scale']);
        $this->assertRejected('scale', function () use ($b) {
            $b->normalize($this->topicHeatmap(['scale' => 'banana']));
        });
        $shaped = $b->shape([['x' => 202001, 'g' => 'A', 'v' => 20, 'n' => 20]], $b->normalize($this->topicHeatmap(['scale' => 'row'])));
        $this->assertSame('row', $shaped['scale']);
        $this->assertSame('sequential', $shaped['palette']);
    }

    public function testTooManyHeatmapColumnsIsExplainedNotDrawn() {
        $b = $this->builder(null, null, ['max_heatmap_cols' => 24]);
        $spec = $b->normalize($this->topicHeatmap());
        $rows = [];
        foreach ([2018, 2019, 2020] as $y) {
            for ($m = 1; $m <= 12; $m++) {
                $rows[] = ['x' => $y * 100 + $m, 'g' => 'A', 'v' => 20, 'n' => 20];
            }
        }
        $this->assertRejected('by year', function () use ($b, $rows, $spec) {
            $b->shape($rows, $spec);
        });
    }

    // ---------------------------------------------------------------- maps

    private function stateMap(array $extra = []) {
        return array_merge(['chart' => 'map', 'geo' => 'state', 'x' => ['column' => 'state_code', 'src' => 'b'],
                            'measure' => ['fn' => 'count']], $extra);
    }

    private function countyMap(array $extra = []) {
        return array_merge(['chart' => 'map', 'geo' => 'county', 'x' => ['column' => 'county', 'src' => 'b'],
                            'group' => ['column' => 'state_code', 'src' => 'b'], 'measure' => ['fn' => 'count'],
                            'join' => ['left' => 'address_id', 'right' => 'address_id']], $extra);
    }

    public function testStateMapQueryKeepsEveryPlace() {
        $b = $this->withAddress();
        $spec = $b->normalize($this->stateMap(['join' => ['left' => 'address_id', 'right' => 'address_id']]));
        $this->assertSame('state', $spec['geo']);
        $this->assertSame([], $b->lookups($spec));                                              // nothing folded into "Other"
        $q = $b->query($spec);
        $this->assertStringContainsString('ORDER BY v DESC, 1 ASC LIMIT 4000', $q['sql']);
        $this->assertStringNotContainsString("'Other'", $q['sql']);
        $this->assertStringContainsString('GROUP BY 1', $q['sql']);
    }

    public function testCountyMapNeedsTheStateField() {
        $b = $this->withAddress();
        $spec = $this->countyMap();
        unset($spec['group']);
        $this->assertRejected('state field', function () use ($b, $spec) {
            $b->normalize($spec);
        });
        $ok = $b->normalize($this->countyMap());
        $q = $b->query($ok);
        $this->assertStringContainsString('GROUP BY 1, 2', $q['sql']);
        $this->assertMatchesRegularExpression('/AS x, COALESCE\(NULLIF\(TRIM\(CAST\(b\.`state_code` AS CHAR\)\), \'\'\), \'\(blank\)\'\) AS g, COUNT/', $q['sql']);
    }

    public function testStateMapsCannotBeSplitOrZoomed() {
        $b = $this->withAddress();
        $join = ['join' => ['left' => 'address_id', 'right' => 'address_id']];
        $this->assertRejected('not split', function () use ($b, $join) {
            $b->normalize($this->stateMap($join + ['group' => ['column' => 'county', 'src' => 'b']]));
        });
        $this->assertRejected('county maps', function () use ($b, $join) {
            $b->normalize($this->stateMap($join + ['region' => 'IA']));
        });
    }

    public function testRegionIsAPlainStateNameOrCode() {
        $b = $this->withAddress();
        $this->assertSame('IA', $b->normalize($this->countyMap(['region' => ' IA ']))['region']);
        $this->assertSame('IA', $b->normalize($this->countyMap(['region' => 'Iowa']))['region']);   // a name becomes the code
        $this->assertSame('MO', $b->normalize($this->countyMap(['region' => 'missouri']))['region']);
        $this->assertNull($b->normalize($this->countyMap(['region' => '']))['region']);
        foreach (["IA'; DROP TABLE x;--", '<script>', 'A', str_repeat('x', 40), '12', 'Narnia', 'PR', 'Iowa County'] as $bad) {
            $this->assertRejected('two-letter code', function () use ($b, $bad) {
                $b->normalize($this->countyMap(['region' => $bad]));
            });
        }
    }

    public function testMapPlaceFieldMustBeTextNotADateOrANumber() {
        $b = $this->withAddress();
        $join = ['join' => ['left' => 'address_id', 'right' => 'address_id']];
        $this->assertRejected('not a date', function () use ($b, $join) {
            $b->normalize($this->stateMap($join + ['x' => ['column' => 'date_in', 'bucket' => 'month']]));
        });
        $this->assertRejected('numeric', function () use ($b, $join) {
            $b->normalize($this->stateMap($join + ['x' => ['column' => 'date_in']]));
        });
    }

    public function testZipCodeCannotBeMapped() {
        // zip is on the blocked list: it identifies people too closely
        $b = $this->withAddress();
        $this->assertRejected('cannot be used', function () use ($b) {
            $b->normalize($this->stateMap(['x' => ['column' => 'zip_code', 'src' => 'b'], 'join' => ['left' => 'address_id', 'right' => 'address_id']]));
        });
    }

    public function testMapShapeHidesSmallPlacesAndSortsByValue() {
        $b = $this->withAddress();
        $spec = $b->normalize($this->countyMap(['region' => 'IA']));
        $shaped = $b->shape([
            ['x' => 'Polk', 'g' => 'IA', 'v' => 120, 'n' => 120],
            ['x' => 'Story', 'g' => 'IA', 'v' => 45, 'n' => 45],
            ['x' => 'Adams', 'g' => 'IA', 'v' => 4, 'n' => 4],           // too few records
        ], $spec);
        $this->assertSame('map', $shaped['chart']);
        $this->assertSame('county', $shaped['geo']);
        $this->assertSame('IA', $shaped['region']);
        $this->assertSame('sum', $shaped['agg']);
        $this->assertSame(1, $shaped['suppressed']);
        $this->assertSame(['Polk', 'Story'], array_column($shaped['places'], 'name'));
        $this->assertSame(['IA', 'IA'], array_column($shaped['places'], 'state'));
        $this->assertSame(['Polk, IA', 'Story, IA'], $shaped['x']);               // the table under the chart
        $this->assertEquals([120, 45], $shaped['series'][0]['values']);
        $this->assertSame('Records by County (IA)', $shaped['title']);
    }

    public function testStateMapShapeHasNoStateColumn() {
        $b = $this->withAddress();
        $spec = $b->normalize($this->stateMap(['join' => ['left' => 'address_id', 'right' => 'address_id']]));
        $shaped = $b->shape([['x' => 'WV', 'v' => 30, 'n' => 30], ['x' => '(blank)', 'v' => 12, 'n' => 12]], $spec);
        $this->assertSame([null, null], array_column($shaped['places'], 'state'));
        $this->assertSame(['WV', '(blank)'], $shaped['x']);
        $this->assertSame('State Code', $shaped['x_label']);
    }

    public function testAverageMapsCombineByWeightedMean() {
        $b = $this->withAddress();
        $spec = $b->normalize($this->stateMap(['measure' => ['fn' => 'avg', 'column' => 'communication_id'],
                                               'join' => ['left' => 'address_id', 'right' => 'address_id']]));
        $this->assertSame('mean', $b->shape([['x' => 'WV', 'v' => 3.5, 'n' => 20]], $spec)['agg']);
    }

    // ---------------------------------------------------------------- sentiment

    public function testScoredTablesOfferTheTwoVirtualFields() {
        $cols = $this->builder(null, $this->scored())->usableColumns();
        $this->assertArrayHasKey('sentiment_score', $cols);
        $this->assertArrayHasKey('sentiment_label', $cols);
        $this->assertTrue($cols['sentiment_score']['numeric']);
        $this->assertFalse($cols['sentiment_label']['numeric']);
        $this->assertTrue($cols['sentiment_score']['virtual']);
        $this->assertArrayNotHasKey('sentiment_score', $this->builder()->usableColumns());      // unscored table: not offered
        $this->assertArrayNotHasKey('sentiment_score', $this->withAddress($this->scored())->usableColumns('b'));
    }

    public function testVirtualFieldsAreRefusedWhenTheTableIsNotScored() {
        $b = $this->builder();
        $this->assertRejected('unknown column', function () use ($b) {
            $b->normalize(['chart' => 'bar', 'x' => ['column' => 'sentiment_label'], 'measure' => ['fn' => 'count']]);
        });
    }

    public function testAverageSentimentByMonthJoinsTheScores() {
        $b = $this->builder(null, $this->scored());
        $spec = $b->normalize(['chart' => 'line', 'x' => ['column' => 'date_in', 'bucket' => 'month'],
                               'measure' => ['fn' => 'avg', 'column' => 'sentiment_score']]);
        $q = $b->query($spec);
        $this->assertStringContainsString('FROM `2A1` a JOIN `sentiment_scores` s ON s.`table_id` = 7 AND s.`record_id` = a.`id`', $q['sql']);
        $this->assertStringContainsString('AVG(s.`score`) AS v', $q['sql']);
        $this->assertStringContainsString('CAST(a.`date_in` AS UNSIGNED)', $q['sql']);          // real columns are qualified with the alias
        $this->assertSame('Average Sentiment Score', $b->shape([['x' => 202001, 'v' => 0.25, 'n' => 30]], $spec)['y_label']);
        $this->assertSame('diverging', $b->shape([['x' => 202001, 'v' => 0.25, 'n' => 30]], $spec)['palette']);
    }

    public function testChartsThatDoNotUseSentimentDoNotJoinTheScores() {
        $b = $this->builder(null, $this->scored());
        $spec = $b->normalize(['chart' => 'bar', 'x' => ['column' => 'status'], 'measure' => ['fn' => 'count']]);
        $sql = $b->query($spec)['sql'];
        $this->assertStringNotContainsString('sentiment_scores', $sql);                          // so counts still cover every record
        $this->assertStringContainsString('FROM `2A1` a', $sql);
    }

    public function testSentimentLabelIsAThresholdedCase() {
        $b = $this->builder(null, $this->scored(), ['sentiment' => ['label_threshold' => 0.25]]);
        $spec = $b->normalize(['chart' => 'stacked', 'x' => ['column' => 'date_in', 'bucket' => 'year'],
                               'group' => ['column' => 'sentiment_label'], 'measure' => ['fn' => 'count']]);
        $q = $b->query($spec, ['group' => ['Positive', 'Neutral', 'Negative']]);
        $this->assertStringContainsString("CASE WHEN s.`score` >= 0.2500 THEN 'Positive' WHEN s.`score` <= -0.2500 THEN 'Negative' ELSE 'Neutral' END", $q['sql']);
        $this->assertStringContainsString('JOIN `sentiment_scores` s', $q['sql']);
    }

    public function testSentimentCombinesWithAnotherTable() {
        $b = $this->withAddress($this->scored());
        $spec = $b->normalize(['chart' => 'hbar', 'x' => ['column' => 'county', 'src' => 'b'],
                               'measure' => ['fn' => 'avg', 'column' => 'sentiment_score'],
                               'join' => ['left' => 'address_id', 'right' => 'address_id'], 'limit' => 20]);
        $sql = $b->query($spec)['sql'];
        $this->assertStringContainsString('FROM `2A1` a JOIN `1B1` b ON a.`address_id` = b.`address_id` JOIN `sentiment_scores` s', $sql);
    }

    public function testSentimentFiltersUseTheLabelAndTheScore() {
        $b = $this->builder(null, $this->scored());
        $spec = $b->normalize(['chart' => 'bar', 'x' => ['column' => 'status'], 'measure' => ['fn' => 'count'],
                               'filters' => [['column' => 'sentiment_label', 'op' => 'eq', 'value' => 'Negative']]]);
        $q = $b->query($spec);
        $this->assertStringContainsString("END = ?", $q['sql']);
        $this->assertContains('Negative', $q['bindings']);
        $this->assertStringContainsString('JOIN `sentiment_scores` s', $q['sql']);
    }

    public function testSentimentTableNameAndIdAreValidated() {
        $this->expectException(ChartSpecException::class);
        new ChartQueryBuilder('2A1', $this->comm(), [], null, ['table_id' => 1, 'table' => 'x`; DROP TABLE y; --']);
    }

    public function testARealColumnNamedLikeAVirtualOneWins() {
        $cols = $this->comm() + ['sentiment_score' => 'int(11)'];
        $b = new ChartQueryBuilder('2A1', $cols, $this->config, null, $this->scored());
        $usable = $b->usableColumns();
        $this->assertArrayNotHasKey('virtual', $usable['sentiment_score']);
        $spec = $b->normalize(['chart' => 'bar', 'x' => ['column' => 'status'], 'measure' => ['fn' => 'avg', 'column' => 'sentiment_score']]);
        $this->assertStringContainsString('AVG(a.`sentiment_score`)', $b->query($spec)['sql']);
        $this->assertStringNotContainsString('sentiment_scores', $b->query($spec)['sql']);
    }

    public function testZoomedCountyMapCountsOnlyThatStatesRecords()
    {
        $b = $this->withAddress();
        $q = $b->query($b->normalize($this->countyMap(['region' => 'Iowa'])), []);
        $this->assertStringContainsString("b.`state_code` IN ('IA', 'Iowa')", $q['sql']);
        $q = $b->query($b->normalize($this->countyMap(['region' => 'mo'])), []);
        $this->assertStringContainsString("b.`state_code` IN ('MO', 'Missouri')", $q['sql']);
        $q = $b->query($b->normalize($this->countyMap([])), []);
        $this->assertStringNotContainsString(' IN (', $q['sql']);   // the whole-US map is not limited
    }
}
