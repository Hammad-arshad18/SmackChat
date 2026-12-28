<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of a supplies request. */
class SupplyRequestItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['name', 'quantity', 'urgency', 'remarks'];

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }
}
