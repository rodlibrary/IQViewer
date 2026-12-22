<?php
  # app/tests/Unit/Jobs/CreateSearchIndexUnitTest.php

  use App\Jobs\CreateSearchIndex;

  class CreateSearchIndexUnitTest extends TestCase {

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
      Queue::push(new CreateSearchIndex('NotATable'));

      // Assert the job was pushed to the queue
      Queue::assertPushed(CreateSearchIndex::class);
    }

    /** @test */
    public function test_building_search_index() {
        $this->testHelper->createCollectionWithTable($this->colName, $this->tableName);

        $this->assertEquals(\DB::table('tables')->count(), 1);

        $this->testHelper->seedTestTable($this->tableName, 100);

        (new CreateSearchIndex($this->tableName))->handle();

        $record = \DB::table($this->tableName)
                ->where('id', 1)
                ->get(); 

        // assert record srchindex is not Null
        $this->assertNotNull($record[0]->srchindex);        
    }  

    /** @test */
    public function test_indexed_records_are_searchable() {
        $this->testHelper->createCollectionWithTable($this->colName, $this->tableName);
        $this->testHelper->insertTestRecord($this->tableName, 'Zebulon', 'Quimbyfield');
        $this->testHelper->seedTestTable($this->tableName, 20);

        (new CreateSearchIndex($this->tableName))->handle();

        // every record is indexed, in lower case
        $this->assertEquals(0, \DB::table($this->tableName)->whereNull('srchindex')->count());
        $this->assertStringContainsString('quimbyfield', \DB::table($this->tableName)->where('id', 1)->value('srchindex'));

        // and the full-text search used by the data view finds the record
        $table = \App\Models\Table::where('tblNme', $this->tableName)->first();
        $this->assertEquals(1, $table->fullTextQuery('Quimbyfield', 1, 10)->count());
    }

    /** @test */
    public function test_missing_table_is_ignored() {
        $before = \DB::table('tables')->count();

        (new CreateSearchIndex('NotATable'))->handle();

        // no tables record is created for a table that does not exist
        $this->assertEquals($before, \DB::table('tables')->count());
    }

  }
?>
