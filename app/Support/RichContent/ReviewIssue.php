<?php

namespace App\Support\RichContent;

/** Codes and bounded counts only; never source HTML, URLs, parser/driver messages. */
final readonly class ReviewIssue
{
    public function __construct(public string $code, public int $count) {}
}
