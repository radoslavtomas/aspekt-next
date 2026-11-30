<?php

namespace App\Support\PublicContent;

enum ContentKind: string
{
    case Book = 'books';
    case Blog = 'blogs';
    case Event = 'events';
    case Person = 'people';
    case Page = 'pages';

    public function contract(): string
    {
        return match ($this) {
            self::Book => 'Book', self::Blog => 'Blog', self::Event => 'Event',
            self::Person => 'Person', self::Page => 'Page',
        };
    }

    /** Code-backed future component identifier; never imported database component data. */
    public function component(): string
    {
        return 'Public/'.$this->contract().'/Show';
    }
}
