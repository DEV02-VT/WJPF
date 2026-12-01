<?php

use Symfony\Component\HttpClient\HttpClient;

/*
 * Import of published events from jigsawevent into the appointment table.
 * Called by cron/sync_jigsawevent.php.
 *
 * The feed is always complete: an imported event that is missing in the feed has
 * been withdrawn. Rows are only marked, never deleted. Manual appointments
 * (source = 'manual') are never touched.
 */

const JIGSAWEVENT_STATUS_CANCELLED = 5;
// Published, completed, cancelled, save the date
const JIGSAWEVENT_KNOWN_STATUS = [3, 4, 5, 6];
const JIGSAWEVENT_MAX_BYTES = 5 * 1024 * 1024;

/**
 * Loads the feed and returns the list of events. Throws on every irregularity,
 * so that an incomplete answer can never be mistaken for withdrawn events.
 */
function fetch_jigsawevent_events(): array
{
    $url = defined('Config::JIGSAWEVENT_API_URL') ? trim((string)constant('Config::JIGSAWEVENT_API_URL')) : '';
    $key = defined('Config::JIGSAWEVENT_API_KEY') ? trim((string)constant('Config::JIGSAWEVENT_API_KEY')) : '';
    if ($url === '' || $key === '') {
        throw new RuntimeException('JIGSAWEVENT_API_URL or JIGSAWEVENT_API_KEY is not configured');
    }
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    // The key travels in the header, so plain http is for the local machine only.
    if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true))) {
        throw new RuntimeException('JIGSAWEVENT_API_URL must use https');
    }

    $client = HttpClient::create();
    $response = $client->request('GET', rtrim($url, '/') . '/feed/events', [
        'headers' => ['X-API-Key' => $key, 'Accept' => 'application/json'],
        'timeout' => 10,
        'max_duration' => 20,
        'max_redirects' => 0,
        'on_progress' => function (int $loaded): void {
            if ($loaded > JIGSAWEVENT_MAX_BYTES) {
                throw new RuntimeException('Feed is too large');
            }
        },
    ]);
    $status = $response->getStatusCode();
    if ($status !== 200) {
        throw new RuntimeException('Feed answered with HTTP status ' . $status);
    }
    return parse_jigsawevent_feed($response->getContent());
}

function parse_jigsawevent_feed(string $json): array
{
    $data = json_decode($json, true);
    $events = is_array($data) ? ($data['data']['events'] ?? null) : null;
    $count = is_array($data) ? ($data['data']['count'] ?? null) : null;
    if (!is_array($events) || !array_is_list($events) || !is_int($count)) {
        throw new RuntimeException('Feed is not valid');
    }
    if ($count !== count($events)) {
        throw new RuntimeException('Feed is incomplete: ' . count($events) . ' of ' . $count . ' events');
    }
    return $events;
}

/** Event id, or 0 if the entry carries none. */
function jigsawevent_event_id(mixed $event): int
{
    $id = is_array($event) ? ($event['id'] ?? null) : null;
    return is_int($id) && $id > 0 && $id <= 2147483647 ? $id : 0;
}

