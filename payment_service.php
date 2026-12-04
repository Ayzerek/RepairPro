<?php
declare(strict_types=1);
require_once __DIR__.'/repair_service.php';

function payCsrf(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    return $_SESSION['rp_payment_csrf'] ??= bin2hex(random_bytes(32));
}

function payCheckCsrf(mixed $token): void
{
    if (!is_string($token) || !hash_equals(payCsrf(), $token)) {
        throw new RepairServiceError('Бетті жаңартып, қайталап көріңіз.', 403);
    }
}

function payViewer(PDO $pdo, array $roles): array
{
    $viewer = rpWebUser($pdo);
    if (!$viewer || !in_array($viewer['role'], $roles, true)) {
        throw new RepairServiceError('Бұл әрекетке рұқсат жоқ.', 403);
    }
    return $viewer;
}

function payBank(mixed $bank): string
{
    if (!in_array($bank, ['kaspi','halyk'], true)) throw new RepairServiceError('Банкті таңдаңыз.', 422);
    return $bank;
}

function payLink(string $bank, mixed $input, ?string $amount = null): string
{
    $url = is_string($input) ? trim($input) : '';
    $parts = parse_url($url);
    $host = strtolower((string)($parts['host'] ?? ''));
    $path = $parts['path'] ?? '';
    $route = $bank === 'kaspi' ? '/pay/' : '/api/redirect/invoice-link/';
    $hosts = $bank === 'kaspi' ? ['pay.kaspi.kz','kaspi.kz'] : ['epay.homebank.kz'];
    if (strlen($url) > 2048 || !is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
        || !in_array($host, $hosts, true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
        || isset($parts['fragment']) || !str_starts_with($path, $route)
        || !preg_match('~\A[A-Za-z0-9_-][A-Za-z0-9._-]*\z~D', substr($path, strlen($route)))
        || !filter_var($url, FILTER_VALIDATE_URL) || preg_match('~[\x00-\x20\x7f-\xff\\\\]|%(?:0[0-9a-f]|1[0-9a-f]|7f|5c)~i', $url)) {
        throw new RepairServiceError('Осы банктің ресми төлем сілтемесін енгізіңіз.', 422);
    }
    if (isset($parts['query'])) {
        $seen = [];
        foreach (explode('&', $parts['query']) as $pair) {
            [$key,$rawValue] = array_pad(explode('=', $pair, 2), 2, '');
            $key = strtolower(rawurldecode($key));
            if (isset($seen[$key]) || !preg_match('/\A[a-z0-9_-]+\z/D', $key)) {
                throw new RepairServiceError('Банк берген бастапқы сілтемені енгізіңіз.', 422);
            }
            $seen[$key] = true;
            if ($key === 'amount' && $amount !== null) {
                $rawValue = rawurldecode($rawValue);
                if (!preg_match('/\A([0-9]{1,14})(?:\.([0-9]{1,2}))?\z/D', $rawValue, $match)
                    || ((ltrim($match[1], '0') ?: '0').'.'.str_pad($match[2] ?? '', 2, '0')) !== $amount) {
                    throw new RepairServiceError('Сілтемеде көрсетілген сома жөндеу бағасына сәйкес келмейді.', 422);
                }
            }
        }
    }
    return 'https://'.$host.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
}

function payLinkIdentity(string $url): ?string
{
    $parts = parse_url($url);
    $identity = $parts['host'].$parts['path'];
    if ($parts['host'] === 'epay.homebank.kz') return $identity;

    // Kaspi's ordinary outlet link is reusable. Its invoice QR format adds numbered
    // bill identifiers. Marketing tags cannot change the identity of a specific bill.
    parse_str($parts['query'] ?? '', $params);
    $params = array_change_key_case($params, CASE_LOWER);
    $invoice = array_filter($params, static fn($key) => preg_match('/^[0-9]+$/D', (string)$key)
        || in_array($key, ['invoice','invoice_id','order_id'], true), ARRAY_FILTER_USE_KEY);
    if ($invoice) {
        $invoice['service_id'] = $params['service_id'] ?? '';
        ksort($invoice, SORT_STRING);
        return $identity.'?'.http_build_query($invoice,'','&',PHP_QUERY_RFC3986);
    }
    if (isset($params['amount'])) {
        [$whole,$fraction] = array_pad(explode('.', $params['amount'], 2), 2, '');
        return $identity.'?amount='.(ltrim($whole,'0') ?: '0').'.'.str_pad($fraction,2,'0');
    }
    return $parts['host'] === 'pay.kaspi.kz' ? null : $identity;
}

function payReference(mixed $value): string
{
    $ref = is_string($value) ? strtoupper(trim($value)) : '';
    if (!preg_match('~\A[A-Z0-9][A-Z0-9./_-]{3,79}\z~D', $ref)) {
        throw new RepairServiceError('Чек нөмірі 4–80 таңбадан тұруы керек. Латын әріптері мен сандарды қолданыңыз.', 422);
    }
    return $ref;
}

function payRows(PDO $pdo, string $where, array $params): array
{
    [$pairs] = repairColumns($pdo);
    $device = repairDeviceSelect($pairs, 0);
    $problem = repairDeviceSelect($pairs, 1);
    $sql = "SELECT r.id, $device AS device, $problem AS problem, u.full_name AS client_name,
        r.status AS repair_status, r.created_at, r.payment_required, r.accepted_at, d.received_at, d.warranty_parent_id, d.courier_status,
        CAST(COALESCE(r.agreed_price,0) AS DECIMAL(16,2)) AS amount,
        COALESCE(p.version,0) AS version, COALESCE(p.stage,'unselected') AS stage, p.bank,
        COALESCE(p.price_version,0) AS price_version, p.price_set_at, p.owner_price,
        p.invoice_amount, p.receipt_ref, p.bank_ref, p.reason, p.submitted_at, p.reviewed_at,
        IF(kl.amount=r.agreed_price AND kl.price_version=p.price_version,kl.invoice_url,NULL) AS kaspi_url,
        IF(hl.amount=r.agreed_price AND hl.price_version=p.price_version,hl.invoice_url,NULL) AS halyk_url
        FROM requests r LEFT JOIN users u ON u.id=r.client_id LEFT JOIN repair_payments p ON p.request_id=r.id
        LEFT JOIN repair_service_details d ON d.request_id=r.id
        LEFT JOIN repair_payment_links kl ON kl.id=(SELECT MAX(k.id) FROM repair_payment_links k
            WHERE k.request_id=r.id AND k.bank='kaspi')
        LEFT JOIN repair_payment_links hl ON hl.id=(SELECT MAX(h.id) FROM repair_payment_links h
            WHERE h.request_id=r.id AND h.bank='halyk')
        WHERE $where ORDER BY (p.stage='submitted') DESC,r.id DESC";
    return repairStatement($pdo, $sql, $params)->fetchAll(PDO::FETCH_ASSOC);
}

function payCanPrice(array $row): bool
{
    $isApplication = in_array(repairCanonicalStatus((string)$row['repair_status']), [REPAIR_NEW,'Алып келуді күтуде'], true);
    $activeDispatch = in_array($row['courier_status'], ['assigned','picked_up'], true);
    return $row['received_at'] === null && $row['warranty_parent_id'] === null && $row['accepted_at'] === null
        && !in_array($row['stage'], ['submitted','confirmed'], true) && ($isApplication || $activeDispatch);
}

function payModel(array $row, bool $owner): array
{
    $row['id'] = (int)$row['id'];
    $row['version'] = (int)$row['version'];
    $row['price_version'] = (int)$row['price_version'];
    $row['payment_required'] = (bool)$row['payment_required'];
    $row['repair_status'] = repairCanonicalStatus((string)$row['repair_status']);
    $row['needs_price'] = $row['amount'] === '0.00' || ($row['payment_required'] &&
        ($row['price_set_at'] === null || $row['owner_price'] !== $row['amount']));
    $row['can_set_price'] = $owner && payCanPrice($row);
    $row['currency'] = 'KZT';
    $row['price_changed'] = $row['invoice_amount'] !== null && $row['invoice_amount'] !== $row['amount'];
    $row['quote'] = hash('sha256', serialize([$row['id'],'KZT',$row['amount'],$row['device'],$row['problem'],$row['price_version']]));
    $links = ['kaspi'=>$row['kaspi_url'], 'halyk'=>$row['halyk_url']];
    $row['state'] = $row['stage'];
    if ($row['stage'] === 'selected') {
        $row['state'] = !$row['needs_price'] && !$row['price_changed'] && $links[$row['bank']] !== null ? 'ready' : 'awaiting_link';
    }
    foreach ($links as $bank => $url) {
        if (!$owner && ($row['bank'] !== $bank || $row['state'] !== 'ready')) $links[$bank] = null;
    }
    $row['links'] = $links;
    unset($row['stage'], $row['kaspi_url'], $row['halyk_url']);
    return $row;
}

function payState(PDO $pdo, int $id): array
{
    $viewer = payViewer($pdo, ['client','admin']);
    $owner = $viewer['role'] === 'admin';
    $rows = $owner ? payRows($pdo, 'r.id=?', [$id]) : payRows($pdo, 'r.id=? AND r.client_id=?', [$id,$viewer['id']]);
    if (!$rows) throw new RepairServiceError('Өтінім табылмады.', 404);
    return payModel($rows[0], $owner);
}

function payOwnerQueue(PDO $pdo): array
{
    payViewer($pdo, ['admin']);
    return array_map(static fn($row) => payModel($row, true), payRows($pdo, '1=1', []));
}

function payReview(PDO $pdo, array $row, int $actor, string $event, string $receipt, ?string $ref, ?string $reason): void
{
    repairStatement($pdo, 'INSERT INTO repair_payment_reviews(request_id,actor_id,event,bank,amount,receipt_ref,bank_ref,reason)
        VALUES(?,?,?,?,?,?,?,?)', [$row['id'],$actor,$event,$row['bank'],$row['invoice_amount'],$receipt,$ref,$reason]);
}

function payCurrent(array $row, array $post): void
{
    if (filter_var($post['version'] ?? null, FILTER_VALIDATE_INT) !== $row['version']) {
        throw new RepairServiceError('Төлем деректері өзгерді. Бетті жаңартыңыз.', 409);
    }
}

function payCheckQuote(array $row, array $post, bool $requirePrice = true): void
{
    if (!is_string($post['quote'] ?? null) || !hash_equals($row['quote'], $post['quote'])) {
        throw new RepairServiceError('Келісілген баға өзгерді. Соманы қайта тексеріңіз.', 409);
    }
    if ($requirePrice && ($row['needs_price'] || !preg_match('/\A[0-9]+\.[0-9]{2}\z/D', $row['amount']))) {
        throw new RepairServiceError('Алдымен сервис иесі ақауды қарап, жөндеу бағасын белгілеуі керек.', 409);
    }
}

function payApply(PDO $pdo, int $id, array $post): void
{
    payCheckCsrf($post['csrf'] ?? null);
    $roles = ['set_price'=>'admin','choose'=>'client','attach'=>'admin','submit'=>'client','confirm'=>'admin','reject'=>'admin'];
    $action = $post['action'] ?? '';
    if (!is_string($action) || !isset($roles[$action])) throw new RepairServiceError('Әрекет табылмады.', 400);
    if (array_intersect(['amount','invoice_amount','currency','status','state','stage','client_id','actor_id'], array_keys($post))) {
        throw new RepairServiceError('Төлем деректерін жаңартып көріңіз.', 422);
    }
    try {
        repairTransaction($pdo, function () use ($pdo, $id, $post, $roles, $action) {
            // The request is the serialization point, even before a payment record exists.
            $isOwner = $roles[$action] === 'admin';
            $accountId = (int)($_SESSION['user_id'] ?? 0);
            $query = $isOwner ? 'SELECT id FROM requests WHERE id=? FOR UPDATE'
                : 'SELECT id FROM requests WHERE id=? AND client_id=? FOR UPDATE';
            $found = repairStatement($pdo, $query, $isOwner ? [$id] : [$id,$accountId])->fetchColumn();
            if ($isOwner) repairStatement($pdo, 'SELECT user_id FROM repair_staff_access WHERE user_id=? FOR UPDATE', [$accountId]);
            $viewer = payViewer($pdo, [$roles[$action]]);
            if (!$found) throw new RepairServiceError('Өтінім табылмады.', 404);
            $row = payModel(payRows($pdo, 'r.id=?', [$id])[0], true);
            $state = $row['state'];
            if ($action === 'set_price') {
                if (!$row['can_set_price']) throw new RepairServiceError('Бұл өтінімнің бағасын қазір өзгертуге болмайды.', 409);
                payCheckQuote($row,$post,false);
                payCurrent($row,$post);
                $price = payPrice($post['price'] ?? null);
                if ($row['payment_required'] && !$row['needs_price'] && $price === $row['amount']) return;
                repairStatement($pdo,'UPDATE requests SET agreed_price=?,payment_required=1 WHERE id=?',[$price,$id]);
                if ($row['version'] === 0) repairStatement($pdo,'INSERT INTO repair_payments(request_id) VALUES(?)',[$id]);
                repairStatement($pdo,"UPDATE repair_payments SET stage='unselected',bank=NULL,invoice_amount=NULL,receipt_ref=NULL,
                    bank_ref=NULL,reason=NULL,submitted_at=NULL,reviewed_at=NULL,price_set_at=CURRENT_TIMESTAMP,price_set_by=?,owner_price=?,
                    version=version+1,price_version=price_version+1 WHERE request_id=?",[$viewer['id'],$price,$id]);
                return;
            }
            if (in_array($action, ['choose','attach'], true)) {
                payCheckQuote($row, $post);
                $bank = payBank($post['bank'] ?? null);
                if (in_array($state, ['submitted','confirmed'], true)) throw new RepairServiceError('Бұл төлемді өзгертуге болмайды.', 409);
                $url = $action === 'attach' ? payLink($bank, $post['url'] ?? null, $row['amount']) : null;
                if ($action === 'attach' && $row['links'][$bank] === $url) return;
                if ($action === 'choose' && $row['bank'] === $bank && !$row['price_changed']
                    && in_array($state, ['ready','awaiting_link'], true)) return;
                payCurrent($row, $post);
                if ($row['version'] === 0) repairStatement($pdo, 'INSERT INTO repair_payments(request_id) VALUES(?)', [$id]);
                if ($action === 'attach') {
                    $identity = payLinkIdentity($url) ?? 'kaspi-outlet|'.$id.'|'.$row['version'].'|'.$url;
                    repairStatement($pdo, 'INSERT INTO repair_payment_links(request_id,bank,amount,invoice_url,url_hash,issued_by,price_version)
                        VALUES(?,?,?,?,UNHEX(SHA2(?,256)),?,?)', [$id,$bank,$row['amount'],$url,$identity,$viewer['id'],$row['price_version']]);
                    repairStatement($pdo, 'UPDATE repair_payments SET version=version+1 WHERE request_id=?', [$id]);
                } else {
                    repairStatement($pdo, "UPDATE repair_payments SET stage='selected',bank=?,invoice_amount=?,receipt_ref=NULL,
                        bank_ref=NULL,reason=NULL,submitted_at=NULL,reviewed_at=NULL,version=version+1 WHERE request_id=?",
                        [$bank,$row['amount'],$id]);
                }
                return;
            }
            if ($action === 'submit') {
                $receipt = payReference($post['receipt_ref'] ?? null);
                if (in_array($state, ['submitted','confirmed'], true) && $receipt === $row['receipt_ref']) return;
                payCurrent($row, $post);
                if ($state !== 'ready' || $row['price_changed'] || $row['needs_price']) throw new RepairServiceError('Қазіргі күйде төлемді жіберуге болмайды.', 409);
                repairStatement($pdo, "UPDATE repair_payments SET stage='submitted',receipt_ref=?,submitted_at=NOW(),version=version+1 WHERE request_id=?", [$receipt,$id]);
                payReview($pdo,$row,$viewer['id'],'submitted',$receipt,null,null);
                return;
            }
            $ref = $action === 'confirm' ? payReference($post['bank_ref'] ?? null) : null;
            $reason = $action === 'reject' ? ($post['reason'] ?? null) : null;
            if ($action === 'reject' && !in_array($reason, ['not_found','amount_mismatch','reference_mismatch'], true)) {
                throw new RepairServiceError('Тексеру нәтижесін таңдаңыз.', 422);
            }
            $next = $action === 'confirm' ? 'confirmed' : 'rejected';
            if ($state === $next && $row['bank_ref'] === $ref && $row['reason'] === $reason) return;
            payCurrent($row, $post);
            if ($state !== 'submitted' || ($next === 'confirmed' && ($row['price_changed'] || $row['needs_price']))) {
                throw new RepairServiceError('Төлем күйі немесе келісілген сома өзгерді.', 409);
            }
            repairStatement($pdo, 'UPDATE repair_payments SET stage=?,bank_ref=?,reason=?,reviewed_at=NOW(),version=version+1 WHERE request_id=?',
                [$next,$ref,$reason,$id]);
            payReview($pdo,$row,$viewer['id'],$next,$row['receipt_ref'],$ref,$reason);
            if ($next === 'confirmed' && $row['payment_required']) {
                repairStatement($pdo,"UPDATE requests SET accepted_at=COALESCE(accepted_at,CURRENT_TIMESTAMP),
                    status=CASE WHEN ?=1 THEN 'Алып келуді күтуде' ELSE status END WHERE id=?",[(int)($row['repair_status'] === REPAIR_NEW),$id]);
            }
        });
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) throw new RepairServiceError('Бұл банк сілтемесі немесе операция нөмірі бұрын тіркелген.', 409);
        throw $e;
    }
}

function payPrice(mixed $value): string
{
    $price = is_string($value) ? str_replace(',', '.', trim($value)) : '';
    if (!preg_match('/\A(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?\z/D', $price) || !preg_match('/[1-9]/', $price)) {
        throw new RepairServiceError('Жөндеу бағасын теңгемен, екі ондық таңбаға дейін енгізіңіз.', 422);
    }
    [$whole,$fraction] = array_pad(explode('.', $price, 2), 2, '');
    return $whole.'.'.str_pad($fraction,2,'0');
}

function paySendOffer(PDO $pdo, int $requestId, string $price, string $comment, string $csrf): void
{
    payCheckCsrf($csrf);
    $price = payPrice($price);
    $comment = repairText($comment, 0, 1000, 'Ұсыныс түсіндірмесі');
    repairTransaction($pdo, function () use ($pdo,$requestId,$price,$comment) {
        $request = repairStatement($pdo,'SELECT id,master_id,status,payment_required FROM requests WHERE id=? FOR UPDATE',[$requestId])->fetch(PDO::FETCH_ASSOC);
        $viewer = payViewer($pdo, ['master']);
        if (!$request || ($request['master_id'] !== null && (int)$request['master_id'] !== $viewer['id'])) {
            throw new RepairServiceError('Өтінім табылмады.', 404);
        }
        if ($request['payment_required'] || repairCanonicalStatus($request['status']) !== REPAIR_NEW) throw new RepairServiceError('Бұл өтінімнің бағасын сервис иесі белгілейді.', 409);
        $already = repairStatement($pdo, "SELECT 1 FROM offers WHERE request_id=? AND master_id=? AND price=?
            AND comment=? AND (status IS NULL OR status='pending') LIMIT 1", [$requestId,$viewer['id'],$price,$comment])->fetchColumn();
        if (!$already) repairStatement($pdo,'INSERT INTO offers(request_id,master_id,price,comment) VALUES(?,?,?,?)',[$requestId,$viewer['id'],$price,$comment]);
    });
}

function payAcceptOffer(PDO $pdo, int $requestId, int $offerId, string $csrf): void
{
    payCheckCsrf($csrf);
    repairTransaction($pdo, function () use ($pdo,$requestId,$offerId) {
        $request = repairStatement($pdo,'SELECT id,client_id,master_id,status,agreed_price,payment_required FROM requests WHERE id=? FOR UPDATE',[$requestId])->fetch(PDO::FETCH_ASSOC);
        $viewer = payViewer($pdo, ['client']);
        if (!$request || (int)$request['client_id'] !== $viewer['id']) throw new RepairServiceError('Өтінім табылмады.', 404);
        if ($request['payment_required']) throw new RepairServiceError('Өтінім банк төлемі расталған соң қабылданады.', 409);
        $offer = repairStatement($pdo,'SELECT id,price,status,master_id FROM offers WHERE id=? AND request_id=? FOR UPDATE',[$offerId,$requestId])->fetch(PDO::FETCH_ASSOC);
        if (!$offer) throw new RepairServiceError('Ұсыныс табылмады.', 404);
        if ($offer['status'] === 'accepted' && (int)$request['master_id'] === (int)$offer['master_id']
            && $request['agreed_price'] === $offer['price']) return;
        $payment = repairStatement($pdo,'SELECT stage FROM repair_payments WHERE request_id=?',[$requestId])->fetchColumn();
        if (in_array($payment, ['submitted','confirmed'], true) || !in_array($offer['status'], [null,'pending'], true)
            || repairCanonicalStatus($request['status']) !== REPAIR_NEW || !preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/D', (string)$offer['price'])
            || !preg_match('/[1-9]/', (string)$offer['price'])
            || ($request['master_id'] !== null && (int)$request['master_id'] !== (int)$offer['master_id'])
            || !rpApprovedStaff($pdo,(int)$offer['master_id'],'master')) {
            throw new RepairServiceError('Бұл баға ұсынысын қазір қабылдау мүмкін емес.', 409);
        }
        repairStatement($pdo,"UPDATE requests SET master_id=?,agreed_price=?,status='Алып келуді күтуде' WHERE id=?",[$offer['master_id'],$offer['price'],$requestId]);
        repairStatement($pdo,"UPDATE offers SET status=IF(id=?,'accepted','rejected') WHERE request_id=? AND (status IS NULL OR status='pending')",[$offerId,$requestId]);
    });
}
