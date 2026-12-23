<?php

namespace App\Jobs;

use App\Libraries\Sentiment\SentimentScorer;
use App\Models\Table;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Log;

/**
 * Scores a table's letters for sentiment (see SentimentScorer). Waits for pending imports
 * like RefreshDashboard and never throws: a failed run is recorded in sentiment_runs.
 */
class ScoreSentiment implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private $tblNme;
    private $column;
    private $replace;

    public $timeout = 7200;

    public function __construct($tblNme, $column = null, $replace = false)
    {
        $this->tblNme = $tblNme;
        $this->column = $column;
        $this->replace = $replace;
    }

    public function retryUntil()
    {
        return now()->addHours(6);
    }

    public function handle()
    {
        if ($this->importsPending()) {
            $this->release(120);
            return;
        }
        try {
            $table = Table::where('tblNme', $this->tblNme)->first();
            if (!$table) {
                return;
            }
            $run = (new SentimentScorer)->score($table, $this->column, $this->replace);
            Log::info("Sentiment for {$this->tblNme}: {$run->rows_scored} letters scored");
        } catch (\Throwable $e) {
            Log::warning("Sentiment for {$this->tblNme} failed: " . $e->getMessage());
        }
    }

    private function importsPending()
    {
        try {
            return DB::table('jobs')
                ->where(function ($q) {
                    $q->where('payload', 'like', '%FileImport%')->orWhere('payload', 'like', '%ProcessChunkedFile%');
                })
                ->where('payload', 'like', '%' . $this->tblNme . '%')
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }
}
