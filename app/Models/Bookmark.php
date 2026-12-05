<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A saved reading position: one page of one book, for one member. Shared by the website and the app. */
class Bookmark extends Model
{
    protected $fillable = ['user_id', 'book_id', 'page', 'label'];

    public function book()
    {
        return $this->belongsTo(Book::class);
    }
}
