<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Bảng px_groups — chỉ dùng cho factory / seeder (logic app đọc ghi bằng PDO trong app/Core) */
class PxGroup extends Model
{
    use HasFactory;

    protected $table = 'px_groups';
    public $timestamps = false;
    protected $guarded = [];
}
