<?php

namespace App\Jobs;

/**
 * Job behind the Import Large Dataset command
 * Command Execution Example: php artisan import:large-dataset name_of_file.txt name_of_collection
 *
 * The file is a mixed, delimited (default "|") export whose first field is the
 * record type (1A, 2A, ...). The import runs in two passes over the file:
 *
 *   1. scan: for every record type, find its layout (field names from the
 *      recordtypes table) and the type and size of every column, with the same
 *      rules as the tab-delimited import (see App\Helpers\LargeImportScan);
 *   2. load: create one table per record type, with one typed column per field,
 *      register it in the collection, and send the rows in chunks to
 *      ProcessChunkedFile jobs that insert them in batches.
 *
 * Typed columns (rather than one text column per line) are what lets the chart
 * builder, searches and exports work on the data. When the rows are in, each
 * table gets ID indexes and its ready-made chart results are queued.
 *
 * @author Logan Witzenburg (witzenbl@uni.edu)
 */

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use App\Helpers\CSVHelper;
use App\Helpers\CustomStringHelper;
use App\Helpers\LargeImportHelper;
use App\Helpers\LargeImportScan;
use App\Helpers\TableHelper;
use App\Helpers\TableIndexHelper;
use App\Models\CMSRecords;
use App\Models\Collection;
use App\Models\Table;
use Symfony\Component\Process\Process;

