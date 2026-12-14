<?php

namespace App\Modules\Core\Http;

/** What someone typed, as a pattern that finds it anywhere and treats % and _ as themselves. */
final class Like
{
    public static function anywhere(string $text): string
    {
        return '%'.addcslashes($text, '%_\\').'%';
    }
}
