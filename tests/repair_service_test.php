<?php
declare(strict_types=1);
ob_start();
require dirname(__DIR__).'/payment_service.php';

set_error_handler(static function (int $level, string $message, string $file, int $line): void {
    throw new ErrorException($message, 0, $level, $file, $line);
}, E_WARNING | E_NOTICE);

// This integration test accepts only a randomly named test schema prepared by its runner.
$pdo = new PDO(getenv('REPAIR_TEST_DSN'), 'root', getenv('REPAIR_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
]);
$database=$pdo->query('SELECT DATABASE()')->fetchColumn();
if (!preg_match('/^repairpro_service_test_[a-f0-9]{12}$/D',$database)) throw new RuntimeException('Not a test schema');
function expect(bool $yes,string $case): void {
    if (!$yes) throw new RuntimeException("Failed: $case");
    echo "PASS $case\n";
}
function rejected(callable $operation,int $code): bool {
    try { $operation(); } catch(RepairServiceError $e) { return $code===$e->getCode(); }
    return false;
}
function loginAs(int $id,string $role): void {
    global $pdo;
    $email = repairStatement($pdo,'SELECT email FROM users WHERE id=?',[$id])->fetchColumn();
    $viewer = rpPasswordLogin($pdo, (string)$email, 'TestOnly-Local-Services');
    if (!$viewer || $viewer['id'] !== $id || $viewer['role'] !== $role) throw new RuntimeException('Fixture login failed');
}
$day=$pdo->query('SELECT CURRENT_DATE + INTERVAL 3 DAY')->fetchColumn();
$last=$pdo->query('SELECT CURRENT_DATE + INTERVAL 30 DAY')->fetchColumn();
$f=['device'=>'Test Laptop','problem'=>'Power fails.','bring_date'=>$day,'slot_time'=>'10:00',
    'questionnaire'=>['symptom'=>'Black screen','started'=>'Today','tried'=>'New charger'],
    'delivery_method'=>'courier','courier_address'=>'Test street 123','courier_phone'=>'+7 777 111 0000','courier_note'=>'Door 2'];