class ImportFileInChunks implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // This code prevents timeouts during importing and creates necessary parameters
    // that will be used throughout this importing method.
    public int $timeout = 0;

    protected string $filename;
    protected string $tableName;
    protected int $collectionId;
    protected string $delimiter;
    protected int $chunkSize;
    protected bool $replace;
    // ---------------------------------------------------------------------------------
    
    /** rows held in memory across all record types before everything is sent */
    const MAX_BUFFERED = 100000;
    // ---------------------------------------------------------------------------------
    
    // This function sets values of the current object to the variables that were created earlier.
    public function __construct(string $filename, string $tableName, int $collectionId = 0, string $delimiter = '|', int $chunkSize = 10000, bool $replace = false)
    {
        $this->filename = $filename;
        $this->tableName = $tableName;
        $this->collectionId = $collectionId;
        $this->delimiter = $delimiter;
        $this->chunkSize = max(100, $chunkSize);
        $this->replace = $replace;
    }
    // ---------------------------------------------------------------------------------
    
    // The file being imported has to be in the flatfiles folder. If it is not there, the import large dataset command
    // will not work and will throw an error back to the user. This is because the command cannot read a file it does not have access to. 
    // This function also is the function that runs the rest of the logic for the import large dataset command.
    public function handle(): void
    {
        try {
            $filePath = storage_path("app/flatfiles/" . $this->filename);

            if (!file_exists($filePath)) {
                throw new \Exception("File not found at path: {$filePath}");
            }

            $collection = Collection::find($this->collectionId);
            if (!$collection) {
                throw new \Exception("Collection {$this->collectionId} was not found.");
            }

            $csv = new CSVHelper;
            $format = [new CustomStringHelper, 'formatFieldName'];

            // 1. Scanning the file including the layout and column types for every possible record type
            $scan = new LargeImportScan($csv);
            $ignored = 0;
            $this->eachRecord($filePath, function ($recordType, $tokens) use ($scan) {
                $scan->add($recordType, $tokens);
            }, $ignored);
            // ---------------------------------------------------------------------------------
            
            // Cannot import empty files with no records
            if (count($scan->recordTypes()) === 0) {
                throw new \Exception("No records were found in {$this->filename}. Is the delimiter \"{$this->delimiter}\" right?");
            }
            // ---------------------------------------------------------------------------------
            
            // Tells the user how many records that were found and records that will be imported.
            Log::info("ImportFileInChunks {$this->filename}: scanned " . count($scan->recordTypes()) . " record types; ignored {$ignored} lines that are not records.");
            // ---------------------------------------------------------------------------------
            
            // 2. Creating a table for each record type found that will eventually store the imported data.
            $plans = [];
            foreach ($scan->recordTypes() as $recordType) {
                $plan = $scan->resolve($recordType, function ($type, $count) use ($collection) {
                    return $this->findLayout($type, $count, $collection);
                });
                $table = LargeImportHelper::tableName($this->tableName, $recordType);

                // Replacing prexisting tables if the --replace option is used in the running of the command 
                if (Schema::hasTable($table)) {
                    if (!$this->replace) {
                        Log::warning("ImportFileInChunks: table {$table} already exists, record type {$recordType} was not imported. Use --replace to drop and recreate it.");
                        continue;
                    }
                    Schema::drop($table);
                    Table::where('tblNme', $table)->delete();
                }
                // ---------------------------------------------------------------------------------

                $columns = LargeImportHelper::columnNames($plan['header'], $format);
                $types = $csv->fieldTypesFromCheck($plan['check']);
                (new TableHelper)->createTable($filePath, $this->filename, $table, $columns, $types, $collection->id);

                $plan['table'] = $table;
                $plan['columns'] = $columns;
                $plans[$recordType] = $plan;
                
                // Telling the user the table has been created successfully
                Log::info("ImportFileInChunks: created {$table} for record type {$recordType} ({$plan['rows']} rows, {$plan['count']} columns"
                    . ($plan['known'] ? '' : ', layout unknown: generated field names')
                    . ($plan['extended'] ? ", {$plan['extended']} trailing fields beyond the layout named Field#" : '')
                    . ($plan['padded'] ? ", {$plan['padded']} short rows padded" : '')
                    . ($plan['folded'] ? ", {$plan['folded']} long rows folded" : '') . ').');
                // ---------------------------------------------------------------------------------
            }
            // ---------------------------------------------------------------------------------

            // 3. Chunk the main import file into multiple smaller chunks, and send each chunk over to ProcessChunkedFile.php
            // so that it can import the data into the newly created table in #2. 
            $buffers = [];
            $buffered = 0;
            $now = date('Y-m-d H:i:s');
            // Sending chunked jobs to ProcessChunkedFile.php
            $flush = function ($recordType) use (&$buffers, &$buffered, &$plans) {
                if (!empty($buffers[$recordType])) {
                    ProcessChunkedFile::dispatch($buffers[$recordType], $plans[$recordType]['table']);
                    $buffered -= count($buffers[$recordType]);
                    $buffers[$recordType] = [];
                }
            };
            // ---------------------------------------------------------------------------------
            // Creating the necessary parts of the table such as a srchindex to allow for normal searchability as well
            // as the created at and updated at fields to display what time the table was made and updated at.
            $this->eachRecord($filePath, function ($recordType, $tokens) use (&$buffers, &$buffered, &$plans, $flush, $now) {
                if (!isset($plans[$recordType])) {
                    return;
                }
                $plan = $plans[$recordType];
                $values = LargeImportHelper::normalize($tokens, $plan['count'], $this->delimiter);

                $row = array_combine($plan['columns'], $values);
                $row['srchindex'] = LargeImportHelper::searchIndex($plan['header'], $values, $plan['known']);
                $row['created_at'] = $now;
                $row['updated_at'] = $now;

                $buffers[$recordType][] = $row;
                $buffered++;
                if (count($buffers[$recordType]) >= $this->chunkSize) {
                    $flush($recordType);
                }
                if ($buffered >= self::MAX_BUFFERED) {
                    foreach (array_keys($buffers) as $type) {
                        $flush($type);
                    }
                    gc_collect_cycles();
                }
            }, $ignored);
            foreach (array_keys($buffers) as $recordType) {
                $flush($recordType);
            }
            unset($buffers);
            // ---------------------------------------------------------------------------------

            // 4. Creating 8 queue workers to process all of the chunked file jobs so the table can have data inside.
            // This is similar to how queue jobs are processed in the other import pipelines instead it s being done here
            // instead of manually through the command line. 
            $workerProcesses = [];
            for ($i = 0; $i < 8; $i++) {
                $process = new Process([PHP_BINARY, base_path('artisan'), 'queue:work', '--stop-when-empty', '--tries=3']);
                $process->start();
                $workerProcesses[] = $process;
            }
            while (count($workerProcesses) > 0) {
                foreach ($workerProcesses as $key => $process) {
                    if (!$process->isRunning()) {
                        unset($workerProcesses[$key]);
                    }
                }
                usleep(250000);
            }
            // ---------------------------------------------------------------------------------

            // 5. When the last import job from ProcessChunkedFile.php has finished, tell the user
            // the jobs have all been processed.
            $this->waitForInserts(array_column($plans, 'table'));
            foreach ($plans as $plan) {
                $this->finishTable($plan['table']);
            }
            Log::info("ImportFileInChunks {$this->filename}: finished, " . count($plans) . ' tables.');
            // ---------------------------------------------------------------------------------

        } catch (\Throwable $e) {
            Log::error("ImportFileInChunks Error on {$this->tableName}: " . $e->getMessage(), [
                "trace" => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }
    // ---------------------------------------------------------------------------------

    //This function works and deals with the records themselves instead of the overall table.
    private function eachRecord(string $filePath, callable $each, int &$ignored): void
    {
        $ignored = 0;
        $handle = fopen($filePath, 'r');
        while (($line = fgets($handle)) !== false) {
            $tokens = LargeImportHelper::tokens($line, $this->delimiter);
            if ($tokens === null) {
                $ignored++;
                continue;
            }
            $each(strtoupper($tokens[0]), $tokens);
        }
        fclose($handle);
    }
    // ---------------------------------------------------------------------------------

    // This function finds the layout of the file to be imported which is the same layout as
    // recordtypesseeder.php inside of the database folder.
    private function findLayout(string $recordType, int $count, Collection $collection): ?array
    {
        if (!CMSRecords::isCMSRecord($recordType)) {
            return null;
        }
        $found = CMSRecords::findClosestCMSHeader($recordType, $count);
        if (count($found) === 0) {
            $found = CMSRecords::getCMSHeader($recordType);
            if (count($found) === 0) {
                return null;
            }
            return unserialize($found[0]->fieldNames);
        }
        foreach ($found as $layout) {
            if ($collection->cmsId !== null && (string) $layout->cmsId === (string) $collection->cmsId) {
                return unserialize($layout->fieldNames);
            }
        }
        return unserialize($found[0]->fieldNames);
    }
    // ---------------------------------------------------------------------------------

    // This function checks to see if any jobs are still in the queue as far as jobs from ProcessChunkedFile.php
    private function waitForInserts(array $tables): void
    {
        $deadline = time() + 7200;
        while (time() < $deadline) {
            $pending = false;
            foreach ($tables as $table) {
                if (DB::table('jobs')->where('payload', 'like', '%ProcessChunkedFile%')->where('payload', 'like', '%' . $table . '%')->exists()) {
                    $pending = true;
                    break;
                }
            }
            if (!$pending) {
                return;
            }
            sleep(5);
        }
        Log::warning('ImportFileInChunks: gave up waiting for insert jobs to finish; indexing anyway.');
    }
    // ---------------------------------------------------------------------------------

    // This function sets all of the necessary fields of the table so it shows up inside of the IQViewer. 
    // These options are in the other pipelines as well but are done here instead of manually clicking the iscms box inside of the IQViewer online.
    private function finishTable(string $table): void
    {
        try {
            Collection::where('id', $this->collectionId)->update([
                'isEnabled' => 1,
                'hasAccess' => 1,
                'isCms'     => 1,
            ]);

            if (config('charts.index_on_import')) {
                (new TableIndexHelper)->addMissing($table);
            }
            $row = Table::where('tblNme', $table)->first();
            if ($row) {
                $row->hasAccess = 1;
                $row->touch();
                if (config('charts.summary_on_import')) {
                    RefreshChartSummaries::dispatch($table)->onQueue('low')->delay(now()->addMinutes(2));
                }
                if (config('charts.dashboard_on_import')) {
                    RefreshDashboard::dispatch($table)->onQueue('low')->delay(now()->addMinutes(2));
                }
                // scores no longer describe the letters: flag them, or rescore when asked to
                \App\Libraries\Sentiment\SentimentScorer::markStale($row);
                if (config('charts.sentiment.on_import')) {
                    \App\Jobs\ScoreSentiment::dispatch($table)->onQueue('low')->delay(now()->addMinutes(3));
                }
            }
        } catch (\Throwable $e) {
            Log::warning("ImportFileInChunks: follow-up for {$table} failed: " . $e->getMessage());
        }
    }
    // ---------------------------------------------------------------------------------
}
// ---------------------------------------------------------------------------------
// END
// ---------------------------------------------------------------------------------
