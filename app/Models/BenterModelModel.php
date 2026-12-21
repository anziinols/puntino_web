<?php

namespace App\Models;

use App\Shared\Traits\HasUlid;
use CodeIgniter\Model;

/** Trained Benter models (App\Libraries\BenterModel); the newest of each race type is the one in use. */
class BenterModelModel extends Model
{
    use HasUlid;

    protected $table         = 'benter_models';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['id', 'discipline', 'races', 'proven', 'model', 'created_by'];

    /** The model in use for a race type, with 'trained_at', or null when none has been trained. */
    public function current(string $discipline): ?array
    {
        $row   = $this->where('discipline', $discipline)->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->first();
        $model = $row !== null ? json_decode((string) $row['model'], true) : null;

        return is_array($model) ? $model + ['trained_at' => $row['created_at']] : null;
    }
}
