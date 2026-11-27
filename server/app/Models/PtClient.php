<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** Bảng pt_clients — chỉ dùng cho factory / seeder (logic app đọc ghi bằng PDO trong app/Core) */
class PtClient extends Model
{
    use HasFactory;

    protected $table = 'pt_clients';
    public $timestamps = false;
    protected $guarded = [];
}