/** Returns the columns of the appointment, or null if the event is not usable. */
function map_jigsawevent_event(array $event): ?array
{
    $status = $event['status'] ?? null;
    $begin = jigsawevent_date($event['begin'] ?? null);
    $headline = jigsawevent_text($event['title'] ?? '', 255);
    if (!in_array($status, JIGSAWEVENT_KNOWN_STATUS, true) || $begin === null || $headline === '') {
        return null;
    }

    $end = jigsawevent_date($event['end'] ?? null);
    if ($end !== null && $end < $begin) {
        $end = null;
    }

    $online = ($event['online'] ?? false) === true;
    $location = is_array($event['location'] ?? null) && !$online ? $event['location'] : [];
    $name = jigsawevent_string($location['name'] ?? '');
    $town = jigsawevent_string($location['town'] ?? '');
    $place = $online ? 'Online'
        : implode(', ', array_unique(array_filter([$name, $town], fn($part) => $part !== '')));

    // The country is optional: several events do not carry one.
    $country = strtoupper(jigsawevent_string($location['country_code'] ?? ''));
    $latitude = jigsawevent_coordinate($location['latitude'] ?? '', 90);
    $longitude = jigsawevent_coordinate($location['longitude'] ?? '', 180);
    if ($latitude === '' || $longitude === '') {
        $latitude = $longitude = '';
    }

    return [
        'headline' => $headline,
        'link' => jigsawevent_link($event['url'] ?? ''),
        'place' => jigsawevent_text($place, 255),
        'begin' => $begin,
        'end' => $end,
        'street' => jigsawevent_text($location['street'] ?? '', 100),
        'house_number' => jigsawevent_text($location['house_number'] ?? '', 20),
        'zip' => jigsawevent_text($location['zip'] ?? '', 10),
        'town' => jigsawevent_text($town, 100),
        'country_code' => preg_match('/^[A-Z]{2}$/D', $country) ? $country : '',
        'latitude' => $latitude,
        'longitude' => $longitude,
        'organizer' => jigsawevent_text($event['organizer'] ?? '', 255),
        'save_the_date' => ($event['save_the_date'] ?? false) === true ? 1 : 0,
        'sync_status' => $status === JIGSAWEVENT_STATUS_CANCELLED
            ? GLB_APPOINTMENT_SYNC_CANCELLED : GLB_APPOINTMENT_SYNC_ACTIVE,
    ];
}

/** Plain text without control characters and without 4-byte characters (the tables are utf8, not utf8mb4). */
function jigsawevent_string(mixed $value): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        return '';
    }
    $value = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $value);
    return trim(preg_replace('/[\s\p{Cc}]+/u', ' ', $value));
}

/** Escaped like form input (decode()), shortened so that the escaped text fits the column. */
function jigsawevent_text(mixed $value, int $max): string
{
    $text = mb_substr(jigsawevent_string($value), 0, $max);
    while (mb_strlen(decode($text)) > $max) {
        $text = mb_substr($text, 0, -1);
    }
    return decode(rtrim($text));
}

function jigsawevent_date(mixed $value): ?string
{
    if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m)) {
        return null;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $value : null;
}

function jigsawevent_coordinate(mixed $value, int $limit): string
{
    $value = jigsawevent_string(is_int($value) || is_float($value) ? (string)$value : $value);
    if (!preg_match('/^-?\d{1,3}(\.\d{1,20})?$/D', $value) || abs((float)$value) > $limit) {
        return '';
    }
    return $value;
}

function jigsawevent_link(mixed $value): string
{
    $url = jigsawevent_string($value);
    return strlen($url) <= 2000 && preg_match('~^https?://[^\s<>"\\\\]+$~Di', $url) ? $url : '';
}

function jigsawevent_sql_value(string|int|null $value): string
{
    return $value === null ? 'NULL' : "'" . escape((string)$value) . "'";
}

