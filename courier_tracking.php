<?php
declare(strict_types=1);
require_once __DIR__.'/repair_service.php';

const COURIER_CLEAR_POSITION = 'shared_since=NULL,share_until=NULL,latitude=NULL,longitude=NULL,accuracy_m=NULL,located_at=NULL';

function courierEvent(PDO $pdo, int $id, string $event, string $actor): void
{
    repairStatement($pdo, 'INSERT INTO repair_courier_events(request_id,event_key,actor) VALUES(?,?,?)', [$id,$event,$actor]);
}

function courierEvents(PDO $pdo, int $id): array
{
    return repairStatement($pdo, 'SELECT event_key AS event,event_at AS at,actor
        FROM repair_courier_events WHERE request_id=? ORDER BY id', [$id])->fetchAll(PDO::FETCH_ASSOC);
}

function courierInitialize(PDO $pdo, int $id, bool $pendingCode): void
{
    $code = $pendingCode ? str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT) : null;
    repairStatement($pdo,'INSERT INTO repair_courier_tracking(request_id,pickup_code) VALUES(?,?)
        ON DUPLICATE KEY UPDATE request_id=repair_courier_tracking.request_id',[$id,$code]);
}

// Called inside the request transaction when the customer changes the transport method.
function courierBookingChanged(PDO $pdo, int $id, string $before, string $after): void
{
    if ($before === $after) return;
    if ($after === 'courier') {
        courierInitialize($pdo,$id,true);
        courierEvent($pdo,$id,'requested','client');
    } else {
        repairStatement($pdo,'DELETE FROM repair_courier_tracking WHERE request_id=?',[$id]);
        courierEvent($pdo,$id,'cancelled','client');
    }
}

function courierRow(PDO $pdo,string $filter,array $params,bool $lock=false): ?array
{
    [$pairs]=repairColumns($pdo);
    $device=repairDeviceSelect($pairs,0);
    $sql="SELECT r.id AS request_id,r.master_id,r.client_id,r.status,$device AS device,d.booking_at,
        d.delivery_method,d.courier_status,d.courier_address AS address,d.courier_phone AS phone,d.courier_note AS note,
        t.invite_token,t.invite_until,t.pickup_code,t.pickup_failures,t.pickup_locked_until,t.shared_since,t.share_until,
        t.latitude,t.longitude,t.accuracy_m,t.located_at,CURRENT_TIMESTAMP AS server_time,
        TIMESTAMPDIFF(SECOND,t.located_at,CURRENT_TIMESTAMP) AS age_seconds
        FROM requests r JOIN repair_service_details d ON d.request_id=r.id
        LEFT JOIN repair_courier_tracking t ON t.request_id=r.id WHERE d.delivery_method='courier' AND $filter";
    $row = repairStatement($pdo,$sql.($lock?' FOR UPDATE':''),$params)->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    // On first access after an interrupted sharing session, discard its stale fix.
    // The WHERE predicate avoids erasing a newer, concurrently renewed session.
    if ($row['shared_since']!==null && ($row['share_until'] <= $row['server_time'] || $row['invite_until'] <= $row['server_time'])) {
        repairStatement($pdo,'UPDATE repair_courier_tracking SET '.COURIER_CLEAR_POSITION.'
            WHERE request_id=? AND (share_until<=CURRENT_TIMESTAMP OR invite_until<=CURRENT_TIMESTAMP)',[$row['request_id']]);
    }
    return $row;
}

function courierActive(array $row): bool
{
    return in_array($row['courier_status'],['assigned','picked_up'],true)
        && in_array(repairCanonicalStatus((string)$row['status']),[REPAIR_NEW,'Алып келуді күтуде'],true);
}

function courierValidInvite(array $row): bool
{
    return courierActive($row) && $row['invite_token'] !== null && $row['invite_until'] > $row['server_time'];
}

function courierTrackingState(PDO $pdo,array $row): array
{
    $sharing = courierValidInvite($row) && $row['shared_since'] !== null && $row['share_until'] > $row['server_time'];
    $location = null;
    if ($sharing && $row['located_at'] !== null && $row['latitude'] !== null && $row['longitude'] !== null) {
        $location = ['lat'=>(float)$row['latitude'],'lon'=>(float)$row['longitude'],'accuracy'=>(float)$row['accuracy_m'],
            'updated_at'=>$row['located_at'],'age_seconds'=>max(0,(int)$row['age_seconds'])];
    }
    return ['request_id'=>(int)$row['request_id'],'courier_status'=>$row['courier_status'],
        'tracking_available'=>courierValidInvite($row),'sharing'=>$sharing,'location'=>$location,
        'events'=>courierEvents($pdo,(int)$row['request_id'])];
}

function courierClientState(PDO $pdo,int $clientId,int $requestId): array
{
    repairCheckClient($pdo,$clientId);
    $row=courierRow($pdo,'r.id=? AND r.client_id=?',[$requestId,$clientId]);
    if (!$row) throw new RepairServiceError('Курьерлік өтінім табылмады.',404);
    $mayCollect = in_array($row['courier_status'],['requested','assigned'],true)
        && in_array(repairCanonicalStatus((string)$row['status']),[REPAIR_NEW,'Алып келуді күтуде'],true);
    if ($mayCollect && $row['pickup_code'] === null) {
        // Existing courier requests predate this feature. Provision their first code
        // only while locked and still waiting, never after a concurrent collection.
        $row=repairTransaction($pdo,function() use($pdo,$requestId,$clientId) {
            $current=courierRow($pdo,'r.id=? AND r.client_id=?',[$requestId,$clientId],true);
            if (!$current) throw new RepairServiceError('Курьерлік өтінім табылмады.',404);
            if (in_array($current['courier_status'],['requested','assigned'],true)) courierInitialize($pdo,$requestId,true);
            return courierRow($pdo,'r.id=? AND r.client_id=?',[$requestId,$clientId],true);
        });
    }
    return courierTrackingState($pdo,$row)+['pickup_code'=>$mayCollect ? $row['pickup_code'] : null];
}

function courierStaffRow(PDO $pdo,int $staffId,string $role,int $id,bool $lock=false): array
{
    repairCheckStaff($pdo,$staffId,$role);
    $row=courierRow($pdo, $role==='admin'?'r.id=?':'r.id=? AND r.master_id=?', $role==='admin'?[$id]:[$id,$staffId],$lock);
    if (!$row) throw new RepairServiceError('Бұл курьерлік өтінімге рұқсат жоқ.',403);
    return $row;
}

function courierStaffState(PDO $pdo,int $staffId,string $role,int $requestId): array
{
    $row=courierStaffRow($pdo,$staffId,$role,$requestId);
    return courierTrackingState($pdo,$row)+['can_manage'=>true,'can_issue'=>courierActive($row),
        'invite_token'=>courierValidInvite($row)?$row['invite_token']:null,'invite_until'=>$row['invite_until']];
}

function courierIssue(PDO $pdo,int $id,string $actor,bool $beforePickup): string
{
    courierInitialize($pdo,$id,$beforePickup);
    $token=bin2hex(random_bytes(32));
    repairStatement($pdo,'UPDATE repair_courier_tracking SET invite_token=?,invite_until=CURRENT_TIMESTAMP+INTERVAL 72 HOUR,'
        .COURIER_CLEAR_POSITION.' WHERE request_id=?',[$token,$id]);
    courierEvent($pdo,$id,'invite_issued',$actor);
    return $token;
}

function courierStaffInvite(PDO $pdo,int $staffId,string $role,int $requestId): string
{
    return repairTransaction($pdo,function() use($pdo,$staffId,$role,$requestId) {
        $row=courierStaffRow($pdo,$staffId,$role,$requestId,true);
        if (!courierActive($row)) throw new RepairServiceError('Қазіргі күйде курьер сілтемесі берілмейді.',409);
        return courierIssue($pdo,$requestId,$role,$row['courier_status']==='assigned');
    });
}

function courierStaffRevoke(PDO $pdo,int $staffId,string $role,int $requestId): void
{
    repairTransaction($pdo,function() use($pdo,$staffId,$role,$requestId) {
        $row=courierStaffRow($pdo,$staffId,$role,$requestId,true);
        if ($row['invite_token']===null) return;
        repairStatement($pdo,'UPDATE repair_courier_tracking SET invite_token=NULL,invite_until=NULL,'.COURIER_CLEAR_POSITION
            .' WHERE request_id=?',[$requestId]);
        courierEvent($pdo,$requestId,'invite_revoked',$role);
    });
}

function courierPortalRow(PDO $pdo,string $token,bool $lock): ?array
{
    if (!preg_match('/\A[a-f0-9]{64}\z/D',$token)) return null;
    $row=courierRow($pdo,'t.invite_token=?',[$token],$lock);
    return $row && courierValidInvite($row) ? $row : null;
}

function courierPortalState(PDO $pdo,string $token): ?array
{
    $row=courierPortalRow($pdo,$token,false);
    if (!$row) return null;
    $state=courierTrackingState($pdo,$row);
    return ['request_id'=>(int)$row['request_id'],'device'=>$row['device'],'booking_at'=>$row['booking_at'],
        'address'=>$row['address'],'phone'=>$row['phone'],'note'=>$row['note'],'courier_status'=>$row['courier_status'],
        'sharing'=>$state['sharing'],'events'=>$state['events']];
}

// Bind an admitted browser to this issuance, so closing the job can erase its live token.
function courierPortalGrant(PDO $pdo, string $token): ?array
{
    return repairTransaction($pdo, function () use ($pdo, $token) {
        $row = courierPortalRow($pdo, $token, true);
        if (!$row) return null;
        $id = (int)$row['request_id'];
        $generation = repairStatement($pdo, "SELECT COALESCE(MAX(id),0) FROM repair_courier_events
            WHERE request_id=? AND event_key IN ('invite_issued','invite_revoked','cancelled')", [$id])->fetchColumn();
        return ['request_id'=>$id, 'generation'=>(int)$generation, 'until'=>$row['invite_until']];
    });
}

// The grant is server-side session state. Never accept its fields from a browser request.
function courierCompletedReceipt(PDO $pdo, array $grant): ?array
{
    $row = repairStatement($pdo, "SELECT d.request_id,
            MAX(CASE WHEN e.event_key='picked_up' THEN e.event_at END) AS picked_up_at,
            MAX(CASE WHEN e.event_key='delivered' THEN e.event_at END) AS delivered_at
        FROM repair_service_details d JOIN repair_courier_events e ON e.request_id=d.request_id
        WHERE d.request_id=? AND d.delivery_method='courier' AND d.courier_status='delivered'
            AND CURRENT_TIMESTAMP < ?
        GROUP BY d.request_id
        HAVING COALESCE(MAX(CASE WHEN e.event_key IN ('invite_issued','invite_revoked','cancelled') THEN e.id END),0)=?
            AND delivered_at IS NOT NULL",
        [$grant['request_id'], $grant['until'], $grant['generation']])->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function courierRequirePortal(PDO $pdo,string $token): array
{
    $row=courierPortalRow($pdo,$token,true);
    if (!$row) throw new RepairServiceError('Курьер сілтемесі қолжетімсіз.',404);
    return $row;
}

function courierPortalShare(PDO $pdo,string $token,bool $on): void
{
    repairTransaction($pdo,function() use($pdo,$token,$on) {
        $row=courierRequirePortal($pdo,$token);
        $current=$row['shared_since']!==null && $row['share_until']>$row['server_time'];
        if ($on && $current) return;
        if (!$on && $row['shared_since']===null) return;
        // Sharing lapses without recent updates even if the browser closes abruptly.
        $set=$on ? 'shared_since=CURRENT_TIMESTAMP,share_until=CURRENT_TIMESTAMP+INTERVAL 10 MINUTE,
            latitude=NULL,longitude=NULL,accuracy_m=NULL,located_at=NULL' : COURIER_CLEAR_POSITION;
        repairStatement($pdo,"UPDATE repair_courier_tracking SET $set WHERE request_id=?",[$row['request_id']]);
        courierEvent($pdo,(int)$row['request_id'],$on?'sharing_started':'sharing_stopped','courier');
    });
}

function courierPortalLocation(PDO $pdo,string $token,float $lat,float $lon,float $accuracy): void
{
    if (!is_finite($lat) || !is_finite($lon) || !is_finite($accuracy) || abs($lat)>90 || abs($lon)>180 || $accuracy<0 || $accuracy>10000) {
        throw new RepairServiceError('Геолокация деректері дұрыс емес.',422);
    }
    repairTransaction($pdo,function() use($pdo,$token,$lat,$lon,$accuracy) {
        $row=courierRequirePortal($pdo,$token);
        if ($row['shared_since']===null || $row['share_until']<=$row['server_time']) {
            throw new RepairServiceError('Алдымен орналасқан жерді бөлісуді қосыңыз.',409);
        }
        repairStatement($pdo,'UPDATE repair_courier_tracking SET latitude=?,longitude=?,accuracy_m=?,located_at=CURRENT_TIMESTAMP,
            share_until=CURRENT_TIMESTAMP+INTERVAL 10 MINUTE WHERE request_id=?',[$lat,$lon,$accuracy,$row['request_id']]);
    });
}

// Return invalid-code failures after commit so concurrent attempts cannot bypass the counter.
function courierConfirmCode(PDO $pdo,array $row,string $code,string $actor): ?RepairServiceError
{
    if (!courierActive($row) || $row['courier_status']!=='assigned' || $row['pickup_code']===null) {
        throw new RepairServiceError('Құрылғыны осы күйде алып кетуге болмайды.',409);
    }
    if ($row['pickup_locked_until']!==null && $row['pickup_locked_until']>$row['server_time']) {
        return new RepairServiceError('Әрекет саны шектелді. 15 минуттан кейін қайталаңыз.',429);
    }
    if (!preg_match('/\A[0-9]{6}\z/D',$code) || !hash_equals($row['pickup_code'],$code)) {
        $attempts=$row['pickup_locked_until']!==null?1:(int)$row['pickup_failures']+1;
        repairStatement($pdo,'UPDATE repair_courier_tracking SET pickup_failures=?,
            pickup_locked_until=IF(? >= 5,CURRENT_TIMESTAMP+INTERVAL 15 MINUTE,NULL) WHERE request_id=?',[$attempts,$attempts,$row['request_id']]);
        return new RepairServiceError($attempts>=5?'Әрекет саны шектелді. 15 минуттан кейін қайталаңыз.':'Тапсыру коды сәйкес келмейді.',
            $attempts>=5?429:422);
    }
    repairStatement($pdo,"UPDATE repair_service_details SET courier_status='picked_up' WHERE request_id=?",[$row['request_id']]);
    repairStatement($pdo,'UPDATE repair_courier_tracking SET pickup_code=NULL,pickup_failures=0,pickup_locked_until=NULL WHERE request_id=?',[$row['request_id']]);
    courierEvent($pdo,(int)$row['request_id'],'picked_up',$actor);
    return null;
}

function courierPortalPickup(PDO $pdo,string $token,string $code): void
{
    $error=repairTransaction($pdo,fn()=>courierConfirmCode($pdo,courierRequirePortal($pdo,$token),$code,'courier'));
    if ($error!==null) throw $error;
}

function courierStaffPickup(PDO $pdo,int $staffId,string $role,int $id,string $code): void
{
    $error=repairTransaction($pdo,fn()=>courierConfirmCode($pdo,courierStaffRow($pdo,$staffId,$role,$id,true),$code,$role));
    if ($error!==null) throw $error;
}

function courierClose(PDO $pdo,int $id,string $actor): void
{
    repairStatement($pdo,'UPDATE repair_courier_tracking SET invite_token=NULL,invite_until=NULL,pickup_code=NULL,'
        .COURIER_CLEAR_POSITION.' WHERE request_id=?',[$id]);
    courierEvent($pdo,$id,'delivered',$actor);
}

function courierPortalDeliver(PDO $pdo,string $token): void
{
    repairTransaction($pdo,function() use($pdo,$token) {
        $row=courierRequirePortal($pdo,$token);
        if ($row['courier_status']!=='picked_up') throw new RepairServiceError('Алдымен құрылғыны код арқылы қабылдаңыз.',409);
        repairStatement($pdo,"UPDATE repair_service_details SET courier_status='delivered' WHERE request_id=?",[$row['request_id']]);
        courierClose($pdo,(int)$row['request_id'],'courier');
    });
}