if (($argv[1] ?? '')==='race') {
    $id=(int)$argv[2]; loginAs($id,'client');
    $f['slot_time']='17:00'; $f['delivery_method']='dropoff';
    try { echo 'winner:'.repairCreate($pdo,$id,$f); }
    catch(RepairServiceError $e) { if($e->getCode()!==409) throw $e; echo 'conflict'; }
    exit;
}
if (($argv[1] ?? '')==='claim-race') {
    loginAs(1,'client');
    $parent=(int)$pdo->query('SELECT request_id FROM repair_service_details WHERE warranty_until IS NOT NULL ORDER BY request_id LIMIT 1')->fetchColumn();
    try { echo 'winner:'.repairClaim($pdo,1,$parent,'Repeated repair under warranty'); }
    catch(RepairServiceError $e) { if($e->getCode()!==409) throw $e; echo 'conflict'; }
    exit;
}
if (($argv[1] ?? '')==='race-check') {
    expect((int)$pdo->query("SELECT COUNT(*) FROM repair_service_details WHERE TIME(booking_at)='17:00:00'")->fetchColumn()===1,
        'concurrent contenders reserve exactly one slot');
    expect((int)$pdo->query('SELECT COUNT(*) FROM requests WHERE id NOT IN (SELECT request_id FROM repair_service_details)')->fetchColumn()===0,
        'no partial request remains after concurrent conflict');
    exit;
}
if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()!==0) throw new RuntimeException('Test schema must be empty');
repairStatement($pdo,"INSERT INTO users(id,full_name,phone,role,email,password) VALUES
    (1,'Sample one','','client','one@example.invalid','x'),(2,'Sample two','','client','two@example.invalid','x'),
    (3,'Master one','','master','three@example.invalid','x'),(4,'Master two','','master','four@example.invalid','x'),
    (42,'Test owner','','admin','owner@example.invalid','x')");
repairStatement($pdo,'UPDATE users SET password=?',[password_hash('TestOnly-Local-Services',PASSWORD_DEFAULT)]);
foreach ([3=>'master',4=>'master',42=>'admin'] as $uid=>$granted) {
    repairStatement($pdo,'INSERT INTO repair_staff_access(user_id,role,grant_key) VALUES(?,?,?)',[$uid,$granted,bin2hex(random_bytes(32))]);
}
loginAs(1,'client');
expect(repairSlots($pdo,$day)===REPAIR_HOURS,'time choices for new day');
expect(rejected(fn()=>repairCreate($pdo,2,$f),403),'other client ID denied');
expect(rejected(fn()=>repairCreate($pdo,1,array_replace($f,['bring_date'=>'2001-01-01'])),422),'past slot rejected');
expect(rejected(fn()=>repairCreate($pdo,1,array_replace($f,['slot_time'=>'10:35'])),422),'unsupported slot rejected');
expect(rejected(fn()=>repairCreate($pdo,1,array_replace($f,['courier_phone'=>'abcdefghi'])),422),'courier phone validation');
expect(rejected(fn()=>repairCreate($pdo,1,array_replace($f,['courier_address'=>''])),422),'courier address required');
expect(rejected(fn()=>repairCreate($pdo,1,array_replace($f,['questionnaire'=>['symptom'=>str_repeat('x',201)]])),422),'questionnaire bounds');
$photo='uploads/device_'.str_repeat('a',32).'.png';
$id=repairCreate($pdo,1,$f+['image_path'=>$photo]);
$r=repairClientRequest($pdo,1,$id);
expect($r['questionnaire']===$f['questionnaire'] && $r['courier_status']==='requested' && $r['courier_note']==='Door 2' && $r['image_path']===$photo,
    'questionnaire, courier delivery and photo persisted');
expect($r['slot_time']==='10:00' && substr($r['bring_date'],0,16)==="$day 10:00",'real appointment stored in site requests');
repairStatement($pdo,"UPDATE requests SET bring_date='2020-01-01' WHERE id=?",[$id]);
expect(repairClientRequest($pdo,1,$id)['bring_date']==="$day 10:00:00",'desktop shows the reserved datetime even after a legacy date-only edit');
expect(strlen($r['qr_token'])===64 && ctype_xdigit($r['qr_token']),'opaque per-order QR');
expect(!in_array('10:00',repairSlots($pdo,$day),true) && in_array('10:00',repairSlots($pdo,$day,$id,1),true),'booked time hidden from others, selectable for own edit');
loginAs(2,'client');
expect(repairClientRequest($pdo,2,$id)===null,'no details or QR for foreign client');
expect(rejected(fn()=>repairUpdate($pdo,2,$id,$f),409) && rejected(fn()=>repairDelete($pdo,2,$id),409),'foreign edit and deletion denied');
expect(rejected(fn()=>repairStaffLookup($pdo,2,'admin',$r['qr_token']),403),'client cannot access staff QR');
expect(rejected(fn()=>repairCreate($pdo,2,$f),409),'competing booking refused');
expect((int)$pdo->query('SELECT COUNT(*) FROM requests')->fetchColumn()===1,'failed booking rolled back completely');
$second=repairCreate($pdo,2,array_replace($f,['slot_time'=>'11:00','delivery_method'=>'dropoff']));
expect(rejected(fn()=>repairUpdate($pdo,2,$second,$f),409),'rescheduling conflict refused');
expect(repairClientRequest($pdo,2,$second)['slot_time']==='11:00','rescheduling conflict preserves original time');
repairUpdate($pdo,2,$second,array_replace($f,['slot_time'=>'12:00','delivery_method'=>'dropoff']));
$secondRow=repairClientRequest($pdo,2,$second);
expect(in_array('11:00',repairSlots($pdo,$day),true) && !in_array('12:00',repairSlots($pdo,$day),true),'reschedule releases old time');
expect($secondRow['courier_address']==='' && $secondRow['courier_status']===null && $secondRow['qr_token']!==$r['qr_token'],'dropoff clears courier information, tokens differ');
repairDelete($pdo,2,$second);
expect(in_array('12:00',repairSlots($pdo,$day),true),'deletion releases time');
loginAs(3,'master');
expect(repairStaffLookup($pdo,3,'master',str_repeat('a',64))===null,'unknown QR unavailable');
expect(!repairStaffLookup($pdo,3,'master',$r['qr_token'])['received_at'],'QR lookup does not mark received');
expect(rejected(fn()=>repairStaffReceive($pdo,3,'master',$r['qr_token']),409),'courier receipt requires pickup');
expect(rejected(fn()=>repairStaffCourier($pdo,3,'master',$id,'delivered'),403),'unassigned master may only claim the open courier booking');
loginAs(42,'admin');
expect(rejected(fn()=>repairStaffCourier($pdo,42,'admin',$id,'delivered'),409),'courier cannot skip pickup');
expect(rejected(fn()=>repairStaffCourier($pdo,42,'admin',$id,'assigned'),409),'new courier dispatch requires bank confirmation');
$pay = static function(string $action,array $data) use ($pdo,$id): void {
    $model=payState($pdo,$id);
    payApply($pdo,$id,$data+['action'=>$action,'csrf'=>payCsrf(),'version'=>$model['version'],'quote'=>$model['quote']]);
};
$pay('set_price',['price'=>'12000.00']);
$pay('attach',['bank'=>'kaspi','url'=>'https://pay.kaspi.kz/pay/fixture-shop']);
loginAs(1,'client');
$pay('choose',['bank'=>'kaspi']);
$pay('submit',['receipt_ref'=>'FIXTURE-RECEIPT']);
loginAs(42,'admin');
$pay('confirm',['bank_ref'=>'FIXTURE-BANK-001']);
expect(payState($pdo,$id)['accepted_at']!==null,'verified repair application can proceed to courier collection');
loginAs(3,'master');
repairStatement($pdo,"UPDATE requests SET status='Жойылды' WHERE id=?",[$id]);
expect(rejected(fn()=>repairStaffCourier($pdo,3,'master',$id,'assigned'),409),'cancelled request cannot dispatch a courier');
repairStatement($pdo,"UPDATE requests SET status='Жаңа' WHERE id=?",[$id]);
repairStaffCourier($pdo,3,'master',$id,'assigned');
loginAs(4,'master');
expect(repairStaffLookup($pdo,4,'master',$r['qr_token'])===null,'different master cannot view assigned ticket');
expect(rejected(fn()=>repairStaffCourier($pdo,4,'master',$id,'picked_up'),403),'different master cannot change delivery');
expect(rejected(fn()=>courierStaffState($pdo,4,'master',$id),403),'other master cannot see the private tracking invitation');
loginAs(1,'client');
expect(rejected(fn()=>repairDelete($pdo,1,$id),409),'client cannot cancel active courier assignment');
$ownerState=courierClientState($pdo,1,$id);
$handoff=$ownerState['pickup_code'];
expect(strlen($handoff)===6 && ctype_digit($handoff) && !array_key_exists('invite_token',$ownerState),'client gets only their own pickup code');
loginAs(2,'client');
expect(rejected(fn()=>courierClientState($pdo,2,$id),404),'courier location access is client-scoped');
loginAs(3,'master');
$staff=courierStaffState($pdo,3,'master',$id); $token=$staff['invite_token'];
expect(strlen($token)===64 && !array_key_exists('pickup_code',$staff),'assigned staff sees invite but never the pickup code');
expect(courierPortalState($pdo,'no-token')===null && courierPortalState($pdo,$token)['request_id']===$id,'only the order-specific invitation opens the portal');
expect(!array_key_exists('pickup_code',courierPortalState($pdo,$token)) && !array_key_exists('qr_token',courierPortalState($pdo,$token)),'portal only exposes scoped collection data');
expect(rejected(fn()=>courierPortalLocation($pdo,$token,43.1,76.9,5),409),'no GPS before explicit consent');
courierPortalShare($pdo,$token,true);
expect(rejected(fn()=>courierPortalLocation($pdo,$token,91,76.9,5),422),'invalid latitude rejected');
expect(rejected(fn()=>courierPortalLocation($pdo,$token,43,76,-2),422),'invalid accuracy rejected');
courierPortalLocation($pdo,$token,43.1,76.9,5);
courierPortalLocation($pdo,$token,43.2,77.0,7.5);
$map=courierStaffState($pdo,3,'master',$id);
expect($map['sharing'] && $map['location']['lat']===43.2 && $map['location']['accuracy']===7.5 && $map['location']['age_seconds']>=0,'only latest live coordinates and accuracy are visible');
expect(!str_contains(json_encode($map['events']),'43.2'),'timeline contains no GPS history');
courierPortalShare($pdo,$token,false);
expect(courierStaffState($pdo,3,'master',$id)['location']===null && $pdo->query("SELECT latitude IS NULL FROM repair_courier_tracking WHERE request_id=$id")->fetchColumn()==1,'stopping sharing erases stored coordinates');
courierPortalShare($pdo,$token,true);
courierPortalLocation($pdo,$token,41,71,8);
$pdo->exec("UPDATE repair_courier_tracking SET share_until=CURRENT_TIMESTAMP-INTERVAL 1 SECOND WHERE request_id=$id");
expect(!courierStaffState($pdo,3,'master',$id)['sharing'] && $pdo->query("SELECT latitude IS NULL FROM repair_courier_tracking WHERE request_id=$id")->fetchColumn()==1,'expired heartbeat removes stale coordinates on next access');
courierPortalShare($pdo,$token,true);
courierPortalLocation($pdo,$token,41,71,8);
$newToken=courierStaffInvite($pdo,3,'master',$id);
expect($newToken!==$token && courierPortalState($pdo,$token)===null && !courierPortalState($pdo,$newToken)['sharing'],'rotating invalidates prior invitation and ends sharing');
courierStaffRevoke($pdo,3,'master',$id);
expect(courierPortalState($pdo,$newToken)===null,'revocation closes old link immediately');
$token=courierStaffInvite($pdo,3,'master',$id);
$pdo->exec("UPDATE repair_courier_tracking SET invite_until=CURRENT_TIMESTAMP-INTERVAL 1 SECOND WHERE request_id=$id");
expect(courierPortalState($pdo,$token)===null && rejected(fn()=>courierPortalShare($pdo,$token,true),404),'expired invitation cannot access or start GPS');
$token=courierStaffInvite($pdo,3,'master',$id);
expect(rejected(fn()=>courierPortalDeliver($pdo,$token),409),'delivery cannot bypass code-confirmed pickup');
$wrong=$handoff==='000000'?'000001':'000000';
for($i=0;$i<4;$i++) expect(rejected(fn()=>courierPortalPickup($pdo,$token,$wrong),422),'incorrect pickup code is counted');
expect(rejected(fn()=>repairStaffCourier($pdo,3,'master',$id,'picked_up',$wrong),429),'staff cannot bypass the shared pickup retry limit');
expect(rejected(fn()=>courierPortalPickup($pdo,$token,$handoff),429),'cooldown holds even for the correct code');
$pdo->exec("UPDATE repair_courier_tracking SET pickup_locked_until=CURRENT_TIMESTAMP-INTERVAL 1 SECOND WHERE request_id=$id");
courierPortalPickup($pdo,$token,$handoff);
expect(rejected(fn()=>courierPortalPickup($pdo,$token,$handoff),409),'handoff code is single-use');
$pdo->exec("UPDATE requests SET master_id=NULL WHERE id=$id");
loginAs(4,'master');
expect(rejected(fn()=>repairStaffCourier($pdo,4,'master',$id,'delivered'),403),'unassigned master cannot complete an admin-managed delivery');
$pdo->exec("UPDATE requests SET master_id=3 WHERE id=$id");
loginAs(3,'master');
courierPortalShare($pdo,$token,true); courierPortalLocation($pdo,$token,43,70,6);
courierPortalDeliver($pdo,$token);
expect(courierPortalState($pdo,$token)===null && courierStaffState($pdo,3,'master',$id)['location']===null,'completed delivery closes link and removes GPS');
expect(in_array('picked_up',array_column(courierStaffState($pdo,3,'master',$id)['events'],'event'),true),'pickup milestone recorded with timestamp');
expect(repairStaffReceive($pdo,3,'master',$r['qr_token'])===$id,'staff QR receives actual device');
$received=repairStaffLookup($pdo,3,'master',$r['qr_token']);
expect($received['status']==='Диагностика' && $received['courier_status']==='delivered' && $received['received_at']!==null,'receipt timestamp and status on same repair');
expect(repairStaffReceive($pdo,3,'master',$r['qr_token'])===$id && repairStaffLookup($pdo,3,'master',$r['qr_token'])['received_at']===$received['received_at'],
    'duplicate receive idempotent');
expect(rejected(fn()=>repairStaffWarranty($pdo,3,'master',$id,$last,'Replace once','Board'),409),'warranty denied before finish');
repairStatement($pdo,"UPDATE requests SET status='Дайын' WHERE id=?",[$id]);
expect(rejected(fn()=>repairStaffWarranty($pdo,3,'master',$id,'2001-01-01','Replace once','Board'),422),'expired issue date denied');
expect(rejected(fn()=>repairStaffWarranty($pdo,3,'master',$id,$last,'','Board'),422),'explicit terms required');
loginAs(4,'master');
expect(rejected(fn()=>repairStaffWarranty($pdo,4,'master',$id,$last,'Replace once','Board'),403),'unrelated master denied warranty');
loginAs(3,'master');
repairStaffWarranty($pdo,3,'master',$id,$last,'Replace once','Board');
loginAs(2,'client');
expect(rejected(fn()=>repairClaim($pdo,2,$id,'Fault returned'),409),'warranty ownership checked');
loginAs(1,'client');
$r=repairClientRequest($pdo,1,$id);
expect($r['can_claim'] && $r['warranty_terms']==='Replace once' && $r['warranty_part']==='Board' && $r['warranty_until']===$last,'client sees explicit warranty details');
repairStatement($pdo,'UPDATE repair_service_details SET warranty_until=CURRENT_DATE - INTERVAL 1 DAY WHERE request_id=?',[$id]);
expect(rejected(fn()=>repairClaim($pdo,1,$id,'Fault returned'),409),'expired warranty claim denied');
repairStatement($pdo,'UPDATE repair_service_details SET warranty_until=CURRENT_DATE WHERE request_id=?',[$id]);
$claim=repairClaim($pdo,1,$id,'Fault returned');
expect(repairClientRequest($pdo,1,$id)['warranty_claim_id']===$claim && repairClientRequest($pdo,1,$claim)['warranty_parent_id']===$id,
    'inclusive final date creates linked warranty return');
expect(rejected(fn()=>repairClaim($pdo,1,$id,'Fault returned'),409),'duplicate warranty claim rejected');
repairStatement($pdo,"UPDATE requests SET status='Клиентке берілді' WHERE id=?",[$claim]);
expect(repairClientRequest($pdo,1,$id)['can_claim'],'warranty reopens after the previous return is complete');
$again=repairClaim($pdo,1,$id,'Different fault recurred');
$history=repairClientRequest($pdo,1,$id);
expect($history['warranty_claim_count']===2 && $history['warranty_active_claim_count']===1 && $history['warranty_claim_id']===$again,
    'warranty history includes both returns and links to the latest');
repairStatement($pdo,"UPDATE requests SET status='Дайын' WHERE id=?",[$again]);
loginAs(42,'admin');
expect(count(repairStaffRequests($pdo,42,'admin',$day))===1,'provisioned owner sees dated schedule');
expect(repairStaffRequests($pdo,42,'admin','2040-01-01')===[],'schedule filters other dates');
loginAs(1,'client');
$pdo->exec("INSERT INTO requests(client_id,device,problem,status) VALUES(1,'Legacy device','fault','Р”Р°Р№С‹РЅ')");
$legacy=(int)$pdo->lastInsertId();
loginAs(42,'admin');
expect(repairStaffRequest($pdo,42,'admin',$legacy)['qr_token']===null,'staff read-only GET has no side effects on old order');
loginAs(1,'client');
$old=repairClientRequest($pdo,1,$legacy);
expect($old['slot_time']===null && strlen($old['qr_token'])===64 && $old['is_finished'],'legacy request stays unbooked and gets stable QR');
expect(repairClientRequest($pdo,1,$legacy)['qr_token']===$old['qr_token'],'legacy QR stable across visits');
$pdo->exec('ALTER TABLE requests CHANGE device device_type VARCHAR(150) NOT NULL, CHANGE problem description TEXT NOT NULL');
$alt=repairCreate($pdo,1,array_replace($f,['slot_time'=>'13:00']));
expect(repairClientRequest($pdo,1,$alt)['device']==='Test Laptop','alternative original columns supported');
$pdo->exec("ALTER TABLE requests ADD COLUMN device VARCHAR(150) NOT NULL DEFAULT '',ADD COLUMN problem TEXT NULL");
$dual=repairCreate($pdo,1,array_replace($f,['slot_time'=>'14:00']));
$columns=repairStatement($pdo,'SELECT device,device_type,problem,description FROM requests WHERE id=?',[$dual])->fetch(PDO::FETCH_ASSOC);
expect($columns['device']===$columns['device_type'] && $columns['problem']===$columns['description'],'mixed schema writes both field pairs');
expect(repairClientRequest($pdo,1,$legacy)['device']==='Legacy device','mixed schema reads populated alternate legacy column');
