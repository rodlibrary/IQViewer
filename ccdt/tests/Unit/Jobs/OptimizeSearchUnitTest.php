<?php
  # app/tests/Unit/Jobs/OptimizeSearchUnitTest.php

  use App\Jobs\CreateSearchIndex;
  use App\Jobs\OptimizeSearch;

  class OptimizeSearchUnitTest extends TestCase {

    private $colName;
    private $tableName;     

    public function setUp(): void {
      parent::setUp();

      // Generate Collection Name
      $this->colName = $this->testHelper->generateCollectionName();

      // Generate Table Name
      $this->tableName = $this->testHelper->createTableName();      
    }
    
    protected function tearDown(): void {
      // test tables, files and folders that were created
      $this->testHelper->cleanupTestTablesAndFiles();

      // Delete Test Collections
      $this->testHelper->deleteTestCollections();         

      parent::tearDown();
    }     
    
    public function testPushingFakeJob() {
      // Fake the queue
      Queue::fake();

      // Push a job
      Queue::push(new OptimizeSearch($this->tableName, 0, 500));

      // Assert the job was pushed to the queue
      Queue::assertPushed(OptimizeSearch::class);
    }    

    /** @test */
    public function test_optimize_search_leaves_index_unchanged() {
      // OptimizeSearch is intentionally a no-op (see the job): removing repeated
      // words row by row ran the container out of memory on large tables, and
      // MySQL full-text search does not need it.
      $this->testHelper->createCollectionWithTableAndRecords($this->colName, $this->tableName);

      (new CreateSearchIndex($this->tableName))->handle();

      $srchIndex = \DB::table($this->tableName)->where('id', 1)->value('srchindex');
      $this->assertNotNull($srchIndex);

      (new OptimizeSearch($this->tableName, 0, 500))->handle();

      $this->assertEquals($srchIndex, \DB::table($this->tableName)->where('id', 1)->value('srchindex'));
    }    

  }
?>
