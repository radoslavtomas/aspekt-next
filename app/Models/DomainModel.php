<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

abstract class DomainModel extends Model
{
    protected $guarded = ['*'];

    /** Domain models are private. Public/staff payloads require explicitly reviewed DTOs.
     * @return array<string, mixed>
     */
    final public function toArray(): array
    {
        return [];
    }
}
