<?php
declare(strict_types=1);

final class ShiftStore
{
    private PDO $db;

    public function __construct(string $file)
    {
        $this->db = new PDO('sqlite:' . $file, options: [PDO::ATTR_TIMEOUT => 5]);
        $this->db->exec('CREATE TABLE IF NOT EXISTS shifts (
            id INTEGER PRIMARY KEY,
            employee TEXT NOT NULL,
            starts INTEGER NOT NULL,
            ends INTEGER NOT NULL CHECK (ends > starts),
            request_key TEXT NOT NULL UNIQUE
        );
        CREATE INDEX IF NOT EXISTS schedule ON shifts(employee, starts, ends)');
    }

    /** Serialize the read/check/write sequence across independent PHP workers. */
    public function reserve(string $key, string $employee, int $start, int $end): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $this->decide($key, $employee, $start, $end);
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function decide(string $key, string $employee, int $start, int $end): array
    {
        $lookup = $this->db->prepare('SELECT * FROM shifts WHERE request_key = ?');
        $lookup->execute([$key]);
        if ($row = $lookup->fetch()) {
            if ([$row['employee'], $row['starts'], $row['ends']] !== [$employee, $start, $end]) {
                return [409, ['error' => 'key_reused']];
            }
            return [200, ['id' => $row['id'], 'replayed' => true]];
        }

        // Half-open intervals allow back-to-back shifts.
        $check = $this->db->prepare(
            'SELECT 1 FROM shifts WHERE employee = ? AND starts < ? AND ends > ? LIMIT 1'
        );
        $check->execute([$employee, $end, $start]);
        if ($check->fetchColumn()) {
            return [409, ['error' => 'shift_overlap']];
        }

        $write = $this->db->prepare(
            'INSERT INTO shifts(employee, starts, ends, request_key) VALUES (?, ?, ?, ?)'
        );
        $write->execute([$employee, $start, $end, $key]);
        return [201, ['id' => (int) $this->db->lastInsertId(), 'replayed' => false]];
    }

    public function schedule(string $employee): array
    {
        $query = $this->db->prepare("SELECT id, employee,
            datetime(starts, 'unixepoch') AS starts, datetime(ends, 'unixepoch') AS ends
            FROM shifts WHERE employee = ? ORDER BY starts");
        $query->execute([$employee]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
