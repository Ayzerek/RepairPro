<?php
declare(strict_types=1);
ob_start();
require_once dirname(__DIR__).'/payment_service.php';

$pdo = new PDO(getenv('REPAIR_TEST_DSN'), 'root', getenv('REPAIR_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
]);
if (!preg_match('/\Arepairpro_service_test_[a-f0-9]{12}_payments\z/D', $pdo->query('SELECT DATABASE()')->fetchColumn())) {
    throw new RuntimeException('Expected dedicated disposable payments database');
}
$passed = 0;
function checkPay(bool $ok, string $case): void {
    global $passed;
    if (!$ok) throw new RuntimeException("FAIL $case");
    ++$passed;
}
function deniedPay(callable $fn, int $code): bool {
    try { $fn(); } catch (RepairServiceError $e) { return $e->getCode() === $code; }
    return false;
}
function loginPay(string $role): void {
    global $pdo;
    if (!rpPasswordLogin($pdo,$role.'@fixture.invalid','RepairShop-test-only')) throw new RuntimeException('Fixture login');
}
function postPay(string $action, array $fields=[], int $id=1): void {
    global $pdo;
    $row = payState($pdo,$id);
    payApply($pdo,$id,$fields+['action'=>$action,'csrf'=>payCsrf(),'version'=>(string)$row['version'],'quote'=>$row['quote']]);
}

