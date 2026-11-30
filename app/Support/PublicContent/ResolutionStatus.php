<?php

namespace App\Support\PublicContent;

enum ResolutionStatus: string
{
    case Found = 'found';
    case Redirect = 'approved_redirect';
    case NotFound = 'not_found';
    case Ambiguous = 'ambiguous';
    case Unconfigured = 'unconfigured';
}
