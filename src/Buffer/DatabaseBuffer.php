<?php

declare(strict_types=1);

namespace Perfbase\CodeIgniter4\Buffer;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Config as Database;
use Perfbase\CodeIgniter4\Models\PerfbaseTraceModel;

/**
 * One row per trace. Every step is a single statement: no transaction and no
 * lock is held while a trace is sent.
 */
class DatabaseBuffer extends TraceBuffer
{
    /** How much payload is fetched at once: MySQL holds a whole result in memory. */
    private const FETCH_BYTES = 2097152;

    private const MEMORY_PER_BYTE = 7;

    private ?BaseConnection $connection = null;

    /** Whether the connection is the buffer's own, and not the application's. */
    private bool $ownConnection = false;

    protected function identity(): string
    {
        return $this->config->bufferDbGroup . '.' . $this->config->bufferTable;
    }

    protected function write(array $header, string $payload): void
    {
        // CodeIgniter builds the statement as text, which takes about six times
        // the trace. Running out of memory would end the application's request.
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && strlen($payload) * self::MEMORY_PER_BYTE > $limit - memory_get_usage()) {
            throw new BufferException('Not enough memory to store the trace');
        }

        $this->check($this->query()->insert([
            'uuid' => $header['id'],
            // Text, because a MySQL BLOB holds only 64 kB and PostgreSQL returns bytea escaped.
            'payload' => base64_encode($payload),
            'extension_version' => $header['v'],
            'wire_version' => $header['w'],
            'created_at' => $header['t'],
            'size' => strlen($payload),
        ]));
    }

    public function newest(): ?string
    {
        // The id first: MySQL cannot sort rows that carry large payloads.
        $last = $this->rows($this->query()->select('id')
            ->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->limit(1))[0]['id'] ?? null;
        if ($last === null) {
            return null;
        }

        $row = $this->rows($this->query()->select('payload')->where('id', $last))[0] ?? null;
        $payload = $row === null ? false : base64_decode((string) $row['payload'], true);

        return $payload === false ? null : $payload;
    }

    public function count(): int
    {
        return (int) ($this->rows($this->query()->select('COUNT(*) AS total', false))[0]['total'] ?? 0);
    }

    public function bytes(): int
    {
        return (int) ($this->rows($this->query()->selectSum('size', 'total'))[0]['total'] ?? 0);
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $candidates = $this->rows($this->oldest($this->free($this->query(), $now))
            ->select('id, size')->limit(self::BATCH_TRACES));

        if ($candidates === []) {
            return null;
        }

        $ids = [];
        $bytes = self::BODY_BYTES;
        $groups = [];
        $group = 0;
        $groupBytes = 0;
        foreach ($candidates as $row) {
            $size = (int) $row['size'];
            $bytes += self::bytesInRequest($size);
            if ($ids !== [] && $bytes > self::BATCH_BYTES) {
                break;
            }

            if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
                $group++;
                $groupBytes = 0;
            }
            $groupBytes += $size;
            $groups[$group][] = $row['id'];
            $ids[] = $row['id'];
        }

        // The condition is checked again on each row, so another run cannot claim it too.
        $this->check($this->free($this->query()->whereIn('id', $ids), $now)
            ->update(['claim' => $token, 'claimed_until' => $now + self::CLAIM_SECONDS]));

        $traces = [];
        $damaged = [];
        foreach ($groups as $group) {
            $rows = $this->rows($this->oldest($this->query()->whereIn('id', $group)->where('claim', $token)));

            // Each row is dropped once decoded, so no payload is held as text and bytes.
            while (($row = array_shift($rows)) !== null) {
                $payload = base64_decode((string) $row['payload'], true);

                $trace = [
                    'key' => $row['id'],
                    'id' => (string) $row['uuid'],
                    'w' => (int) $row['wire_version'],
                    'v' => (string) $row['extension_version'],
                    't' => (string) $row['created_at'],
                    'payload' => $payload,
                ];

                if (
                    $payload === false
                    || $payload === ''
                    || strlen($payload) !== (int) $row['size']
                    || $trace['id'] === ''
                    || $trace['v'] === ''
                    || $trace['w'] <= 0
                    || self::header($trace) === null
                ) {
                    $damaged[] = $row['id'];
                    continue;
                }

                $traces[] = $trace;
            }
        }

        $this->delete($damaged);

        return ['traces' => $traces, 'damaged' => count($damaged)];
    }

    public function release(string $token): void
    {
        $this->check($this->query()->where('claim', $token)->update(['claim' => null, 'claimed_until' => null]));
    }

    public function delete(array $keys): void
    {
        if ($keys !== []) {
            $this->check($this->query()->whereIn('id', $keys)->delete());
        }
    }

    public function expire(int $before): int
    {
        $this->check($this->free($this->query(), time())
            ->where('created_at <', gmdate('Y-m-d\TH:i:s\Z', $before))->delete());

        return $this->db()->affectedRows();
    }

    public function clear(): int
    {
        $this->check($this->query()->where('id >', 0)->delete());

        return $this->db()->affectedRows();
    }

    protected function close(): void
    {
        if ($this->ownConnection) {
            $this->connection?->close();
        }

        $this->connection = null;
        $this->ownConnection = false;
    }

    /**
     * The application's connection, or one of the buffer's own while the
     * application has a transaction open: there a failed statement would roll
     * the whole transaction back, and a rollback would take the trace with it.
     *
     * SQLite gets its own connection always, to wait for another writer instead
     * of failing at once.
     */
    private function db(): BaseConnection
    {
        if ($this->connection === null) {
            $group = $this->config->bufferDbGroup !== '' ? $this->config->bufferDbGroup : null;

            /** @var BaseConnection $connection */
            $connection = Database::connect($group);
            $transaction = $connection->transDepth > 0;
            $sqlite = $connection->getPlatform() === 'SQLite3' && $connection->getDatabase() !== ':memory:';

            if ($transaction || $sqlite) {
                $connection = $this->secondConnection($group);
                $this->ownConnection = true;
            }

            if ($sqlite) {
                $connection->initialize();
                // Waiting is no use when the writer is the application's own transaction.
                $connection->connID->busyTimeout($transaction ? 100 : 5000);
            }

            $this->connection = $connection;
        }

        return $this->connection;
    }

    /**
     * A connection the application does not have. PHP hands out the same
     * PostgreSQL connection again for the same connection string, so the string
     * gets a space more, which PostgreSQL ignores.
     */
    private function secondConnection(?string $group): BaseConnection
    {
        $databases = config('Database');
        $group ??= constant('ENVIRONMENT') === 'testing' ? 'tests' : $databases->defaultGroup;
        $settings = $databases->{$group};

        if ($settings['DBDriver'] === 'Postgre') {
            foreach (['DSN', 'hostname', 'database'] as $key) {
                if (($settings[$key] ?? '') !== '') {
                    $settings[$key] .= ' ';
                    break;
                }
            }
            $settings['pConnect'] = false;
        }

        /** @var BaseConnection $connection */
        $connection = Database::connect($settings, false);

        return $connection;
    }

    /**
     * A new builder of the model's table each time.
     */
    private function query(): BaseBuilder
    {
        return (new PerfbaseTraceModel($this->db()))->builder();
    }

    private function free(BaseBuilder $query, int $now): BaseBuilder
    {
        return $query->groupStart()->where('claim', null)->orWhere('claimed_until <=', $now)->groupEnd();
    }

    private function oldest(BaseBuilder $query): BaseBuilder
    {
        return $query->orderBy('created_at', 'ASC')->orderBy('id', 'ASC');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rows(BaseBuilder $query): array
    {
        $result = $query->get();
        $this->check($result);

        return $result->getResultArray();
    }

    /**
     * With DBDebug off a failed query only returns false.
     */
    private function check(mixed $result): void
    {
        if ($result === false) {
            throw new BufferException('A database query failed');
        }
    }
}
