<?php

namespace App\Support;

final class Like
{
    /** A "contains" pattern in which %, _ and \ typed by the user are ordinary characters. */
    public static function contains(string $text): string
    {
        return '%'.addcslashes(trim($text), '%_\\').'%';
    }
}
