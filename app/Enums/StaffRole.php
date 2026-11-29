<?php

namespace App\Enums;

enum StaffRole: string
{
    case Administrator = 'administrator';
    case Editor = 'editor';
    case OrderManager = 'order_manager';

    public function label(): string
    {
        return match ($this) {
            self::Administrator => 'Administrator',
            self::Editor => 'Editor',
            self::OrderManager => 'Order Manager',
        };
    }
}
