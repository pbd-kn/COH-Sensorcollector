<?php
declare(strict_types=1);

// Restricted vocabulary. MariaDB parses the remaining grammar in prepare().
// User-defined names must start with q_ (except the documented short aliases).
function cohReadQuery(string $sql): string
{
    if (strlen($sql) > 16000) {
        throw new InvalidArgumentException();
    }
    $sql = trim($sql);
    if (str_ends_with($sql, ';')) {
        $sql = substr($sql, 0, -1);
    }
    $words = explode(' ', 'select union all with as from where join inner left right outer cross on and or not is null between in like distinct group by having order asc desc limit offset case when then else end over partition rows unbounded preceding current row decimal signed unsigned char tl_coh_sensors tl_coh_sensorvalue tl_coh_sensoreinheiten tl_coh_sensortypen id sensorid outputmode sensor tstamp sensorvalue einheit sensortype text s v e t base ende wert einheit_id verbrauch_seit_tagesbeginn gespeicherte_einheit');
    $functions = explode(' ', 'min max avg sum count round abs coalesce nullif ifnull cast lag lead row_number date from_unixtime date_format json_extract json_unquote greatest least');
    if (!preg_match('/\A(?:select|with)\b/i', $sql) || str_contains($sql, '--') || str_contains($sql, '/*')) {
        throw new InvalidArgumentException();
    }
    $pattern = <<<'REGEX'
~\G(?:[ \r\n\t]+|'(?:[^'\\\x00]|'')*+'|[a-zA-Z_][a-zA-Z_0-9]*|[0-9]+(?![a-zA-Z_0-9])|[(),.*+/<>=!-])~
REGEX;
    $depth = 0;
    $previous = '';
    for ($i = 0; $i < strlen($sql); $i += strlen($token)) {
        if (!preg_match($pattern, $sql, $match, 0, $i)) {
            throw new InvalidArgumentException();
        }
        $token = strtolower($match[0]);
        if (trim($token) === '') {
            continue;
        }
        if ($token === '(') {
            if (++$depth > 24 || (preg_match('/^[a-z_]/', $previous)
                && !in_array($previous, $functions, true)
                && !in_array($previous, ['as','in','over','decimal','where','and','or','not','on','when','then','else','select','from','join','by','having'], true))) {
                throw new InvalidArgumentException();
            }
        } elseif ($token === ')') {
            --$depth;
        } elseif (preg_match('/^[a-z_]/', $token) && !in_array($token, $words, true)
            && !in_array($token, $functions, true) && !str_starts_with($token, 'q_')) {
            throw new InvalidArgumentException();
        }
        $previous = $token;
    }
    return $sql;
}

if (PHP_SAPI === 'cli') {
    return;
}
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__.'/api_env.php';

function cohSqlError(int $status, string $code): never
{
    http_response_code($status);
    exit(json_encode(['ok' => false, 'error' => $code]));
}

if (!hash_equals(cohRequireApiToken(), $_SERVER['HTTP_X_COH_TOKEN'] ?? '')) {
    cohSqlError(401, 'unauthorized');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cohSqlError(405, 'post_required');
}
$body = file_get_contents('php://input', false, null, 0, 100001);
$queries = json_decode($body, true, 8)['sql'] ?? null;
if (strlen($body) > 100000 || !is_array($queries) || !array_is_list($queries) || !$queries || count($queries) > 5) {
    cohSqlError(400, 'invalid_request');
}
try {
    foreach ($queries as &$query) {
        if (!is_string($query)) {
            cohSqlError(400, 'invalid_request');
        }
        $query = cohReadQuery($query);
    }
    unset($query);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $password = trim((string) file_get_contents('/etc/coh-ki.password'));
    if ($password === '') {
        cohSqlError(503, 'configuration');
    }
    $db = new mysqli('localhost', 'coh_ki', $password, 'co5_solar');
    $db->set_charset('utf8mb4');
    $db->query("SET SESSION sql_mode='NO_BACKSLASH_ESCAPES,STRICT_TRANS_TABLES', max_statement_time=5, sql_select_limit=501");
    $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
    $results = [];
    $size = 0;
    foreach ($queries as $query) {
        $stmt = $db->prepare($query);
        $stmt->execute();
        $fields = $stmt->result_metadata()->fetch_fields();
        $names = array_column($fields, 'name');
        if (count(array_unique($names)) !== count($names)) {
            cohSqlError(422, 'duplicate_columns');
        }
        $values = array_fill(0, count($names), null);
        $stmt->bind_result(...$values);
        $rows = [];
        while ($stmt->fetch()) {
            $row = json_encode(array_combine($names, $values), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $size += strlen($row) + 1;
            if (count($rows) >= 500 || $size > 999800) {
                cohSqlError(413, 'result_limit');
            }
            $rows[] = $row;
        }
        $stmt->close();
        $results[] = '{"rows":['.implode(',', $rows).']}';
    }
    $db->rollback();
    echo '{"ok":true,"results":['.implode(',', $results).']}';
} catch (InvalidArgumentException) {
    cohSqlError(422, 'restricted_sql');
} catch (mysqli_sql_exception $e) {
    cohSqlError(422, $e->getCode() === 1969 ? 'timeout' : 'query_failed');
} catch (Throwable) {
    cohSqlError(500, 'server_error');
}
