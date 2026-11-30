<?php

namespace App\Support\Media;

enum MediaStatus: string
{
    case VerifiedPublic = 'verified-public';
    case Missing = 'missing';
    case Unverified = 'unverified';
    case Unsafe = 'unsafe';
    case Unsupported = 'unsupported';
}
