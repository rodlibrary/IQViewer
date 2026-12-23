<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * Sentiment scores for letters (see docs/analytics.md).
 *
 * sentiment_scores holds one number per scored record and nothing else: no text,
 * no excerpt. The read-only charts database user needs SELECT on it.
 */
class CreateSentimentTables extends Migration
{
    public function up()
    {
        Schema::create('sentiment_scores', function (Blueprint $table) {
            $table->integer('table_id')->unsigned();
            $table->bigInteger('record_id')->unsigned();   // the "id" of the scored row
            $table->decimal('score', 5, 4);                // -1 (negative) .. +1 (positive)
            $table->primary(['table_id', 'record_id']);
        });

        Schema::create('sentiment_runs', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('table_id')->unsigned()->unique();
            $table->string('text_column', 64);
            $table->bigInteger('rows_scored')->unsigned()->default(0);
            $table->string('status', 16)->default('running');   // running, done, failed, stale
            $table->text('message')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->foreign('table_id')->references('id')->on('tables')->onDelete('cascade');
        });
    }

    public function down()
    {
        Schema::dropIfExists('sentiment_runs');
        Schema::dropIfExists('sentiment_scores');
    }
}
