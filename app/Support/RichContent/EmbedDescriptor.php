<?php

namespace App\Support\RichContent;

final readonly class EmbedDescriptor
{
    public function __construct(public string $provider, public string $id)
    {
        if (! (($provider === 'youtube' && preg_match('/^[A-Za-z0-9_-]{11}$/D', $id))
            || ($provider === 'vimeo' && preg_match('/^[1-9][0-9]{0,11}$/D', $id)))) {
            throw new \InvalidArgumentException('invalid_embed_descriptor');
        }
    }

    public function url(): string
    {
        return $this->provider === 'youtube' ? 'https://www.youtube.com/watch?v='.$this->id : 'https://vimeo.com/'.$this->id;
    }
}