/** Returns 'created', 'updated' or 'unchanged'. Never touches hidden, author and association. */
function upsert_jigsawevent_appointment(int $external_id, array $fields, ?array $existing): string
{
    if ($existing === null) {
        $columns = implode(', ', array_map(fn($column) => "`$column`", array_keys($fields)));
        $values = implode(', ', array_map('jigsawevent_sql_value', $fields));
        query("INSERT INTO appointment ($columns, type, source, external_id, synced_at)
            VALUES ($values, " . GLB_APPOINTMENT_TYPE_COMPETITION . ", '" . GLB_APPOINTMENT_SOURCE_JIGSAWEVENT . "', $external_id, NOW())");
        return 'created';
    }

    $set = [];
    foreach ($fields as $column => $value) {
        $old = $existing[$column];
        if (($old === null) !== ($value === null) || (string)$old !== (string)$value) {
            $set[] = "`$column` = " . jigsawevent_sql_value($value);
        }
    }
    $result = count($set) > 0 ? 'updated' : 'unchanged';
    $set[] = 'synced_at = NOW()';
    query('UPDATE appointment SET ' . implode(', ', $set) . ' WHERE id = ' . (int)$existing['id']);
    return $result;
}

/** Manual appointments that could be the same event: same day and, if known, same country. */
function find_jigsawevent_duplicates(array $fields): array
{
    $sql = "SELECT id, headline FROM appointment WHERE source = 'manual' AND begin = " . jigsawevent_sql_value($fields['begin']);
    if ($fields['country_code'] !== '') {
        $sql .= " AND country_code IN ('', " . jigsawevent_sql_value($fields['country_code']) . ")";
    }
    return query_array($sql);
}

/**
 * Applies the events to the database. Everything happens in one transaction,
 * a dry run rolls it back.
 */
function sync_jigsawevent(array $events, bool $dry_run = false): array
{
    $stats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'withdrawn' => 0, 'skipped' => 0,
        'messages' => [], 'error' => ''];
    $source = GLB_APPOINTMENT_SOURCE_JIGSAWEVENT;

    sql_begin();
    try {
        $existing = [];
        foreach (query_array("SELECT * FROM appointment WHERE source = '$source'") as $row) {
            $existing[(int)$row['external_id']] = $row;
        }

        $seen = [];
        $unidentified = false;
        foreach ($events as $event) {
            $id = jigsawevent_event_id($event);
            if ($id === 0 || isset($seen[$id])) {
                // Without a reliable id it is unknown which event is meant.
                $unidentified = $unidentified || $id === 0;
                $stats['skipped']++;
                $stats['messages'][] = $id === 0 ? 'Skipped: event without valid id' : "Skipped: event $id occurs twice";
                continue;
            }
            // Also an unusable event is present in the feed, hence not withdrawn.
            $seen[$id] = true;
            $fields = map_jigsawevent_event($event);
            if ($fields === null) {
                $stats['skipped']++;
                $stats['messages'][] = "Skipped: event $id is not valid";
                continue;
            }
            $result = upsert_jigsawevent_appointment($id, $fields, $existing[$id] ?? null);
            $stats[$result]++;
            if ($dry_run && $result !== 'unchanged') {
                $stats['messages'][] = ucfirst($result) . ": $id " . $fields['begin'] . ' ' . $fields['headline'];
            }
            if ($dry_run && $result === 'created') {
                foreach (find_jigsawevent_duplicates($fields) as $row) {
                    $stats['messages'][] = "  Possible duplicate of manual appointment {$row['id']}: {$row['headline']}";
                }
            }
        }

        mark_withdrawn_jigsawevent_appointments($existing, $seen, $unidentified, $stats, $dry_run);

        if ($dry_run) {
            sql_rollback();
        } else {
            sql_commit();
        }
    } catch (Throwable $e) {
        sql_rollback();
        throw $e;
    }
    return $stats;
}

function mark_withdrawn_jigsawevent_appointments(array $existing, array $seen, bool $unidentified, array &$stats, bool $dry_run): void
{
    $today = date('Y-m-d');
    $current = array_filter($existing, fn($row) =>
        (int)$row['sync_status'] !== GLB_APPOINTMENT_SYNC_WITHDRAWN
        && ($row['begin'] >= $today || ($row['end'] !== null && $row['end'] >= $today)));
    $missing = array_diff_key($current, $seen);
    if (count($missing) === 0) {
        return;
    }
    if (count($seen) === 0 || $unidentified || (count($missing) > 5 && count($missing) > count($current) / 2)) {
        $stats['error'] = count($missing) . ' of ' . count($current)
            . ' imported events are missing in the feed - not marked as withdrawn, please check';
        return;
    }
    foreach ($missing as $id => $row) {
        query('UPDATE appointment SET sync_status = ' . GLB_APPOINTMENT_SYNC_WITHDRAWN
            . ', synced_at = NOW() WHERE id = ' . (int)$row['id']);
        $stats['withdrawn']++;
        if ($dry_run) {
            $stats['messages'][] = "Withdrawn: $id " . $row['headline'];
        }
    }
}