if (($argv[1] ?? '') === 'before-upgrade') {
    $pdo->exec("INSERT INTO users(id,full_name,phone,role,email,password) VALUES(80,'Test shop','','client','old@fixture.invalid','unused')");
    $pdo->exec("INSERT INTO requests(id,client_id,device,problem,status,agreed_price) VALUES
        (71,80,'New','Problem','Жаңа',0),(72,80,'Waiting','Problem','Алып келуді күтуде',10.00),
        (73,80,'Finished','Problem','Дайын',310.10),(74,80,'Received','Problem','Жаңа',0),
        (75,80,'Return','Problem','Жаңа',0),(76,80,'Assigned','Problem','Алып келуді күтуде',0)");
    foreach ([74,75,76] as $id) repairEnsureDetails($pdo,$id);
    $pdo->exec("UPDATE repair_service_details SET received_at=CURRENT_TIMESTAMP WHERE request_id=74");
    $pdo->exec("UPDATE repair_service_details SET warranty_parent_id=73 WHERE request_id=75");
    $pdo->exec("UPDATE repair_service_details SET delivery_method='courier',courier_status='assigned',
        warranty_until=CURRENT_DATE+INTERVAL 1 YEAR WHERE request_id=76");
    repairStatement($pdo,"INSERT INTO repair_courier_tracking(request_id,invite_token,invite_until,pickup_code)
        VALUES(76,?,CURRENT_TIMESTAMP+INTERVAL 2 DAY,'123456')",[bin2hex(random_bytes(32))]);
    exit;
}

if (($argv[1] ?? '') === 'race') {
    loginPay('owner');
    try {
        postPay($argv[2], $argv[2]==='confirm' ? ['bank_ref'=>'BANK-RACE'] : ['reason'=>'not_found'], 3);
        echo 'winner';
    } catch (RepairServiceError $e) {
        if ($e->getCode() !== 409) throw $e;
        echo 'conflict';
    }
    exit;
}
if (($argv[1] ?? '') === 'verify-race') {
    checkPay((int)$pdo->query("SELECT COUNT(*) FROM repair_payment_reviews WHERE request_id=3 AND event IN ('confirmed','rejected')")->fetchColumn() === 1, 'single winning review');
    $winning=$pdo->query('SELECT stage,accepted_at,status FROM requests JOIN repair_payments ON request_id=id WHERE id=3')->fetch(PDO::FETCH_ASSOC);
    checkPay($winning['stage']==='confirmed' ? $winning['accepted_at']!==null && $winning['status']==='Алып келуді күтуде'
        : $winning['stage']==='rejected' && $winning['accepted_at']===null && $winning['status']==='Жаңа',
        'the winning bank decision and operational acceptance commit together');
    echo "PASS competing confirmations/rejections produce one decision and a consistent order acceptance\n";
    exit;
}
$add = $pdo->prepare("INSERT INTO users(id,full_name,phone,email,password,role) VALUES(?,?,'',?,?,?)");
$hash = password_hash('RepairShop-test-only',PASSWORD_DEFAULT);
foreach (['client'=>'client','other'=>'user','master'=>'master','owner'=>'admin'] as $name=>$role) {
    $id = ['client'=>1,'other'=>2,'master'=>3,'owner'=>4][$name];
    $add->execute([$id,$name,$name.'@fixture.invalid',$hash,$role]);
    if (in_array($role,['admin','master'],true)) repairStatement($pdo,'INSERT INTO repair_staff_access(user_id,role,grant_key) VALUES(?,?,?)',[$id,$role,bin2hex(random_bytes(32))]);
}
$pdo->exec("INSERT INTO requests(id,client_id,device,problem,status,agreed_price) VALUES
    (1,1,'Laptop','Screen','Жаңа',0),(2,2,'Printer','Paper','Дайын',100.99),(3,1,'Phone','Battery','Жаңа',0.01)");
$pdo->exec("UPDATE requests SET payment_required=0 WHERE id=2");
checkPay(deniedPay(fn()=>payState($pdo,1),403),'anonymous');
loginPay('client');
checkPay(deniedPay(fn()=>payState($pdo,2),404),'foreign request');
checkPay(deniedPay(fn()=>postPay('choose',['bank'=>'kaspi']),409),'zero amount');
checkPay(deniedPay(fn()=>payOwnerQueue($pdo),403),'owner queue privacy');
loginPay('master');
checkPay(deniedPay(fn()=>payState($pdo,1),403),'master payment privacy');
checkPay(deniedPay(fn()=>paySendOffer($pdo,1,'-1','','',),403),'offer csrf');
checkPay(deniedPay(fn()=>paySendOffer($pdo,1,'1.001','',payCsrf()),422),'exact price precision');
checkPay(deniedPay(fn()=>paySendOffer($pdo,1,'1234,50','Screen',payCsrf()),409),'master cannot price new application');
$pdo->exec("INSERT INTO offers(request_id,master_id,price,comment) VALUES(1,3,1000,'Prior recommendation')");
$offer=(int)$pdo->lastInsertId();
loginPay('other');
checkPay(deniedPay(fn()=>payAcceptOffer($pdo,1,$offer,payCsrf()),404),'cannot accept foreign offer');
loginPay('client');
checkPay(deniedPay(fn()=>payAcceptOffer($pdo,1,$offer,payCsrf()),409),'client cannot accept a master offer to skip owner approval');
checkPay(deniedPay(fn()=>postPay('set_price',['price'=>'0.01']),403),'client cannot set service price');
loginPay('owner');
$before=payState($pdo,1);
checkPay($before['problem']==='Screen' && $before['can_set_price'] && $before['needs_price'] && $before['accepted_at']===null,'owner sees fault and unpriced unaccepted application');
checkPay(count(payOwnerQueue($pdo))===9,'owner queue includes zero-priced applications');
foreach ([71=>true,72=>true,73=>false,74=>false,75=>false,76=>false] as $id=>$expected) {
    checkPay(payState($pdo,$id)['payment_required']===$expected,'legacy eligibility classified without changing repair status');
}
checkPay(payState($pdo,73)['repair_status']==='Дайын' && payState($pdo,73)['amount']==='310.10' &&
    deniedPay(fn()=>postPay('set_price',['price'=>'500'],73),409),'completed historic price and status protected');
checkPay(deniedPay(fn()=>postPay('set_price',['price'=>'500'],74),409),'physical receipt protects historical application');
checkPay(deniedPay(fn()=>postPay('set_price',['price'=>'500'],75),409),'covered warranty return is exempt');
$activeInvite=$pdo->query('SELECT invite_token FROM repair_courier_tracking WHERE request_id=76')->fetchColumn();
checkPay(courierPortalState($pdo,$activeInvite)['request_id']===76,'existing assigned courier invitation survives migration');
postPay('set_price',['price'=>'2500.55'],76);
checkPay(payState($pdo,76)['payment_required'] && payState($pdo,76)['accepted_at']===null &&
    payState($pdo,76)['repair_status']==='Алып келуді күтуде' && courierPortalState($pdo,$activeInvite)['request_id']===76,
    'historic active dispatch enrolled on explicit owner assessment without disturbing invitation or previous status');
foreach (['0.00','123.456','-5','100000000.00','1e5'] as $bad) checkPay(deniedPay(fn()=>postPay('set_price',['price'=>$bad]),422),'invalid price rejected');
$pdo->exec("UPDATE requests SET problem='Screen flicker' WHERE id=1");
checkPay(deniedPay(fn()=>postPay('set_price',['price'=>'1.00','quote'=>$before['quote']]),409),'changed fault invalidates assessment');
postPay('set_price',['price'=>'1234,50']);
postPay('set_price',['price'=>'1234.50']);
checkPay(deniedPay(fn()=>postPay('set_price',['price'=>'1','version'=>0]),409),'stale owner price change rejected');
loginPay('client');
$row=payState($pdo,1);
checkPay($row['amount']==='1234.50' && !$row['needs_price'] && $row['state']==='unselected','owner assessment exact DECIMAL');
checkPay(deniedPay(fn()=>postPay('choose',['bank'=>'halyk','csrf'=>'incorrect']),403),'wrong csrf');
checkPay(deniedPay(fn()=>postPay('choose',['bank'=>'halyk','amount'=>'0.01']),422),'cannot supply own price');
checkPay(deniedPay(fn()=>postPay('choose',['bank'=>'halyk','quote'=>str_repeat('0',64)]),409),'stale quote');
postPay('choose',['bank'=>'kaspi']); postPay('choose',['bank'=>'kaspi','version'=>0]);
checkPay(payState($pdo,1)['state']==='awaiting_link' && payState($pdo,1)['version']===$row['version']+1,'waiting and idempotent selection');
checkPay(deniedPay(fn()=>postPay('submit',['receipt_ref'=>'CHECK-100']),409),'no bank link');
loginPay('owner');
$kaspi='https://pay.kaspi.kz/pay/fixture-store';
$halyk='https://epay.homebank.kz/api/redirect/invoice-link/example-id';
foreach (['http://pay.kaspi.kz/pay/x','https://pay.kaspi.kz.evil.example/pay/x','https://user@pay.kaspi.kz/pay/x',
    'https://pay.kaspi.kz:8081/pay/x','https://pay.kaspi.kz/other/x','https://pay.kaspi.kz/pay/x#y',$halyk,
    'https://pay.kaspi.kz/pay/x?amount=1200','https://pay.kaspi.kz/pay/x?amount=1234.50&amount=0.01'] as $bad) {
    checkPay(deniedPay(fn()=>postPay('attach',['bank'=>'kaspi','url'=>$bad]),422),'invalid URL or linked amount');
}
postPay('attach',['bank'=>'kaspi','url'=>$kaspi]);
postPay('attach',['bank'=>'kaspi','url'=>$kaspi,'version'=>0]);
postPay('attach',['bank'=>'halyk','url'=>$halyk]);
postPay('attach',['bank'=>'kaspi','url'=>$kaspi],2);
checkPay(payState($pdo,2)['links']['kaspi']===$kaspi && payState($pdo,2)['amount']==='100.99',
    'same Kaspi outlet serves different orders with independent exact amounts');
checkPay(deniedPay(fn()=>postPay('attach',['bank'=>'halyk','url'=>$halyk.'?utm=copy'],2),409),'Halyk bill cannot pay a different order');
$kaspiInvoice='https://kaspi.kz/pay/fixture-invoice?service_id=123&1=444';
postPay('set_price',['price'=>'0.01'],3);
postPay('attach',['bank'=>'kaspi','url'=>$kaspiInvoice],3);
checkPay(deniedPay(fn()=>postPay('attach',['bank'=>'kaspi','url'=>$kaspiInvoice.'&utm=copy'],2),409),'specific Kaspi invoice cannot pay a different order');
checkPay(count(payOwnerQueue($pdo))===9,'owner queue normal and legacy prices');
loginPay('client');
checkPay(payState($pdo,1)['links']===['kaspi'=>$kaspi,'halyk'=>null],'only chosen link visible');
checkPay(deniedPay(fn()=>postPay('confirm',['bank_ref'=>'BANK-1']),403),'client cannot confirm');
checkPay(payReference('1000000000000008')==='1000000000000008','long receipt IDs may happen to have a valid check digit');
checkPay(deniedPay(fn()=>postPay('submit',['receipt_ref'=>'x']),422),'incomplete receipt rejected');
checkPay(deniedPay(fn()=>postPay('submit',['receipt_ref'=>'R-100','version'=>0]),409),'stale review form');
postPay('submit',['receipt_ref'=>'Receipt-100']); postPay('submit',['receipt_ref'=>'Receipt-100','version'=>0]);
checkPay(payState($pdo,1)['state']==='submitted' && payState($pdo,1)['links']['kaspi']===null,'client report is pending, not paid');
loginPay('owner');
checkPay(payState($pdo,1)['accepted_at']===null && payState($pdo,1)['repair_status']==='Жаңа','customer report leaves repair unaccepted');
checkPay(deniedPay(fn()=>postPay('set_price',['price'=>'100']),409),'submitted receipt prevents repricing');
checkPay(deniedPay(fn()=>repairTransaction($pdo,fn()=>repairLockStatusChange($pdo,1,'Алып келуді күтуде')),409),'operator cannot accept pending receipt');
repairEnsureDetails($pdo,1);
$token=$pdo->query('SELECT qr_token FROM repair_service_details WHERE request_id=1')->fetchColumn();
checkPay(deniedPay(fn()=>repairStaffReceive($pdo,4,'admin',$token),409),'unpaid physical QR intake blocked');
$pdo->exec("UPDATE requests SET agreed_price=1234.51 WHERE id=1");
checkPay(payState($pdo,1)['price_changed'] && payState($pdo,1)['invoice_amount']==='1234.50','old issued amount remains exact');
checkPay(deniedPay(fn()=>postPay('confirm',['bank_ref'=>'BANK-1']),409),'cannot confirm changed quote');
postPay('reject',['reason'=>'amount_mismatch']); postPay('reject',['reason'=>'amount_mismatch','version'=>0]);
checkPay(payState($pdo,1)['reason']==='amount_mismatch','rejection reason persists');
postPay('set_price',['price'=>'1234.50']);
checkPay(payState($pdo,1)['links']===['kaspi'=>null,'halyk'=>null],'even returning to a former price cannot revive stale links');
postPay('set_price',['price'=>'1234.51']);
postPay('attach',['bank'=>'halyk','url'=>$halyk.'-new']);
loginPay('client');
postPay('choose',['bank'=>'halyk']); postPay('submit',['receipt_ref'=>'REVISED-1']);
loginPay('owner');
postPay('confirm',['bank_ref'=>'Bank-Slip-100']); postPay('confirm',['bank_ref'=>'Bank-Slip-100','version'=>0]);
$paid=payState($pdo,1);
checkPay($paid['state']==='confirmed' && $paid['bank_ref']==='BANK-SLIP-100' && $paid['invoice_amount']==='1234.51','owner manual confirmation');
checkPay($paid['accepted_at']!==null && $paid['repair_status']==='Алып келуді күтуде','bank confirmation accepts exactly the new order');
checkPay(deniedPay(fn()=>postPay('set_price',['price'=>'100']),409),'accepted quote is immutable');
checkPay(repairStaffReceive($pdo,4,'admin',$token)===1,'physical intake after financial acceptance works');
postPay('confirm',['bank_ref'=>'Bank-Slip-100','version'=>0]);
checkPay(payState($pdo,1)['accepted_at']===$paid['accepted_at'] && payState($pdo,1)['repair_status']==='Диагностика','confirmation retry preserves acceptance time and later workshop progress');
checkPay((int)$pdo->query('SELECT COUNT(*) FROM repair_payment_reviews WHERE request_id=1')->fetchColumn()===4, 'all checks recorded exactly once');
checkPay(deniedPay(fn()=>postPay('reject',['reason'=>'not_found']),409),'confirmed state cannot be undone');
postPay('attach',['bank'=>'halyk','url'=>$halyk.'-two'],2);
postPay('attach',['bank'=>'kaspi','url'=>$kaspi.'-three'],3);
loginPay('other');
postPay('choose',['bank'=>'halyk'],2); postPay('submit',['receipt_ref'=>'RECEIPT-TWO'],2);
loginPay('owner');
checkPay(deniedPay(fn()=>postPay('confirm',['bank_ref'=>'bank-slip-100'],2),409),'bank transaction reference cannot pay twice');
checkPay(payState($pdo,2)['state']==='submitted','duplicate reference is atomic');
loginPay('client');
postPay('choose',['bank'=>'kaspi'],3); postPay('submit',['receipt_ref'=>'RACE-CHECK'],3);
checkPay(payState($pdo,3)['invoice_amount']==='0.01','one tiyn preserved');
$pdo->exec("INSERT INTO requests(id,client_id,device,problem,status,agreed_price) VALUES
    (4,1,'Laptop','Screen','Жаңа',12000.10),(5,2,'Phone','Battery','Жаңа',5600.00)");
foreach ([4=>'client',5=>'other'] as $id=>$client) {
    loginPay('owner');
    checkPay(deniedPay(fn()=>postPay('attach',['bank'=>'kaspi','url'=>$kaspi],$id),409),'unendorsed previous quote cannot issue bill');
    postPay('set_price',['price'=>$id===4?'12000.10':'5600.00'],$id);
    postPay('attach',['bank'=>'kaspi','url'=>$kaspi],$id);
    loginPay($client);
    postPay('choose',['bank'=>'kaspi'],$id);
    checkPay(payState($pdo,$id)['links']['kaspi']===$kaspi,'client can use shared Kaspi outlet link');
    postPay('submit',['receipt_ref'=>'SHOP-RECEIPT-'.$id],$id);
    loginPay('owner');
    if ($id===5) checkPay(deniedPay(fn()=>postPay('confirm',['bank_ref'=>'SHOP-TXN-4'],5),409),'shared outlet cannot reuse verified transaction');
    postPay('confirm',['bank_ref'=>'SHOP-TXN-'.$id],$id);
    $paid=payState($pdo,$id);
    checkPay($paid['state']==='confirmed' && $paid['invoice_amount']===($id===4 ? '12000.10' : '5600.00'),
        'independent client invoice correctly confirmed at agreed price');
}
echo "PASS $passed payment checks. Owner pricing, official links, manual review, order acceptance, stale forms, legacy compatibility and audit history.\n";
