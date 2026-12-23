<?php

namespace App\Libraries\Sentiment;

use App\Models\SentimentRun;
use App\Models\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scores one text field of a table and stores the numbers (never the text).
 *
 * Reads through the default connection (not the read-only charts one), in id order
 * in batches, so a stopped run resumes after the highest id already scored.
 */
class SentimentScorer
{
    private $client;

    public function __construct(SentimentClient $client = null)
    {
        $this->client = $client ?: SentimentClient::fromConfig();
    }

    public static function columnTypes($tblNme)
    {
        $types = [];
        foreach (DB::select('SELECT COLUMN_NAME AS n, DATA_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$tblNme]) as $r) {
            $types[$r->n] = $r->t;
        }
        return $types;
    }

    /**
     * @param callable|null $progress function ($rowsScoredSoFar)
     * @return SentimentRun
     */
    public function score(Table $table, $column = null, $replace = false, callable $progress = null)
    {
        $name = $table->tblNme;
        if (!Schema::hasTable($name) || !Schema::hasColumn($name, 'id')) {
            throw new \RuntimeException("{$name} has no id column to score by.");
        }
        $types = self::columnTypes($name);
        if ($column === null) {
            $column = SentimentColumnPicker::pick($types);
        } elseif (!SentimentColumnPicker::valid($types, $column)) {
            throw new \RuntimeException("{$name}.{$column} is not a text field.");
        }
        if ($column === null) {
            throw new \RuntimeException("{$name} has no free-text field to score.");
        }

        $run = SentimentRun::firstOrNew(['table_id' => $table->id]);
        $resume = !$replace && $run->exists && $run->text_column === $column && $run->status !== 'done';
        if ($replace || !$resume) {
            DB::table('sentiment_scores')->where('table_id', $table->id)->delete();
            $run->rows_scored = 0;
        }
        $run->text_column = $column;
        $run->status = 'running';
        $run->message = null;
        $run->save();

        $batch = max(1, (int) config('charts.sentiment.batch', 200));
        $last = (int) DB::table('sentiment_scores')->where('table_id', $table->id)->max('record_id');
        $col = '`' . str_replace('`', '', $column) . '`';
        try {
            while (true) {
                $rows = DB::table($name)->where('id', '>', $last)->whereNotNull($column)->orderBy('id')->limit($batch)
                    ->select(['id', DB::raw("{$col} AS t")])->get();
                if ($rows->isEmpty()) {
                    break;
                }
                $scores = $this->client->score($rows->pluck('t')->map(function ($t) { return (string) $t; })->all());
                $insert = [];
                foreach ($rows as $i => $r) {
                    $last = $r->id;
                    if ($scores[$i] === null) {
                        continue;   // blank or number-only text: nothing to score, so no score (not a neutral 0)
                    }
                    $insert[] = ['table_id' => $table->id, 'record_id' => $r->id, 'score' => max(-1, min(1, (float) $scores[$i]))];
                }
                if ($insert) {
                    DB::table('sentiment_scores')->insertOrIgnore($insert);
                }
                $run->rows_scored += count($insert);
                $run->save();
                if ($progress) {
                    $progress($run->rows_scored);
                }
            }
        } catch (\Throwable $e) {
            $run->status = 'failed';
            $run->message = substr($e->getMessage(), 0, 500);
            $run->save();
            throw $e;
        }

        $run->status = 'done';
        $run->finished_at = now();
        $run->save();
        return $run;
    }

    /** An import changed the table: keep the scores but say they may be out of date. */
    public static function markStale(Table $table)
    {
        try {
            SentimentRun::where('table_id', $table->id)->where('status', 'done')->update(['status' => 'stale']);
        } catch (\Throwable $e) {
            // sentiment tables not migrated: nothing to mark
        }
    }
}
