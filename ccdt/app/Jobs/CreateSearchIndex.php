<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Schema;
use App\Adapters\SearchIndexAdapter;

/**
 * Modified CreateSearchIndex that works with the 3 ways to import files.
 * @author Logan Witzenburg (witzenbl@uni.edu)
 *
*/

class CreateSearchIndex implements ShouldQueue
{
use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

protected string $tblNme;

public function __construct(string $tblNme)
{
    $this->tblNme = $tblNme;
    // Creates a new job instance
}

public function handle(): void
{
    // Build the search index for every record. SearchIndexAdapter does the work
    // in MySQL (UPDATE ... SET srchindex = LOWER(CONCAT_WS(...))) in 50,000-row
    // id ranges, so no rows are loaded into PHP memory.
    $cleanTable = trim($this->tblNme, "`");
    if (!Schema::hasTable($cleanTable)) {
        return;
    }
    (new SearchIndexAdapter)->process($cleanTable);
}
}
// -----------------------------------------
// END
// -----------------------------------------
