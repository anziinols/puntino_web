<?php

namespace App\Shared\Traits;

/**
 * ULID primary keys stored as CHAR(26): time-sortable, URL-safe, human-readable.
 * Use in a Model; the id is generated before insert unless one is supplied.
 * Pre-generate with Model::newUlid() when the id is needed straight after insert.
 *
 * The settings are applied in initialize() rather than declared as properties:
 * CodeIgniter's Model already declares $useAutoIncrement / $beforeInsert, and PHP
 * rejects a trait redeclaring them with different defaults. A model that defines
 * its own initialize() must call $this->initializeUlid() from it.
 */
trait HasUlid
{
    protected function initialize()
    {
        parent::initialize();
        $this->initializeUlid();
    }

    protected function initializeUlid(): void
    {
        $this->useAutoIncrement = false;
        if (! in_array('generateUlid', $this->beforeInsert, true)) {
            $this->beforeInsert[] = 'generateUlid';
        }
    }

    protected function generateUlid(array $data): array
    {
        if (empty($data['data']['id'])) {
            $data['data']['id'] = self::newUlid();
        }

        return $data;
    }

    public static function newUlid(): string
    {
        $chars = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'; // Crockford base32
        $time  = (int) (microtime(true) * 1000);

        $id = '';
        for ($i = 9; $i >= 0; $i--) {          // 10 chars: 48-bit millisecond timestamp
            $id   = $chars[$time % 32] . $id;
            $time = (int) ($time / 32);
        }
        for ($i = 0; $i < 16; $i++) {          // 16 chars: 80 bits of randomness
            $id .= $chars[random_int(0, 31)];
        }

        return $id;
    }
}
