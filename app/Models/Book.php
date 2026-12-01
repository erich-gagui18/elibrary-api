<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class Book extends Model
{
    protected $fillable = [
        'gutenberg_id', 'title', 'author', 'category', 'description',
        'cover_url', 'file_url', 'language',
    ];

    /**
     * Some Gutenberg catalog titles contain leftover library-record markers such as " : $b ".
     * Clean them when the title is read, so every screen, the download message and the assistant
     * show "1066 and all that: A memorable history..." instead.
     */
    protected function title(): Attribute
    {
        return Attribute::get(function ($value) {
            if ($value === null) {
                return null;
            }
            $value = preg_replace('/\s*:?\s*\$b\s+/', ': ', $value);

            return trim(preg_replace('/(?<=\s)\$[a-z]\s+/', ' ', $value));
        });
    }
}
