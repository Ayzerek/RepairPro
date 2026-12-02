<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function failProvision(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
$options = getopt('', ['user-id:', 'email:', 'create', 'name:', 'phone:', 'master', 'replace-owner-id:', 'password-stdin', 'keep-client-password', 'help'], $argumentEnd);
if (isset($options['help'])) {
    echo "Use tools/Set-RepairPro-Access.ps1 on the laptop for hidden password entry.\n",
        "Existing account: --user-id=ID or --email=EMAIL; new: --create --email=EMAIL --name=NAME [--phone=PHONE].\n",
        "Default is the single proprietor. Use --master for an approved employee.\n",
        "Transferring ownership requires --replace-owner-id=THE_CURRENT_OWNER_ID.\n",
        "First owner on an existing client with a modern hash: --keep-client-password.\n",
        "Otherwise use --password-stdin with redirected input; never place the new password in command arguments.\n";
    exit;
}
if ($argumentEnd !== $argc) failProvision('Unknown option. Use --help.');
foreach ($options as $value) if (is_array($value)) failProvision('Supply each option once.');
$byId = array_key_exists('user-id', $options);
$byEmail = array_key_exists('email', $options);
$create = array_key_exists('create', $options);
$master = array_key_exists('master', $options);
$email = trim((string)($options['email'] ?? ''));
$name = trim((string)($options['name'] ?? ''));
$phone = trim((string)($options['phone'] ?? ''));
$id = $byId ? filter_var($options['user-id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : null;
$transfer = array_key_exists('replace-owner-id', $options);
$oldId = $transfer ? filter_var($options['replace-owner-id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : null;
if ($byId === $byEmail || ($byId && !$id) || ($byEmail && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email)>150))) {
    failProvision('Select exactly one existing user ID or a valid email address.');
}
if ($create && (!$byEmail || $name === '' || mb_strlen($name)>100 || mb_strlen($phone)>20)) failProvision('Creating an account requires --email and --name.');
if (!$create && (array_key_exists('name',$options) || array_key_exists('phone',$options))) failProvision('Name and phone are for new accounts only.');
if ($transfer && (!$oldId || $master)) failProvision('Transfer requires the current proprietor ID and a new proprietor.');
$keep = array_key_exists('keep-client-password', $options);
$hash = null;
if ($keep) {
    if ($create || $transfer || $master || array_key_exists('password-stdin',$options)) {
        failProvision('Keeping a password is only available for a first owner selected from existing client accounts.');
    }
} else {
    if (!array_key_exists('password-stdin', $options) || stream_isatty(STDIN)) failProvision('Use the PowerShell launcher or supply a new password through redirected stdin.');
    $password = rtrim((string)fgets(STDIN), "\r\n");
    if (mb_strlen($password) < 12 || strlen($password) > 72 || str_contains($password,"\0")) failProvision('Use at least 12 characters and at most 72 UTF-8 bytes for the new password.');
    $hash = password_hash($password, PASSWORD_DEFAULT);
    unset($password);
}
ob_start();
try { require dirname(__DIR__).'/db2.php'; } finally { ob_end_clean(); }
$stage = 'opening owner registry (apply migrations first)';
try {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->beginTransaction();
    $existing = $pdo->query('SELECT user_id,retain_mobile_client FROM repair_staff_access WHERE owner_slot=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
    $owner = $existing === false ? null : (int)$existing['user_id'];
    if ($keep && $owner !== null) throw new DomainException('A proprietor already exists.');
    if ($transfer && $owner !== $oldId) throw new DomainException('The confirmed predecessor is not the current proprietor.');
    $stage = 'selecting account';
    $key = $byId ? 'id' : 'email';
    $get = $pdo->prepare("SELECT id,role,password FROM users WHERE $key=? FOR UPDATE");
    $get->execute([$byId ? $id : $email]);
    $selected = $get->fetch(PDO::FETCH_ASSOC);
    if ($create) {
        if ($selected !== false) throw new DomainException('This email already exists. Select its account explicitly or choose a new email.');
        $add = $pdo->prepare("INSERT INTO users(full_name,email,phone,password,role) VALUES(?,?,?,?,'client')");
        $add->execute([$name,$email,$phone,$hash]);
        $target = (int)$pdo->lastInsertId();
    } else {
        if ($selected === false) throw new DomainException('The selected account does not exist.');
        $target = (int)$selected['id'];
        if ($keep) {
            $info = password_get_info($selected['password']);
            $isModern = in_array($info['algo'] ?? null, password_algos(), true);
            if ($info['algoName'] === 'bcrypt') {
                $isModern = $isModern && preg_match('~^\$2y\$(?:0[4-9]|[12][0-9]|3[01])\$[./A-Za-z0-9]{53}$~D', $selected['password']);
            } else {
                // PHP's password_get_info recognizes even a truncated Argon prefix.
                $format = '~^\$argon2(?:i|id)\$v=(?:16|19)\$m=[1-9][0-9]*,t=[1-9][0-9]*,p=[1-9][0-9]*\$([A-Za-z0-9+/]+)\$([A-Za-z0-9+/]+)$~D';
                $isModern = $isModern && preg_match($format, $selected['password'], $parts)
                    && strlen((string)base64_decode($parts[1], true)) >= 8 && strlen((string)base64_decode($parts[2], true)) >= 16;
            }
            $grant = $pdo->prepare('SELECT 1 FROM repair_staff_access WHERE user_id=? FOR UPDATE');
            $grant->execute([$target]);
            if (!in_array($selected['role'], ['client','user'], true) || !$isModern || $grant->fetchColumn()) {
                throw new DomainException('A normal unprivileged client with a supported password hash is required.');
            }
        }
    }
    if ($master && $owner === $target) throw new DomainException('The current proprietor cannot be reassigned as an employee.');
    if (!$master && $owner !== null && $owner !== $target && !$transfer) throw new DomainException('A proprietor already exists. To transfer, explicitly confirm the current proprietor ID.');
    if ($transfer) {
        if ($oldId === $target) throw new DomainException('Select a different buyer for a transfer.');
        $pdo->prepare('DELETE FROM repair_staff_access WHERE user_id=? AND owner_slot=1')->execute([$oldId]);
        $pdo->prepare("UPDATE users SET role='client' WHERE id=?")->execute([$oldId]);
    }
    $stage = 'recording approved account';
    $role = $master ? 'master' : 'admin';
    if ($keep) $pdo->prepare('UPDATE users SET role=? WHERE id=?')->execute([$role,$target]);
    else $pdo->prepare('UPDATE users SET role=?, password=? WHERE id=?')->execute([$role,$hash,$target]);
    $pdo->prepare('DELETE FROM repair_staff_access WHERE user_id=?')->execute([$target]);
    $retainMobile = $keep || ($owner === $target && (int)$existing['retain_mobile_client'] === 1);
    $pdo->prepare('INSERT INTO repair_staff_access(user_id,role,grant_key,retain_mobile_client) VALUES(?,?,?,?)')
        ->execute([$target,$role,bin2hex(random_bytes(32)),(int)$retainMobile]);
    $pdo->commit();
    echo ($master ? 'Approved employee' : 'Proprietor') . " account ID $target. Sign in again." . PHP_EOL;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    failProvision($e instanceof DomainException ? $e->getMessage() : "Could not finish $stage. No account changes were committed.");
}
