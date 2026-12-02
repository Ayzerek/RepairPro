<?php
declare(strict_types=1);
// Invoked with an empty disposable DB by run_web_service_windows.py.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$dsn = getenv('REPAIR_TEST_DSN') ?: '';
if (!preg_match('/(?:^|;)dbname=repairpro_service_test_[a-f0-9]+(?:;|$)/', $dsn)) {
    throw new RuntimeException('Use the disposable Windows integration runner.');
}
$pdo = new PDO($dsn, 'root', getenv('REPAIR_TEST_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ((int)$pdo->query('SELECT COUNT(*) FROM repair_staff_access')->fetchColumn() !== 0) {
    throw new RuntimeException('An empty test authorization registry is required.');
}
require_once dirname(__DIR__).'/auth.php';
function ensureAuth(bool $ok, string $name): void { if (!$ok) throw new RuntimeException($name); }
function cliAuth(array $cmd, string $input): array
{
    $proc = proc_open($cmd, [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Cannot launch PHP fixture.');
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir().'/repairpro_owner_'.bin2hex(random_bytes(10));
mkdir($tmp); mkdir($tmp.'/tools'); mkdir($tmp.'/sessions');
foreach (['auth_view.php','register.php','tools/provision-owner.php'] as $name) copy($root.'/'.$name, $tmp.'/'.$name);
file_put_contents($tmp.'/db2.php', <<<'FIXTURE'
<?php
$pdo=new PDO(getenv('REPAIR_TEST_DSN'),'root',getenv('REPAIR_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
FIXTURE);
file_put_contents($tmp.'/register-fixture.php', <<<'FIXTURE'
<?php
$_POST=json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$_SERVER['REQUEST_METHOD']='POST'; require __DIR__.'/register.php';
FIXTURE);
$tag = bin2hex(random_bytes(7));
$emails = array_map(static fn($x)=>$tag.$x.'@example.invalid', ['registrant','old-master','old-admin','buyer','legacy']);
[$clientEmail,$masterEmail,$adminEmail,$buyerEmail,$legacyEmail]=$emails;
$pw = bin2hex(random_bytes(16)); $ownerPw = bin2hex(random_bytes(16)); $buyerPw = bin2hex(random_bytes(16));
$employeePw = bin2hex(random_bytes(16)); $legacyPw = bin2hex(random_bytes(16));
$getId = function(string $mail) use ($pdo): int {
    $q=$pdo->prepare('SELECT id FROM users WHERE email=?');$q->execute([$mail]);return (int)$q->fetchColumn();
};
$grant = fn(array $args,string $pass): int=>cliAuth([PHP_BINARY,$tmp.'/tools/provision-owner.php','--password-stdin',...$args],$pass."\n")[0];
$keep = fn(array $args): int=>cliAuth([PHP_BINARY,$tmp.'/tools/provision-owner.php','--keep-client-password',...$args],'')[0];
session_save_path($tmp.'/sessions');session_start();
try {
    $add = $pdo->prepare("INSERT INTO users(full_name,phone,email,password,role) VALUES('Fixture','',?,?,?)");
    foreach ([[$masterEmail,'master'],[$adminEmail,'admin']] as [$mail,$role]) $add->execute([$mail,password_hash($pw,PASSWORD_DEFAULT),$role]);
    $add->execute([$legacyEmail,$legacyPw,'user']);
    $_SESSION = ['user_id'=>1,'role'=>'admin','full_name'=>'Fixture'];
    ensureAuth(rpWebUser($pdo)===null && !rpStaffSessionMatches($pdo,1,'admin'),'Old ID/role session was accepted.');
    ensureAuth(rpPasswordLogin($pdo,$adminEmail,$pw)===null && rpPasswordLogin($pdo,$masterEmail,$pw)===null,'Unapproved legacy privileged role was accepted.');
    ensureAuth($keep(["--email=$legacyEmail"])!==0 && $keep(["--email=$adminEmail"])!==0 && $keep(["--email=$masterEmail"])!==0,'Keep accepted legacy plaintext or old privileged role.');
    $setPass=$pdo->prepare('UPDATE users SET password=? WHERE email=?');
    $setPass->execute(['$argon2id$truncated',$legacyEmail]);
    ensureAuth($keep(["--email=$legacyEmail"])!==0,'Keep accepted a malformed hash.');
    $setPass->execute([$legacyPw,$legacyEmail]);
    ensureAuth(rpPasswordLogin($pdo,$legacyEmail,$legacyPw)['role']==='client','Existing legacy client cannot sign in.');
    $pass = $pdo->prepare('SELECT password FROM users WHERE email=?');$pass->execute([$legacyEmail]);$upgraded=$pass->fetchColumn();
    ensureAuth(password_verify($legacyPw,$upgraded) && rpPasswordLogin($pdo,$legacyEmail,$upgraded)===null,'Legacy hash upgrade or hash-as-password guard failed.');

    [$rc] = cliAuth([PHP_BINARY,$tmp.'/register-fixture.php'],json_encode([
        'full_name'=>'Public registrant','email'=>$clientEmail,'password'=>$pw,'phone'=>'','role'=>'admin'
    ], JSON_THROW_ON_ERROR));
    ensureAuth($rc===0,'Registration failed.');
    $client = rpPasswordLogin($pdo,$clientEmail,$pw);
    ensureAuth($client && $client['role']==='client','Public registration assigned privileged role.');
    $clientId = $client['id'];
    ensureAuth($keep(["--email=$clientEmail",'--master'])!==0 && $keep(['--create',"--email=$buyerEmail",'--name=New'])!==0 &&
        $keep(["--email=$clientEmail",'--replace-owner-id=1'])!==0,'Keep accepted incompatible operating modes.');
    $pass->execute([$clientEmail]);$before=$pass->fetchColumn();
    ensureAuth($keep(["--email=$clientEmail"])===0 && rpWebUser($pdo)===null,'First proprietor selection failed or client session survived.');
    $pass->execute([$clientEmail]);ensureAuth(hash_equals($before,$pass->fetchColumn()),'The selected client password changed.');
    ensureAuth(rpPasswordLogin($pdo,$clientEmail,$pw)['role']==='admin','Fresh original client password cannot authenticate.');
    ensureAuth($keep(["--email=$clientEmail"])!==0,'Keep permitted an established proprietor.');
    ensureAuth($grant(["--user-id=$clientId"],$ownerPw)===0,'Proprietor password reset failed.');
    ensureAuth(rpWebUser($pdo)===null && rpPasswordLogin($pdo,$clientEmail,$pw)===null,'Earlier client login survived elevation.');
    ensureAuth(rpPasswordLogin($pdo,$clientEmail,$ownerPw)['role']==='admin' && rpStaffSessionMatches($pdo,$clientId,'admin'),'New proprietor did not authenticate.');
    $ownerSession=$_SESSION;
    ensureAuth($grant(["--email=$adminEmail"],$buyerPw)!==0,'Default silently replaced a proprietor.');
    ensureAuth($grant(["--user-id=$clientId",'--master'],$employeePw)!==0,'Employee command demoted the proprietor.');
    ensureAuth($grant(["--email=$masterEmail",'--master'],$employeePw)===0,'Employee approval failed.');
    ensureAuth(rpPasswordLogin($pdo,$masterEmail,$employeePw)['role']==='master','Approved employee cannot sign in.');
    ensureAuth(!rpStaffSessionMatches($pdo,$getId($masterEmail),'admin'),'Employee was treated as a proprietor.');
    $new = ['--create',"--email=$buyerEmail",'--name=Fixture Buyer'];
    ensureAuth($grant([...$new,'--replace-owner-id='.($clientId+500)],$buyerPw)!==0 && $getId($buyerEmail)===0,'Wrong transfer confirmation changed an account.');
    ensureAuth($grant([...$new,"--replace-owner-id=$clientId"],$buyerPw)===0,'Explicit ownership transfer failed.');
    $_SESSION=$ownerSession;
    ensureAuth(rpWebUser($pdo)===null && !rpStaffSessionMatches($pdo,$clientId,'admin'),'A previous proprietor session survived transfer.');
    ensureAuth(rpPasswordLogin($pdo,$clientEmail,$ownerPw)['role']==='client','The predecessor retained staff authority.');
    $buyer=rpPasswordLogin($pdo,$buyerEmail,$buyerPw);
    ensureAuth($buyer && $buyer['role']==='admin' && $buyer['id']===$getId($buyerEmail),'Buyer cannot authenticate.');
    ensureAuth((int)$pdo->query('SELECT COUNT(*) FROM repair_staff_access WHERE owner_slot=1')->fetchColumn()===1,'Expected one proprietor.');
    $rotate = bin2hex(random_bytes(16));
    ensureAuth($grant(["--email=$buyerEmail"],$rotate)===0 && rpWebUser($pdo)===null,'Password rotation did not invalidate old session.');
    ensureAuth(rpPasswordLogin($pdo,$buyerEmail,$rotate)['role']==='admin','Rotated password does not authenticate.');
} finally {
    $remove=$pdo->prepare('DELETE FROM users WHERE email IN (?,?,?,?,?)');$remove->execute($emails);
    session_destroy();
    foreach (glob($tmp.'/sessions/*') as $file) unlink($file); rmdir($tmp.'/sessions');
    unlink($tmp.'/tools/provision-owner.php');rmdir($tmp.'/tools');
    foreach (glob($tmp.'/*.php') as $file) unlink($file);rmdir($tmp);
}
echo "PASS owner registry, legacy sessions, public registration, legacy client password upgrade, explicit employee approval, transactional ownership transfer and session revocation.\n";
