<?php

namespace App\Console\Commands;

use App\Jobs\ScoreSentiment;
use App\Libraries\Sentiment\SentimentColumnPicker;
use App\Libraries\Sentiment\SentimentScorer;
use App\Models\Table;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Scores letters for sentiment so the chart builder can offer "sentiment score" and "sentiment label".
 *
 *   php artisan sentiment:score 2A1790000000                 one table, now (resumes if stopped)
 *   php artisan sentiment:score 2A1790000000 --column=Text   choose the text field
 *   php artisan sentiment:score --all --queue                every table that has a text field, in the background
 *   php artisan sentiment:score 2A1790000000 --replace       start over
 *
 * Needs the charts service to be running. Only the numbers are stored.
 */
class sentimentScore extends Command
{
    protected $signature = 'sentiment:score {tablename?} {--all} {--column=} {--replace} {--queue : Send the work to the queue instead of doing it now}';

    protected $description = 'Score letters for sentiment (local lexicon; stores numbers only)';

    public function handle()
    {
        if ($this->option('all')) {
            $names = Table::orderBy('tblNme')->pluck('tblNme')->all();
        } elseif ($this->argument('tablename')) {
            $names = [$this->argument('tablename')];
        } else {
            $this->error('Give a table name or use --all.');
            return 1;
        }

        foreach ($names as $name) {
            $table = Table::where('tblNme', $name)->first();
            if (!$table || !Schema::hasTable($name)) {
                $this->error("{$name}: table doesn't exist.");
                continue;
            }
            $column = $this->option('column');
            if ($this->option('all') && !$column && SentimentColumnPicker::pick(SentimentScorer::columnTypes($name)) === null) {
                continue;   // nothing to score in this one
            }
            if ($this->option('queue')) {
                ScoreSentiment::dispatch($name, $column, (bool) $this->option('replace'))->onQueue('low');
                $this->info("{$name}: queued.");
                continue;
            }
            try {
                $run = (new SentimentScorer)->score($table, $column, (bool) $this->option('replace'), function ($n) {
                    $this->output->write("\r  {$n} scored");
                });
                $this->line('');
                $this->info("{$name}: {$run->rows_scored} letters scored from {$run->text_column}.");
            } catch (\Throwable $e) {
                $this->line('');
                $this->error("{$name}: " . $e->getMessage());
            }
        }
        return 0;
    }
}
