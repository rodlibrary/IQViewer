<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One scoring run per table: which text field was scored and how far it got.
 * The scores themselves (numbers only) are in sentiment_scores.
 */
class SentimentRun extends Model
{
    protected $table = 'sentiment_runs';

    protected $guarded = [];

    protected $dates = ['finished_at'];
}
