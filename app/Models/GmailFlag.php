<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A Gmail message Expend put its own "Expend/Needs you" label on (labelled_at), and took it off again (unlabelled_at),
 * with the to-do items that wanted it. Only ever a message Expend kept.
 */
class GmailFlag extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['todo_keys' => 'array', 'labelled_at' => 'datetime', 'unlabelled_at' => 'datetime'];
}
