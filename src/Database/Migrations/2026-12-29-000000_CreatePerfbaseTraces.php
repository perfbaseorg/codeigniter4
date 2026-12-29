<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Database\Migrations;

use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Migration;

/**
 * The table for `sendingMode` `database`. It is made whatever the mode, so that
 * changing the mode later needs no second migration; unused, it stays empty.
 */
class CreatePerfbaseTraces extends Migration
{
    public function __construct(?Forge $forge = null)
    {
        $group = config('Perfbase')->bufferDbGroup;
        if ($group !== '') {
            $this->DBGroup = $group;
        }

        parent::__construct($forge);
    }

    public function up(): void
    {
        // A plain TEXT holds only 64 kB on MySQL.
        $text = $this->db->getPlatform() === 'MySQLi' ? 'LONGTEXT' : 'TEXT';

        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'auto_increment' => true],
            'uuid' => ['type' => 'VARCHAR', 'constraint' => 36],
            'payload' => ['type' => $text],
            'extension_version' => ['type' => 'VARCHAR', 'constraint' => 64],
            'wire_version' => ['type' => 'INT'],
            'created_at' => ['type' => 'VARCHAR', 'constraint' => 20],
            'size' => ['type' => 'INT'],
            'claim' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true],
            'claimed_until' => ['type' => 'BIGINT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('claim');
        // The order of sending.
        $this->forge->addKey(['created_at', 'id']);
        $this->forge->createTable($this->table(), true);
    }

    public function down(): void
    {
        $this->forge->dropTable($this->table(), true);
    }

    private function table(): string
    {
        $table = config('Perfbase')->bufferTable;

        return $table !== '' ? $table : 'perfbase_traces';
    }
}
