<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BeautyAiFlow extends Model
{
    protected $primaryKey = 'company_id';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['draft' => 'array', 'published' => 'array', 'revision' => 'integer'];
    }
}
