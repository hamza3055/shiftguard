# ShiftGuard

**A scheduling API for two hard cases — overlapping shifts and requests retried after a timeout.**

PHP 8.4 · SQLite · Docker · HTTP integration tests

Two managers book the same employee at 09:00. Both see a free calendar. Only one reservation should succeed. ShiftGuard makes that decision inside a single database transaction, even when requests arrive at separate PHP workers.

**[Open the interactive demo →](https://hamza3055.github.io/shiftguard/)** · [Local setup](#try-it-locally) · [MIT license](LICENSE)

[![Animated walkthrough showing a booking, an idempotent retry, an overlap conflict and an adjacent shift](walkthrough.gif)](https://hamza3055.github.io/shiftguard/)

Try **Reserve shift → Retry last → Overlap → Back-to-back**. Four requests produce two confirmed bookings and twelve scheduled hours. To test key reuse, change a time without changing the last successful key and press **Reserve shift** again.

The playground simulates one day in your browser. Booking details stay in the tab and disappear on reload. Run the PHP project locally to test actual SQLite transactions and simultaneous requests.

## Try it locally

Run from the repository root with PHP 8.4+ and PDO SQLite.

```sh
php -S 127.0.0.1:8080 api.php
```

Or use Docker. Data in this disposable container lasts until it stops.

```sh
docker build -t shiftguard .
docker run --rm -p 127.0.0.1:8080:8080 shiftguard
```

In another terminal, try a booking, a retry, and a competing request.

```sh
for key in request-1 request-1 request-2; do
  curl -sS -w 'HTTP %{http_code}\n' http://127.0.0.1:8080/shifts \
    -H "Idempotency-Key: $key" -H 'Content-Type: application/json' \
    -d '{"employee":"e7","starts":"2026-06-01 09:00:00","ends":"2026-06-01 17:00:00"}'
done
curl -sS 'http://127.0.0.1:8080/shifts?employee=e7'
```

| Request on an empty database | Status | Result |
| --- | --- | --- |
| First booking | 201 | One shift created |
| Retry with identical key and fields | 200 | Original ID, replayed |
| Same time with a different key | 409 | `shift_overlap` |
| Same key with changed fields | 409 | `key_reused` |

Times are UTC in `YYYY-MM-DD HH:MM:SS`. Employee IDs and keys accept 1–64 ASCII letters, digits, underscores or hyphens. Successful keys are global and retained for the life of the database. Validation failures do not consume a key.

## Why the race is safe

```mermaid
sequenceDiagram
    participant A as Worker A
    participant DB as SQLite
    participant B as Worker B
    A->>DB: BEGIN IMMEDIATE
    B->>DB: BEGIN IMMEDIATE (waits)
    A->>DB: Check key and interval, insert, commit
    DB-->>A: Created
    DB-->>B: Writer lock granted
    B->>DB: Recheck against committed schedule
    DB-->>B: Replay or conflict
```

[ShiftStore.php](ShiftStore.php) checks the request key before checking for overlap. Otherwise a retry would conflict with its own reservation. The overlap predicate is `existing.start < requested.end AND existing.end > requested.start`. A shift ending at 17:00 can hand off to another starting at 17:00.

## Verify the behavior

```sh
python3 test.py
```

Requires Python 3.9+ and local PHP. Each test starts two independent HTTP servers against a shared temporary SQLite file. The concurrency test checks both responses and reads back the schedule to verify that exactly one row survived.

## Design limits

This is a local engineering demo with synthetic data and no authentication. Keep it on loopback. SQLite serializes writers across employees and returns a busy error after five seconds, mapped to HTTP 503 with a retry hint. For a multi-tenant deployment I would scope keys to the authenticated tenant and move the overlap rule into a PostgreSQL range exclusion constraint.

## License

[MIT](LICENSE) © 2026 Hamza Waheed Khatana
