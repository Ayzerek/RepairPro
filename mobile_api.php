<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const NEW_REQUEST = 'Жаңа';
const SERVICE_ERROR = 'Сервиске қосылу мүмкін болмады.';

class MobileApiError extends RuntimeException {}

function readInput(): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        throw new MobileApiError('POST сұрауын жіберіңіз.', 405);
    }
    $contentType = explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0];
    if (strtolower(trim($contentType)) !== 'application/json') {
        throw new MobileApiError('Сұрауды JSON пішімінде жіберіңіз.', 415);
    }
    $raw = file_get_contents('php://input', false, null, 0, 32769);
    if ($raw === false || strlen($raw) > 32768) {
        throw new MobileApiError('Сұрау көлемі тым үлкен.', 413);
    }
    $input = json_decode($raw);
    if (!$input instanceof stdClass || !is_string($input->action ?? null)) {
        throw new MobileApiError('Сұрау пішімі қате.', 400);
    }
    return (array) $input;
}

// Legacy API-only installations have no staff registry. Ordinary client access still works there.
function mobileClientGrant(PDO $pdo, array $user): ?string
{
    if (in_array($user['role'], ['client','user'], true)) return 'client';
    if ($user['role'] !== 'admin') return null;
    try {
        $query = $pdo->prepare("SELECT grant_key FROM repair_staff_access WHERE user_id=? AND owner_slot=1 AND role='admin' AND retain_mobile_client=1");
        $query->execute([$user['id']]);
        $grant = $query->fetchColumn();
        return is_string($grant) && strlen($grant)===64 ? $grant : null;
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02','42S22'], true)) throw $e;
        return null;
    }
}

function mobileSessionProof(array $row, string $grant): string
{
    return hash('sha256', $row['id'] . "\0" . $row['password'] . "\0" . $grant);
}

function clientLogin(PDO $pdo, array $input): void
{
    $email = is_string($input['email'] ?? null) ? trim($input['email']) : '';
    $password = $input['password'] ?? null;
    $sql = "SELECT id, password, role FROM users WHERE email = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $grant = $user && is_string($password) && password_verify($password, $user['password'])
        ? mobileClientGrant($pdo, $user) : null;
    if ($grant === null) {
        throw new MobileApiError('Электрондық пошта немесе құпиясөз қате.', 401);
    }
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Session regeneration failed');
    }
    // Apache may keep the temporary pre-login ID as well as the rotated ID.
    // This endpoint owns its session cookie; publish only the final authenticated ID.
    header_remove('Set-Cookie');
    $cookie = session_get_cookie_params();
    $cookie['expires'] = $cookie['lifetime'] > 0 ? time() + $cookie['lifetime'] : 0;
    unset($cookie['lifetime']);
    if (!setcookie(session_name(), session_id(), $cookie)) {
        throw new RuntimeException('Session cookie unavailable');
    }
    $_SESSION['repairpro_mobile_client_id'] = (int) $user['id'];
    $_SESSION['repairpro_mobile_proof'] = mobileSessionProof($user, $grant);
}

