<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Bảng px_nodes — chỉ dùng cho factory / seeder (logic app đọc ghi bằng PDO trong app/Core) */
class PxNode extends Model
{
    use HasFactory;

    protected $table = 'px_nodes';
    public $timestamps = false;
    protected $guarded = [];
}
