<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Bảng pt_plans — chỉ dùng cho factory / seeder (logic app đọc ghi bằng PDO trong app/Core) */
class PtPlan extends Model
{
    use HasFactory;

    protected $table = 'pt_plans';
    public $timestamps = false;
    protected $guarded = [];
}
