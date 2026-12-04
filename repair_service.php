<?php
declare(strict_types=1);
require_once __DIR__.'/courier_tracking.php';
require_once __DIR__.'/auth.php';

class RepairServiceError extends RuntimeException {}

const REPAIR_NEW = 'Жаңа';
const REPAIR_HOURS = ['09:00','09:30','10:00','10:30','11:00','11:30','12:00','12:30','13:00',
    '13:30','14:00','14:30','15:00','15:30','16:00','16:30','17:00'];

function repairStatement(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function repairTransaction(PDO $pdo, callable $operation): mixed
{
    $pdo->beginTransaction();
    try {
        $result = $operation();
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function repairCheckRole(PDO $pdo, int $id, string $role): void
{
    $viewer = rpWebUser($pdo);
    $expected = $role === 'user' ? 'client' : $role;
    if (!$viewer || $id <= 0 || (int)$viewer['id'] !== $id || $viewer['role'] !== $expected) {
        throw new RepairServiceError('Бұл әрекетке рұқсат жоқ.', 403);
    }
}

function repairCheckClient(PDO $pdo, int $id): void
{
    repairCheckRole($pdo,$id,'client');
}

function repairCheckStaff(PDO $pdo, int $id, string $role): void
{
    if (!in_array($role, ['admin','master'],true)) throw new RepairServiceError('Қызметкер ретінде кіріңіз.',403);
    repairCheckRole($pdo,$id,$role);
}

/** Check the handoff while holding the same request lock as the status update. */
function repairLockStatusChange(PDO $pdo, int $id, string $status, ?int $assignedMaster = null): void
{
    $row = repairStatement($pdo, "SELECT r.master_id, r.payment_required, r.accepted_at, d.delivery_method, d.received_at
        FROM requests r LEFT JOIN repair_service_details d ON d.request_id=r.id
        WHERE r.id=? FOR UPDATE", [$id])->fetch(PDO::FETCH_ASSOC);
    if (!$row || ($assignedMaster !== null && (int)$row['master_id'] !== $assignedMaster)) {
        throw new RepairServiceError('Өзіңізге бекітілген өтінімді таңдаңыз.', 404);
    }
    if ($row['payment_required'] && $row['accepted_at'] === null && $status !== REPAIR_NEW) {
        throw new RepairServiceError('Банк төлемі расталған соң өтінім қабылданады.', 409);
    }
    if ($row['delivery_method'] === 'courier' && $row['received_at'] === null
        && !in_array($status, [REPAIR_NEW, 'Алып келуді күтуде'], true)) {
        throw new RepairServiceError('Құрылғы әлі сервиске қабылданбаған. Курьер жеткізген соң қабылдауды растаңыз.', 409);
    }
}

function repairText(mixed $value, int $min, int $max, string $label): string
{
    $value = is_string($value) ? trim($value) : '';
    if (!preg_match('/\A.{'.$min.','.$max.'}\z/usD',$value)) {
        throw new RepairServiceError("$label ({$min}–{$max} таңба).",422);
    }
    return $value;
}

function repairDay(mixed $value): string
{
    if (!is_string($value) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/',$value,$m)
        || (int)$m[1] < 1000 || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) {
        throw new RepairServiceError('Күнді дұрыс көрсетіңіз.',422);
    }
    return $value;
}

function repairCanonicalStatus(string $raw): string
{
    return [
        'Р–Р°ТЈР°'=>'Жаңа', 'РђР»С‹Рї РєРµР»СѓРґС– РєТЇС‚СѓРґРµ'=>'Алып келуді күтуде',
        'Р”Р°Р№С‹РЅ'=>'Дайын', 'Р–У©РЅРґРµР»СѓРґРµ'=>'Жөнделуде',
        'РћСЂС‹РЅРґР°Р»СѓРґР°'=>'Орындалуда', 'Р”РёР°РіРЅРѕСЃС‚РёРєР° Р¶Р°СЃР°Р»РґС‹'=>'Диагностика жасалды',
        'РљР»РёРµРЅС‚РєРµ Р±РµСЂС–Р»РґС–'=>'Клиентке берілді',
    ][$raw] ?? $raw;
}

// Two deployed schemas use different names. Whitelist identifiers before building SQL.
function repairColumns(PDO $pdo): array
{
    $names = $pdo->query('SHOW COLUMNS FROM requests')->fetchAll(PDO::FETCH_COLUMN);
    $pairs = [];
    foreach ([['device','problem'],['device_type','description']] as [$device,$problem]) {
        if (in_array($device,$names,true) && in_array($problem,$names,true)) $pairs[]=[$device,$problem];
    }
    if (!$pairs) throw new RepairServiceError('Өтінімдер кестесінің бағандары табылмады.',500);
    return [$pairs,in_array('image_path',$names,true)];
}

function repairDeviceSelect(array $pairs, int $index): string
{
    $parts = [];
    foreach ($pairs as $pair) $parts[] = "NULLIF(r.".$pair[$index].",'')";
    return 'COALESCE('.implode(',',$parts).",'')";
}

function repairScope(int $staffId, string $role): array
{
    return $role === 'admin' ? ['1=1',[]] : ['(r.master_id IS NULL OR r.master_id=?)',[$staffId]];
}

function repairRows(PDO $pdo, string $condition, array $params, bool $lock = false): array
{
    [$pairs,$hasImage] = repairColumns($pdo);
    $device = repairDeviceSelect($pairs,0);
    $problem = repairDeviceSelect($pairs,1);
    $image = $hasImage ? 'COALESCE(d.image_path,r.image_path)' : 'd.image_path';
    $sql = "SELECT r.id,r.client_id,r.master_id,r.status,r.created_at,r.bring_date,r.agreed_price,r.payment_required,r.accepted_at,
        COALESCE(p.stage,'unselected') AS payment_stage,p.price_set_at,p.owner_price,
        $device AS device,$problem AS problem,u.full_name AS client_name,
        d.qr_token,d.booking_at,d.symptom,d.started,d.tried,d.delivery_method,d.courier_address,
        d.courier_phone,d.courier_note,d.courier_status,$image AS image_path,d.received_at,
        d.warranty_part,d.warranty_terms,d.warranty_until,d.warranty_issued_at,d.warranty_parent_id,
        (SELECT MAX(ch.request_id) FROM repair_service_details ch WHERE ch.warranty_parent_id=r.id) AS warranty_claim_id,
        (SELECT COUNT(*) FROM repair_service_details ch WHERE ch.warranty_parent_id=r.id) AS warranty_claim_count,
        (SELECT COUNT(*) FROM repair_service_details ch JOIN requests ret ON ret.id=ch.request_id
         WHERE ch.warranty_parent_id=r.id AND COALESCE(ret.status,'') NOT IN ('Дайын','Клиентке берілді',
         'Р”Р°Р№С‹РЅ','РљР»РёРµРЅС‚РєРµ Р±РµСЂС–Р»РґС–','Жойылды','Күші жойылды','Бас тартылды'))
         AS warranty_active_claim_count,CURRENT_DATE AS today
        FROM requests r LEFT JOIN users u ON u.id=r.client_id
        LEFT JOIN repair_payments p ON p.request_id=r.id
        LEFT JOIN repair_service_details d ON d.request_id=r.id
        WHERE $condition ORDER BY r.created_at DESC,r.id DESC";
    $rows = repairStatement($pdo,$sql.($lock?' FOR UPDATE':''),$params)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        foreach (['id','client_id','master_id','warranty_claim_id','warranty_parent_id','warranty_claim_count','warranty_active_claim_count'] as $key) {
            if ($row[$key] !== null) $row[$key] = (int)$row[$key];
        }
        $row['agreed_price'] = (float)$row['agreed_price'];
        $row['payment_required'] = (bool)$row['payment_required'];
        $awaitingPayment = $row['payment_required'] && $row['accepted_at'] === null;
        $row['needs_price'] = $row['agreed_price'] <= 0 || ($row['payment_required'] &&
            ($row['price_set_at'] === null || (float)$row['owner_price'] !== $row['agreed_price']));
        $row['slot_time'] = $row['booking_at'] === null ? null : substr($row['booking_at'],11,5);
        // Older clients may change only requests.bring_date. The unique reservation
        // is authoritative for every desktop display of a booked pickup or drop-off.
        $row['bring_date'] = $row['booking_at'] ?? $row['bring_date'];
        $row['delivery_method'] ??= 'dropoff';
        foreach (['courier_address','courier_phone','courier_note','warranty_terms','warranty_part'] as $key) $row[$key] ??= '';
        $row['questionnaire'] = ['symptom'=>$row['symptom'] ?? '', 'started'=>$row['started'] ?? '', 'tried'=>$row['tried'] ?? ''];
        $row['status'] = repairCanonicalStatus($row['status'] ?? '');
        $row['is_finished'] = in_array($row['status'],['Дайын','Клиентке берілді'],true);
        $row['can_claim'] = $row['is_finished'] && $row['warranty_until'] !== null &&
            $row['warranty_until'] >= $row['today'] && $row['warranty_active_claim_count'] === 0;
        $row['can_edit'] = $row['status'] === REPAIR_NEW && !$row['received_at'] &&
            (!$row['payment_required'] || ($row['price_set_at'] === null && $row['accepted_at'] === null)) &&
            $row['payment_stage'] === 'unselected' &&
            in_array($row['courier_status'],[null,'requested'],true);
        $row['can_update_courier'] = $row['delivery_method'] === 'courier' && !$row['received_at']
            && (!$awaitingPayment || $row['courier_status'] !== 'requested')
            && in_array($row['status'],[REPAIR_NEW,'Алып келуді күтуде'],true)
            && in_array($row['courier_status'],['requested','assigned','picked_up'],true);
        $row['can_receive'] = !$awaitingPayment && !$row['received_at'] && in_array($row['status'],[REPAIR_NEW,'Алып келуді күтуде'],true) &&
            ($row['delivery_method'] !== 'courier' || in_array($row['courier_status'],['picked_up','delivered'],true));
        unset($row['today'],$row['symptom'],$row['started'],$row['tried']);
    }
    return $rows;
}

function repairEnsureDetails(PDO $pdo, int $requestId): void
{
    // Legacy requests can acquire their QR on the owner's first visit; staff GET never changes state.
    repairStatement($pdo,'INSERT INTO repair_service_details(request_id,qr_token) VALUES(?,?)
        ON DUPLICATE KEY UPDATE request_id=repair_service_details.request_id',[$requestId,bin2hex(random_bytes(32))]);
}

function repairClientRows(PDO $pdo, int $clientId, ?int $id): array
{
    repairCheckClient($pdo,$clientId);
    $condition = 'r.client_id=?'; $params = [$clientId];
    if ($id !== null) { $condition .= ' AND r.id=?'; $params[]=$id; }
    $rows = repairRows($pdo,$condition,$params);
    foreach ($rows as &$row) {
        if ($row['qr_token'] !== null) continue;
        // The SELECT constrains insertion to an existing record still owned by this user.
        repairStatement($pdo,"INSERT INTO repair_service_details(request_id,qr_token)
            SELECT id,? FROM requests WHERE id=? AND client_id=?
            ON DUPLICATE KEY UPDATE request_id=repair_service_details.request_id",
            [bin2hex(random_bytes(32)),$row['id'],$clientId]);
        $row['qr_token'] = repairStatement($pdo,'SELECT qr_token FROM repair_service_details WHERE request_id=?',[$row['id']])->fetchColumn() ?: null;
    }
    return $rows;
}

function repairClientRequests(PDO $pdo, int $clientId): array { return repairClientRows($pdo,$clientId,null); }
function repairClientRequest(PDO $pdo, int $clientId, int $id): ?array { return repairClientRows($pdo,$clientId,$id)[0] ?? null; }

function repairSlots(PDO $pdo, string $day, ?int $ownRequestId=null, ?int $clientId=null): array
{
    $day = repairDay($day);
    $sql = 'SELECT d.booking_at FROM repair_service_details d JOIN requests r ON r.id=d.request_id
        WHERE d.booking_at>=? AND d.booking_at<DATE_ADD(?, INTERVAL 1 DAY)';
    $params = [$day,$day]; $old=null;
    if ($ownRequestId !== null && $clientId !== null) {
        repairCheckClient($pdo,$clientId);
        $old = repairStatement($pdo,'SELECT d.booking_at FROM repair_service_details d JOIN requests r ON r.id=d.request_id
            WHERE d.request_id=? AND r.client_id=?',[$ownRequestId,$clientId])->fetchColumn();
        $sql .= ' AND NOT (r.id=? AND r.client_id=?)'; array_push($params,$ownRequestId,$clientId);
    }
    $taken=repairStatement($pdo,$sql,$params)->fetchAll(PDO::FETCH_COLUMN);
    $now=$pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
    return array_values(array_filter(REPAIR_HOURS, static function($hour) use ($day,$taken,$now,$old) {
        $candidate="$day $hour:00";
        return ($candidate >= $now || $candidate === $old) && !in_array($candidate,$taken,true);
    }));
}

function repairBooking(PDO $pdo, array $input, ?string $existing): array
{
    $day=repairDay($input['bring_date'] ?? null);
    $hour=$input['slot_time'] ?? null;
    if (!in_array($hour,REPAIR_HOURS,true)) throw new RepairServiceError('Қолжетімді қабылдау уақытын таңдаңыз.',422);
    $when="$day $hour:00";
    if ($when !== $existing && $when < $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn()) {
        throw new RepairServiceError('Өткен уақытқа жазылу мүмкін емес.',422);
    }
    $method = $input['delivery_method'] ?? 'dropoff';
    if (!in_array($method,['dropoff','courier'],true)) throw new RepairServiceError('Тапсыру тәсілін таңдаңыз.',422);
    $answers = $input['questionnaire'] ?? [];
    if (!is_array($answers)) throw new RepairServiceError('Сауалнама пішімі қате.',422);
    $fields=['booking_at'=>$when, 'delivery_method'=>$method,'courier_address'=>'','courier_phone'=>'','courier_note'=>'',
        'courier_status'=>$method === 'courier'?'requested':null];
    foreach (['symptom','started','tried'] as $k) $fields[$k]=repairText($answers[$k] ?? '',0,200,'Сауалнама жауабын тексеріңіз');
    if ($method==='courier') {
        $fields['courier_address']=repairText($input['courier_address'] ?? null,5,250,'Мекенжайды көрсетіңіз');
        $phone=repairText($input['courier_phone'] ?? null,7,32,'Байланыс нөмірін көрсетіңіз');
        if (!preg_match('/^\+?[\d ()-]+$/D',$phone) || strlen(preg_replace('/\D/','',$phone))<7) {
            throw new RepairServiceError('Байланыс нөмірін тексеріңіз.',422);
        }
        $fields['courier_phone']=$phone;
        $fields['courier_note']=repairText($input['courier_note'] ?? '',0,350,'Курьерге жазбаны қысқартыңыз');
    }
    return $fields;
}

function repairWriteBooking(PDO $pdo, int $id, array $data): void
{
    $set=implode('=?,',array_keys($data)).'=?';
    try {
        repairStatement($pdo,"UPDATE repair_service_details SET $set WHERE request_id=?",[...array_values($data),$id]);
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null)==1062) throw new RepairServiceError('Бұл уақыт бос емес. Басқа уақытты таңдаңыз.',409);
        throw $error;
    }
}

function repairDeviceFields(array $pairs, string $device, string $problem): array
{
    $fields=[];
    foreach ($pairs as [$deviceName,$problemName]) { $fields[$deviceName]=$device; $fields[$problemName]=$problem; }
    return $fields;
}

function repairInsertRequest(PDO $pdo, int $clientId, string $device, string $problem, ?string $date, ?string $image): int
{
    [$pairs,$hasImage]=repairColumns($pdo);
    $fields=repairDeviceFields($pairs,$device,$problem);
    if ($hasImage) $fields['image_path']=$image;
    $fields += ['client_id'=>$clientId,'bring_date'=>$date,'status'=>REPAIR_NEW];
    $names=implode(',',array_keys($fields));
    $marks=implode(',',array_fill(0,count($fields),'?'));
    repairStatement($pdo,"INSERT INTO requests ($names) VALUES ($marks)",array_values($fields));
    $id=(int)$pdo->lastInsertId();
    repairEnsureDetails($pdo,$id);
    return $id;
}

function repairCreate(PDO $pdo, int $clientId, array $fields): int
{
    repairCheckClient($pdo,$clientId);
    $device=repairText($fields['device'] ?? null,2,150,'Құрылғы атауын тексеріңіз');
    $problem=repairText($fields['problem'] ?? null,5,1000,'Ақауды сипаттаңыз');
    $image=$fields['image_path'] ?? null;
    if ($image!==null && (!is_string($image) || !preg_match('~^uploads/device_[a-f0-9]{32}\.(jpeg|png|gif|webp)$~D',$image))) {
        throw new RepairServiceError('Сурет файлының атауы дұрыс емес.',422);
    }
    return repairTransaction($pdo,function() use($pdo,$clientId,$fields,$device,$problem,$image) {
        $booking=repairBooking($pdo,$fields,null);
        $id=repairInsertRequest($pdo,$clientId,$device,$problem,$booking['booking_at'],$image);
        repairWriteBooking($pdo,$id,$booking+['image_path'=>$image]);
        courierBookingChanged($pdo,$id,'dropoff',$booking['delivery_method']);
        return $id;
    });
}

function repairEditable(PDO $pdo, int $clientId, int $id): array
{
    $record=repairRows($pdo,'r.id=? AND r.client_id=?',[$id,$clientId],true)[0] ?? null;
    if (!$record || !$record['can_edit']) throw new RepairServiceError('Бұл өтінімді өзгерту мүмкін емес.',409);
    return $record;
}

function repairUpdate(PDO $pdo, int $clientId, int $id, array $fields): void
{
    repairCheckClient($pdo,$clientId);
    repairTransaction($pdo,function() use($pdo,$clientId,$id,$fields) {
        $row=repairEditable($pdo,$clientId,$id);
        $device=repairText($fields['device'] ?? null,2,150,'Құрылғы атауын тексеріңіз');
        $problem=repairText($fields['problem'] ?? null,5,1000,'Ақауды сипаттаңыз');
        $booking=repairBooking($pdo,$fields,$row['booking_at']);
        repairEnsureDetails($pdo,$id);
        repairWriteBooking($pdo,$id,$booking);
        courierBookingChanged($pdo,$id,$row['delivery_method'],$booking['delivery_method']);
        [$pairs]=repairColumns($pdo);
        $changes=repairDeviceFields($pairs,$device,$problem)+['bring_date'=>$booking['booking_at']];
        $set=implode('=?,',array_keys($changes)).'=?';
        repairStatement($pdo,"UPDATE requests SET $set WHERE id=? AND client_id=?",[...array_values($changes),$id,$clientId]);
    });
}

function repairDelete(PDO $pdo, int $clientId, int $id): void
{
    repairCheckClient($pdo,$clientId);
    repairTransaction($pdo,function() use($pdo,$clientId,$id) {
        repairEditable($pdo,$clientId,$id);
        repairStatement($pdo,'DELETE FROM requests WHERE id=? AND client_id=?',[$id,$clientId]);
    });
}

function repairStaffRequests(PDO $pdo, int $staffId, string $role, ?string $day=null): array
{
    repairCheckStaff($pdo,$staffId,$role);
    [$scope,$params]=repairScope($staffId,$role);
    if ($day!==null) {
        $day=repairDay($day);
        $scope.=' AND d.booking_at>=? AND d.booking_at<DATE_ADD(?, INTERVAL 1 DAY)';
        array_push($params,$day,$day);
    }
    $rows=repairRows($pdo,$scope,$params);
    if ($day!==null) usort($rows,static fn($a,$b)=>strcmp($a['booking_at'],$b['booking_at']));
    return $rows;
}

function repairStaffRequest(PDO $pdo, int $staffId, string $role, int $id): ?array
{
    repairCheckStaff($pdo,$staffId,$role);
    [$scope,$params]=repairScope($staffId,$role);
    return repairRows($pdo,"$scope AND r.id=?",[...$params,$id])[0] ?? null;
}

function repairStaffToken(PDO $pdo,int $staffId,string $role,string $token,bool $lock): ?array
{
    if (!preg_match('/\A[a-f0-9]{64}\z/',$token)) return null;
    [$scope,$params]=repairScope($staffId,$role);
    return repairRows($pdo,"$scope AND d.qr_token=?",[...$params,$token],$lock)[0] ?? null;
}

function repairStaffLookup(PDO $pdo,int $staffId,string $role,string $token): ?array
{
    repairCheckStaff($pdo,$staffId,$role);
    return repairStaffToken($pdo,$staffId,$role,$token,false);
}

function repairStaffReceive(PDO $pdo,int $staffId,string $role,string $token): int
{
    repairCheckStaff($pdo,$staffId,$role);
    return repairTransaction($pdo,function() use($pdo,$staffId,$role,$token) {
        $row=repairStaffToken($pdo,$staffId,$role,$token,true);
        if (!$row) throw new RepairServiceError('Өтінім табылмады.',404);
        if ($row['received_at']!==null) return $row['id'];
        if (!$row['can_receive']) throw new RepairServiceError('Бұл өтінімді қазір қабылдау мүмкін емес.',409);
        repairStatement($pdo,"UPDATE repair_service_details SET received_at=CURRENT_TIMESTAMP,received_by=?,
            courier_status=CASE WHEN delivery_method='courier' THEN 'delivered' ELSE NULL END WHERE request_id=?",[$staffId,$row['id']]);
        repairStatement($pdo,"UPDATE requests SET status='Диагностика', master_id=COALESCE(master_id,?) WHERE id=?",
            [$role==='master'?$staffId:null,$row['id']]);
        if ($row['delivery_method']==='courier') {
            if ($row['courier_status']==='picked_up') courierClose($pdo,$row['id'],$role);
            courierEvent($pdo,$row['id'],'received',$role);
        }
        return $row['id'];
    });
}

function repairStaffCourier(PDO $pdo,int $staffId,string $role,int $id,string $next,string $pickupCode=''): void
{
    repairCheckStaff($pdo,$staffId,$role);
    if ($next==='picked_up') {
        courierStaffPickup($pdo,$staffId,$role,$id,$pickupCode);
        return;
    }
    repairTransaction($pdo,function() use($pdo,$staffId,$role,$id,$next) {
        [$scope,$params]=repairScope($staffId,$role);
        $row=repairRows($pdo,"$scope AND r.id=?",[...$params,$id],true)[0] ?? null;
        if (!$row || $row['delivery_method']!=='courier') throw new RepairServiceError('Курьерлік өтінім табылмады.',404);
        if ($role === 'master' && $next !== 'assigned' && $row['master_id'] !== $staffId) {
            throw new RepairServiceError('Бұл курьерлік өтінімге рұқсат жоқ.',403);
        }
        $chain=['requested'=>'assigned','assigned'=>'picked_up','picked_up'=>'delivered'];
        if ($row['courier_status']===$next && in_array($next,$chain,true)) return;
        if (!$row['can_update_courier'] || ($chain[$row['courier_status']] ?? null)!==$next) {
            throw new RepairServiceError('Бұл өтінімнің курьерлік мәртебесін осылай ауыстыру мүмкін емес.',409);
        }
        repairStatement($pdo,'UPDATE repair_service_details SET courier_status=? WHERE request_id=?',[$next,$id]);
        if ($role==='master') repairStatement($pdo,'UPDATE requests SET master_id=COALESCE(master_id,?) WHERE id=?',[$staffId,$id]);
        if ($next==='assigned') {
            courierEvent($pdo,$id,'assigned',$role);
            courierIssue($pdo,$id,$role,true);
        } elseif ($next==='delivered') {
            courierClose($pdo,$id,$role);
        }
    });
}

function repairStaffWarranty(PDO $pdo,int $staffId,string $role,int $id,string $until,string $terms,string $part): void
{
    repairCheckStaff($pdo,$staffId,$role);
    $until=repairDay($until);
    $terms=repairText($terms,5,2000,'Кепілдік шарттарын жазыңыз');
    $part=repairText($part,1,200,'Бөлшекті немесе жөндеу жұмысын көрсетіңіз');
    repairTransaction($pdo,function() use($pdo,$staffId,$role,$id,$until,$terms,$part) {
        [$scope,$params]=repairScope($staffId,$role);
        $row=repairRows($pdo,"$scope AND r.id=?",[...$params,$id],true)[0] ?? null;
        if (!$row || ($role==='master' && $row['master_id']!==$staffId)) throw new RepairServiceError('Бұл өтінімге рұқсат жоқ.',403);
        if (!$row['is_finished'] || $row['warranty_claim_id']!==null) throw new RepairServiceError('Бұл өтінімге кепілдік рәсімдеу мүмкін емес.',409);
        if ($until<$pdo->query('SELECT CURRENT_DATE')->fetchColumn()) throw new RepairServiceError('Кепілдік мерзімі өткен күн болмауы керек.',422);
        repairEnsureDetails($pdo,$id);
        repairStatement($pdo,'UPDATE repair_service_details SET warranty_part=?,warranty_terms=?,warranty_until=?,
            warranty_issued_at=COALESCE(warranty_issued_at,CURRENT_TIMESTAMP) WHERE request_id=?',[$part,$terms,$until,$id]);
    });
}

function repairClaim(PDO $pdo,int $clientId,int $parentId,string $problem): int
{
    repairCheckClient($pdo,$clientId);
    $problem=repairText($problem,5,1000,'Кепілдік бойынша ақауды сипаттаңыз');
    return repairTransaction($pdo,function() use($pdo,$clientId,$parentId,$problem) {
        // Serialize claims for this parent before reading existing returns, including
        // requests whose status was closed by the ordinary administrator interface.
        repairStatement($pdo,'SELECT id FROM requests WHERE id=? AND client_id=? FOR UPDATE',[$parentId,$clientId]);
        $parent=repairRows($pdo,'r.id=? AND r.client_id=?',[$parentId,$clientId],true)[0] ?? null;
        if (!$parent || !$parent['can_claim']) throw new RepairServiceError('Бұл кепілдік бойынша өтінім тіркеу мүмкін емес.',409);
        $id=repairInsertRequest($pdo,$clientId,$parent['device'],$problem,null,null);
        repairStatement($pdo,'UPDATE requests SET payment_required=0 WHERE id=?',[$id]);
        repairStatement($pdo,'UPDATE repair_service_details SET warranty_parent_id=? WHERE request_id=?',[$parentId,$id]);
        return $id;
    });
}