function clientDetails(PDO $pdo): array
{
    $stmt = $pdo->prepare("SELECT id, full_name, role, password FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['repairpro_mobile_client_id'] ?? 0]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);
    $grant = $client ? mobileClientGrant($pdo, $client) : null;
    $proof = $_SESSION['repairpro_mobile_proof'] ?? null;
    // Older mobile sessions carried only the ID. They remain valid only for ordinary clients.
    if ($grant === null || ($proof === null ? $grant !== 'client' :
        !is_string($proof) || !hash_equals(mobileSessionProof($client,$grant),$proof))) {
        throw new MobileApiError('Жалғастыру үшін жүйеге кіріңіз.', 401);
    }
    return ['id'=>$client['id'], 'full_name'=>$client['full_name']];
}

function mobileRequestSchema(PDO $pdo): array
{
    // The standalone mobile installation predates the desktop service and payment migrations.
    $names = $pdo->query("SELECT CONCAT(TABLE_NAME,'.',COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND (
            (TABLE_NAME='requests' AND COLUMN_NAME IN ('device','problem','device_type','description','payment_required','accepted_at'))
            OR (TABLE_NAME='repair_payments' AND COLUMN_NAME IN ('stage','price_set_at','owner_price'))
            OR (TABLE_NAME='repair_payment_links' AND COLUMN_NAME='request_id')
            OR (TABLE_NAME='repair_service_details' AND COLUMN_NAME IN ('received_at','courier_status'))
        )")->fetchAll(PDO::FETCH_COLUMN);
    $schema = array_fill_keys($names, true);
    // Prefer the repository's database.sql names when both complete pairs exist.
    foreach ([['device', 'problem'], ['device_type', 'description']] as [$device, $problem]) {
        if (isset($schema["requests.$device"], $schema["requests.$problem"])) {
            $schema['fields'] = [$device, $problem];
            return $schema;
        }
    }
    throw new RuntimeException('Unsupported requests table');
}

function listRequests(PDO $pdo, int $clientId, array $schema): array
{
    [$device, $problem] = $schema['fields'];
    $price = 'r.agreed_price';
    $join = '';
    if (isset($schema['requests.payment_required'])) {
        $price = 'CASE WHEN r.payment_required=1 THEN 0 ELSE r.agreed_price END';
        if (isset($schema['repair_payments.price_set_at'], $schema['repair_payments.owner_price'])) {
            $join = 'LEFT JOIN repair_payments p ON p.request_id=r.id';
            $price = 'CASE WHEN r.payment_required=1 AND (p.price_set_at IS NULL OR NOT (p.owner_price <=> r.agreed_price))
                THEN 0 ELSE r.agreed_price END';
        }
    }
    $stmt = $pdo->prepare("SELECT r.id,r.$device AS device,r.$problem AS problem,r.status,r.created_at,r.bring_date,$price AS agreed_price
        FROM requests r $join WHERE r.client_id=? ORDER BY r.created_at DESC,r.id DESC");
    $stmt->execute([$clientId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['agreed_price'] = (float) $row['agreed_price'];
        $row['status'] = $row['status'] ?? 'Белгісіз';
    }
    return $rows;
}

function requestId(array $input): int
{
    $id = $input['id'] ?? null;
    if (!is_int($id) || $id < 1 || $id > 2147483647) {
        throw new MobileApiError('Өтінім нөмірі қате.', 422);
    }
    return $id;
}

function requestFields(array $input): array
{
    $device = is_string($input['device'] ?? null) ? trim($input['device']) : '';
    $problem = is_string($input['problem'] ?? null) ? trim($input['problem']) : '';
    if (!preg_match('/\A.{2,150}\z/us', $device)) {
        throw new MobileApiError('Құрылғы атауы 2–150 таңба болуы керек.', 422);
    }
    if (!preg_match('/\A.{5,1000}\z/us', $problem)) {
        throw new MobileApiError('Ақау сипаттамасы 5–1000 таңба болуы керек.', 422);
    }
    if (!array_key_exists('bring_date', $input)) {
        throw new MobileApiError('Құрылғыны әкелетін күнді көрсетіңіз.', 422);
    }
    return [$device, $problem];
}

function bringDate(PDO $pdo, mixed $value, ?string $previous = null, bool $editing = false): ?string
{
    if ($editing && $value === null && $previous === null) {
        return null;
    }
    if (!is_string($value) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts)
        || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
        throw new MobileApiError('Әкелу күнін ЖЖЖЖ-АА-КК пішімінде көрсетіңіз.', 422);
    }
    if ($previous !== null && $value === substr($previous, 0, 10)) {
        return $previous;
    }
    if ($value < $pdo->query('SELECT CURRENT_DATE')->fetchColumn()) {
        throw new MobileApiError('Бүгінгі немесе кейінгі күнді таңдаңыз.', 422);
    }
    return $value . ' 00:00:00';
}

function lockMobileRequest(PDO $pdo, int $clientId, int $id, array $schema): array
{
    // The owner price and bank review actions lock this same request before changing payment data.
    $accepted = isset($schema['requests.accepted_at']) ? 'accepted_at' : 'NULL AS accepted_at';
    $stmt = $pdo->prepare("SELECT bring_date,$accepted FROM requests
        WHERE id=? AND client_id=? AND status=? FOR UPDATE");
    $stmt->execute([$id, $clientId, NEW_REQUEST]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);
    $denied = 'Бұл өтінімді өзгерту немесе өшіру мүмкін емес.';
    if (!$record || $record['accepted_at'] !== null) {
        throw new MobileApiError($denied, 409);
    }
    if (isset($schema['repair_payments.stage'])) {
        $issuedPrice = isset($schema['repair_payments.price_set_at']) ? ' OR price_set_at IS NOT NULL' : '';
        $stmt = $pdo->prepare("SELECT request_id FROM repair_payments
            WHERE request_id=? AND (stage<>'unselected' $issuedPrice) FOR UPDATE");
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() !== false) throw new MobileApiError($denied, 409);
    }
    if (isset($schema['repair_payment_links.request_id'])) {
        $stmt = $pdo->prepare('SELECT request_id FROM repair_payment_links WHERE request_id=? LIMIT 1 FOR UPDATE');
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() !== false) throw new MobileApiError($denied, 409);
    }
    if (isset($schema['repair_service_details.received_at'], $schema['repair_service_details.courier_status'])) {
        $stmt = $pdo->prepare("SELECT request_id FROM repair_service_details WHERE request_id=?
            AND (received_at IS NOT NULL OR courier_status NOT IN ('requested')) FOR UPDATE");
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() !== false) throw new MobileApiError($denied, 409);
    }
    return $record;
}

function updateRequest(PDO $pdo, int $clientId, array $input, array $schema): void
{
    $id = requestId($input);
    [$device, $problem] = requestFields($input);
    $pdo->beginTransaction();
    $record = lockMobileRequest($pdo, $clientId, $id, $schema);
    $date = bringDate($pdo, $input['bring_date'], $record['bring_date'], true);
    [$deviceColumn, $problemColumn] = $schema['fields'];
    $stmt = $pdo->prepare("UPDATE requests SET $deviceColumn = ?, $problemColumn = ?, bring_date = ?
        WHERE id = ? AND client_id = ? AND status = ?");
    $stmt->execute([$device, $problem, $date, $id, $clientId, NEW_REQUEST]);
    $pdo->commit();
}

function handleRequest(PDO $pdo, array $input): array
{
    if ($input['action'] === 'login') {
        unset($_SESSION['repairpro_mobile_client_id'], $_SESSION['repairpro_mobile_proof']);
        clientLogin($pdo, $input);
    }
    $client = clientDetails($pdo);
    $clientId = (int) $client['id'];
    $schema = mobileRequestSchema($pdo);
    switch ($input['action']) {
        case 'login':
        case 'list':
            break;
        case 'create':
            [$device, $problem] = requestFields($input);
            $date = bringDate($pdo, $input['bring_date']);
            [$deviceColumn, $problemColumn] = $schema['fields'];
            $stmt = $pdo->prepare("INSERT INTO requests (client_id, $deviceColumn, $problemColumn, bring_date, status)
                VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$clientId, $device, $problem, $date, NEW_REQUEST]);
            break;
        case 'update':
            updateRequest($pdo, $clientId, $input, $schema);
            break;
        case 'delete':
            $id = requestId($input);
            $pdo->beginTransaction();
            lockMobileRequest($pdo, $clientId, $id, $schema);
            $stmt = $pdo->prepare('DELETE FROM requests WHERE id = ? AND client_id = ? AND status = ?');
            $stmt->execute([$id, $clientId, NEW_REQUEST]);
            $pdo->commit();
            break;
        default:
            throw new MobileApiError('Сұралған әрекет белгісіз.', 400);
    }
    return ['ok' => true, 'name' => $client['full_name'], 'requests' => listRequests($pdo, $clientId, $schema)];
}

try {
    $input = readInput();
    session_name('PHPSESSID');
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
    if (!session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1])) {
        throw new RuntimeException('Session unavailable');
    }
    if ($input['action'] === 'logout') {
        unset($_SESSION['repairpro_mobile_client_id'], $_SESSION['repairpro_mobile_proof']);
        $response = ['ok' => true];
    } else {
        // Some existing db2.php files print connection errors and exit during loading.
        ob_start(static function (string $output, int $phase): string {
            if ($phase & PHP_OUTPUT_HANDLER_CLEAN) {
                return '';
            }
            http_response_code(500);
            return json_encode(['ok' => false, 'error' => SERVICE_ERROR], JSON_UNESCAPED_UNICODE);
        });
        try {
            require __DIR__ . '/db2.php';
        } finally {
            ob_end_clean();
        }
        $response = handleRequest($pdo, $input);
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $known = $e instanceof MobileApiError;
    http_response_code($known ? $e->getCode() : 500);
    $response = ['ok' => false, 'error' => $known ? $e->getMessage() : SERVICE_ERROR];
}
echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
