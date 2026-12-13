<?php

namespace App\Jobs;
/**
 * Helper PHP File for ImportFileInChunks.php
 * This File is part of the import:large-dataset Command that I have implemented and created.
 * Command execution example: php artisan import:large-dataset name_of_file.txt name_of_collection
 *
 * @author Logan Witzenburg (witzenbl@uni.edu)
 *
 */

//Dependencies needed in this file
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
// ------------------------------------------------------

class ProcessChunkedFile implements ShouldQueue
{
use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

// This code sets the timeout limits to avoid memory crashses and also sets the tries to 3 
// to avoid trying the same file over and over again if it does not wortk.
// This code also sets the chunk and table name which is also used in the other import pipelines.
public int $timeout = 300;
public int $tries = 3;

protected array $chunk;
protected string $tableName;
// ----------------------------------------------------------------------------------------------------------

// This function sets the current object to have a chunk and tablename that is the same as what the user passes.
public function __construct(array $chunk, string $tableName)
{
    $this->chunk = $chunk;
    $this->tableName = $tableName;
}
// ------------------------------------------------------------

// This function processes the chunked queue job and imports it into the table created by ImportFileInChunks.php
public function handle(): void
{
    try {
        if (empty($this->chunk)) {
            return;
        }

        // 1. This splits each of the jobs into 1,000 records to avoid importing
        // so much at once that mysql crashes or runs out of memory
        $subChunks = array_chunk($this->chunk, 1000);
        // --------------------------------------------------------------------------------
        // 2. This code imports the 1,000 records into the database under the table name that was created 
        // by ImportFileInChunks.php
        foreach ($subChunks as $batch) {
            DB::table($this->tableName)->insert($batch);
        }
        // --------------------------------------------------------------------------------
    // If an error happens, it will be shown in the logs and it also will show that the queue job failed.
    } catch (\Throwable $e) {
        Log::error("ProcessChunkedFile failed on {$this->tableName}: " . $e->getMessage());
        throw $e;
    }
    // ------------------------------------------------------------
}
}
// ------------------------------------------------------------
// ------------------------------------------------------------
// END
// ------------------------------------------------------------
