<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Models;

use CodeIgniter\Database\ConnectionInterface;
use CodeIgniter\Model;
use CodeIgniter\Validation\ValidationInterface;

/**
 * Traces that wait to be sent, in `sendingMode` `database`.
 *
 * @see \Perfbase\CodeIgniter4\Buffer\DatabaseBuffer
 */
class PerfbaseTraceModel extends Model
{
    protected $table = 'perfbase_traces';
    protected $primaryKey = 'id';
    protected $returnType = 'array';

    protected $allowedFields = [
        'uuid',
        'payload',
        'extension_version',
        'wire_version',
        'created_at',
        'size',
        'claim',
        'claimed_until',
    ];

    public function __construct(?ConnectionInterface $db = null, ?ValidationInterface $validation = null)
    {
        $table = config('Perfbase')->bufferTable;
        if ($table !== '') {
            $this->table = $table;
        }

        parent::__construct($db, $validation);
    }
}
