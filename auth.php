<?php
declare(strict_types=1);

function rpApprovedStaff(PDO $pdo, int $id, string $role): bool
{
    if (!in_array($role, ['admin', 'master'], true)) return false;
    $query = $pdo->prepare('SELECT 1 FROM repair_staff_access a JOIN users u ON u.id=a.user_id
        WHERE a.user_id=? AND a.role=? AND u.role=a.role');
    $query->execute([$id, $role]);
    return (bool)$query->fetchColumn();
}

/** Resolve authorization using a database row, never a role supplied by a form or session. */
function rpAccountIdentity(PDO $pdo, array $account): ?array
{
    $role = $account['role'];
    $grantKey = '';
    if (in_array($role, ['client', 'user'], true)) {
        $role = 'client';
    } elseif (in_array($role, ['master', 'admin'], true)) {
        $grant = $pdo->prepare('SELECT grant_key FROM repair_staff_access WHERE user_id=? AND role=?');
        $grant->execute([$account['id'], $role]);
        $grantKey = $grant->fetchColumn();
        if (!is_string($grantKey) || strlen($grantKey) !== 64) return null;
    } else {
        return null;
    }
    $viewer = ['id' => (int)$account['id'], 'full_name' => $account['full_name'], 'role' => $role];
    $proof = hash('sha256', $viewer['id'] . "\0" . $role . "\0" . $account['password'] . "\0" . $grantKey);
    return [$viewer, $proof];
}

function rpPasswordLogin(PDO $pdo, string $email, string $password, ?string $requiredRole = null): ?array
{
    if ($email === '' || $password === '') return null;
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $query = $pdo->prepare('SELECT id, full_name, role, password FROM users WHERE email=?');
    $query->execute([trim($email)]);
    $account = $query->fetch(PDO::FETCH_ASSOC);
    if (!$account) return null;
    $stored = (string)$account['password'];
    if (!password_verify($password, $stored)) {
        // Historically the client portal allowed plaintext. Upgrade a matching legacy client once.
        if (!in_array($account['role'], ['client', 'user'], true) || $stored === '' ||
            str_starts_with($stored, '$') || strlen($password) > 72 || !hash_equals($stored, $password)) return null;
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $update = $pdo->prepare("UPDATE users SET password=? WHERE id=? AND BINARY password=? AND role IN ('client','user')");
        $update->execute([$hash, $account['id'], $stored]);
        if ($update->rowCount() !== 1) return null;
        $account['password'] = $hash;
    }
    $identity = rpAccountIdentity($pdo, $account);
    if ($identity === null) return null;
    [$viewer, $proof] = $identity;
    if ($requiredRole !== null && $viewer['role'] !== $requiredRole) return null;
    if (!session_regenerate_id(true)) throw new RuntimeException('Session rotation failed');
    $_SESSION = ['user_id' => $viewer['id'], 'full_name' => $viewer['full_name'], 'role' => $viewer['role'],
        'rp_web_login' => ['id' => $viewer['id'], 'proof' => $proof]];
    return $viewer;
}

function rpWebUser(PDO $pdo): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $session = $_SESSION['rp_web_login'] ?? null;
    if (!is_array($session) || !is_int($session['id'] ?? null) || !is_string($session['proof'] ?? null)
        || $session['id'] !== (int)($_SESSION['user_id'] ?? 0)) return null;
    $query = $pdo->prepare('SELECT id, full_name, role, password FROM users WHERE id=?');
    $query->execute([$session['id']]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    $identity = $row ? rpAccountIdentity($pdo, $row) : null;
    if (!$identity || !hash_equals($identity[1], $session['proof']) || $identity[0]['role'] !== ($_SESSION['role'] ?? null)) return null;
    return $identity[0];
}

function rpStaffSessionMatches(PDO $pdo, int $id, string $role): bool
{
    if (!in_array($role, ['admin', 'master'], true)) return false;
    $viewer = rpWebUser($pdo);
    return $viewer !== null && $viewer['id'] === $id && $viewer['role'] === $role;
}

function rpRequireRoles(PDO $pdo, array $roles): array
{
    $user = rpWebUser($pdo);
    if (!$user) {
        header('Location: login2.php', true, 303);
        exit;
    }
    if (!in_array($user['role'], $roles, true)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Бұл бөлімге кіруге рұқсатыңыз жоқ.');
    }
    return $user;
}
