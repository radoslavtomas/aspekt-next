<?php

namespace App\Enums;

enum StaffCapability: string
{
    case Staff = 'staff';
    case Configuration = 'configuration';
    case Editorial = 'editorial';
    case Catalog = 'catalog';
    case Media = 'media';
    case Orders = 'orders';
}
